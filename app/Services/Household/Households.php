<?php

namespace App\Services\Household;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\HouseholdPersonRecord;
use App\Models\Invite;
use App\Models\User;
use App\Services\Invites\InviteService;
use App\Services\Node\BoxAddress;
use App\Support\RealPeople;
use App\Support\SetupSteps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Households and what they share. Every person has a household; the first one is made for them
 * when they first open the page, with them as its head. A person may belong to several.
 *
 * Roles: the head manages members and shared spaces. An adult and a child read and write what is
 * shared. A guest reads only.
 *
 * A household is private until its head registers it with a community. Registered, it is a formal
 * organization there. The head also records how the household decides and who takes over as head.
 */
class Households
{
    public const ROLES = ['head', 'adult', 'child', 'guest'];

    /** How a household decides. The first is the default. */
    public const RULES = ['head_decides', 'adults_together', 'any_adult'];

    /** The person's own household, made on first use. household-of-one lane (W-0491): HomeHousehold is the one find or make. */
    public function home(string $userId): object
    {
        return app(HomeHousehold::class)->ensure($userId);
    }

    /** household-of-one lane (W-0491): the home household passes the id it already wrote down. */
    public function create(string $userId, string $name, ?string $id = null): object
    {
        $id ??= (string) Str::uuid();
        DB::transaction(function () use ($id, $userId, $name) {
            DB::table('households')->insert(['id' => $id, 'name' => $name, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $userId, 'role' => 'head',
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        });

        return DB::table('households')->find($id);
    }

    /** The person's membership in a household, when it is active. */
    public function membership(string $userId, string $householdId): ?object
    {
        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.household_id', $householdId)->where('m.user_id', $userId)->where('m.status', 'active')->select('m.*')->first();
    }

    /** @return list<string> ids of the households the person is an active member of */
    public function ids(string $userId, bool $writable = false): array
    {
        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->where('m.status', 'active')->when($writable, fn ($q) => $q->where('m.role', '!=', 'guest'))
            ->pluck('m.household_id')->map(fn ($v) => (string) $v)->all();
    }

    /** @return list<string> ids of the rows of $table (calendars or task lists) shared with the person */
    public function shared(string $userId, string $table, bool $writable = false): array
    {
        $ids = $this->ids($userId, $writable);

        return $ids ? DB::table($table)->whereIn('household_id', $ids)->pluck('id')->map(fn ($v) => (string) $v)->all() : [];
    }

    /** Invite a person who has an account on this node. Returns a sentence when it cannot be done. */
    public function invite(string $byId, string $householdId, string $email, string $role, ?string $relationship, bool $minor = false): ?string
    {
        // household-kit lane: the household preset decides who invites (HouseholdKit::gate).
        if ($problem = $this->kit()->gate($byId, $householdId, 'invite', ['email' => $email, 'role' => $role, 'relationship' => $relationship, 'minor' => $minor], __('Only the head of the household invites people.'))) {
            return $problem;
        }
        $user = \App\Support\RealPeople::byEmail($email);
        if (! $user) {
            return __('No account on this box has that email address. The person makes an account first.');
        }
        $row = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $user->id)->first();
        if ($row && $row->status !== 'left') {
            return $row->status === 'active' ? __('That person is already a member.') : __('That person is already invited.');
        }
        $relationship = $this->relationshipOrNull($relationship);
        // relationship-roles lane (W-0492): the word counts as the word of each head, so only a head writes it.
        if ($relationship !== null && ! $this->namesMembers($byId, $householdId, 'invite')) {
            return __(self::HEAD_NAMES);
        }
        // relationship-roles lane (W-0492): the list is the starting words plus the inviter's own words (Ties).
        if ($relationship !== null && ! app(\App\Services\Relationships\Ties::class)->known($byId, $relationship)) {
            return __('Choose one of the listed relationships.');
        }
        [$role, $minor] = $this->shape(in_array($role, ['adult', 'child', 'guest'], true) ? $role : 'adult', $minor);
        $set = ['role' => $role, 'relationship' => $relationship,
            'status' => 'invited', 'invited_by' => $byId, 'joined_at' => null, 'updated_at' => now()] + ($this->hasMinorFlag() ? ['is_minor' => $minor] : []);
        $row ? DB::table('household_members')->where('id', $row->id)->update($set)
            : DB::table('household_members')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $user->id, 'created_at' => now()]);
        $this->noticeInvite((string) $user->id, $householdId);

        return null;
    }

    /** Lane people (W-0778): the invited account gets an in-app notice and a phone notice. A failed notice never undoes the invitation. */
    private function noticeInvite(string $userId, string $householdId): void
    {
        rescue(fn () => app(\App\Services\Notifications\AppNotificationService::class)->householdInvite($userId, $householdId), null, false);
    }

    public function respond(string $userId, string $householdId, bool $accept): bool
    {
        $done = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->where('status', 'invited')
            ->update($accept ? ['status' => 'active', 'joined_at' => now(), 'updated_at' => now()] : ['status' => 'left', 'updated_at' => now()]) === 1;
        // Lane people (W-0789): a person record offered to this account is claimed when the person accepts, and opens again when they refuse.
        if ($done) {
            $this->settleOffer($householdId, $userId, $accept);
        }

        return $done;
    }

    /**
     * A member leaves, or the head removes one. A household keeps a head: when the last head leaves,
     * the person they named takes over. With nobody named, the head stays.
     */
    public function remove(string $byId, string $householdId, string $userId): ?string
    {
        $by = $this->membership($byId, $householdId);
        $target = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->whereIn('status', ['active', 'invited'])->first();
        if (! $by || ! $target) {
            return __('You cannot remove this member.');
        }
        // household-kit lane: removing a head stays with a head; removing another member follows the household preset.
        if ($byId !== $userId) {
            if ($target->role === 'head' && $by->role !== 'head') {
                return __('You cannot remove this member.');
            }
            if ($target->role !== 'head' && ($problem = $this->kit()->gate($byId, $householdId, 'remove_member', ['user_id' => $userId], __('You cannot remove this member.')))) {
                return $problem;
            }
        }
        $heir = null;
        if ($target->role === 'head' && $target->status === 'active') {
            $heir = $this->otherHead($householdId, $userId) ?? $this->successor($householdId, $userId);
            // household-of-one lane (W-0491): with one adult nobody is asked to name a successor.
            if ($heir === null && app(HomeHousehold::class)->oneAdult($householdId)) {
                return __('You are the only adult in this household, so you stay its head.');
            }
            if ($heir === null) {
                return __('A household keeps one head. Name who takes over, or make another member the head first.');
            }
            if ($problem = $this->passAgency($byId, $householdId, $userId, $heir)) {
                return $problem;
            }
        }
        DB::transaction(function () use ($householdId, $target, $userId, $heir) {
            if ($heir !== null) {
                DB::table('household_members')->where('household_id', $householdId)->where('user_id', $heir)->where('status', 'active')->update(['role' => 'head', 'updated_at' => now()]);
            }
            DB::table('household_members')->where('id', $target->id)->update(['status' => 'left', 'updated_at' => now()]);
            $this->forgetSuccessor($householdId, array_values(array_filter([$userId, $heir])));
        });
        // Lane people (W-0789): an invitation withdrawn before the person answered opens the offered person record again.
        if ($target->status === 'invited') {
            $this->settleOffer($householdId, $userId, false);
        }
        // household-kit lane: a person who left holds no grant from the preset on the organization rail.
        $this->kit()->syncGrants($householdId, false);
        // household-of-one lane (W-0491): a person who left the household that was their home gets a new household of one.
        app(HomeHousehold::class)->afterLeaving($userId, $householdId);

        return null;
    }

    public function setRole(string $byId, string $householdId, string $userId, string $role, ?string $relationship, ?bool $minor = null): ?string
    {
        if (! in_array($role, self::ROLES, true)) {
            return __('Only the head of the household changes roles.');
        }
        $target = $this->membership($userId, $householdId);
        // household-kit lane: making or changing a head stays with a head; other role changes follow the household preset.
        if ($role === 'head' || $target?->role === 'head' || ! $target) {
            if ($this->membership($byId, $householdId)?->role !== 'head') {
                return __('Only the head of the household changes roles.');
            }
        } elseif ($problem = $this->kit()->gate($byId, $householdId, 'set_role', ['user_id' => $userId, 'role' => $role, 'relationship' => $relationship, 'minor' => $minor], __('Only the head of the household changes roles.'))) {
            return $problem;
        }
        if (! $target) {
            return __('That person is not an active member.');
        }
        // With no word on age, the child role means a minor, the adult role means an adult, and any other role keeps the flag.
        $minor ??= $role === 'child' || (! empty($target->is_minor) && $role !== 'adult');
        if (! $minor && $role === 'child') {
            $role = 'adult';
        }
        if ($minor && $role === 'head') {
            return __('A minor cannot be the head of a household. Change them to an adult first.');
        }
        [$role, $minor] = $this->shape($role, $minor);
        $relationship = $this->relationshipOrNull($relationship);
        // relationship-roles lane (W-0492): the word counts as the word of each head, so only a head changes it. An unchanged word passes.
        if ($relationship !== $target->relationship && ! $this->namesMembers($byId, $householdId, 'set_role')) {
            return __(self::HEAD_NAMES);
        }
        // A relationship written in free words before the list existed stays until the head changes it.
        if ($relationship !== null && ! app(\App\Services\Relationships\Ties::class)->known($byId, $relationship) && $relationship !== $target->relationship) { // relationship-roles lane (W-0492)
            return __('Choose one of the listed relationships.');
        }
        if ($target->role === 'head' && $role !== 'head') {
            $other = $this->otherHead($householdId, $userId);
            if ($other === null) {
                return __('A household keeps one head. Make another member the head first.');
            }
            if ($problem = $this->passAgency($byId, $householdId, $userId, $other)) {
                return $problem;
            }
        }
        DB::table('household_members')->where('id', $target->id)->update(['role' => $role, 'relationship' => $relationship, 'updated_at' => now()] + ($this->hasMinorFlag() ? ['is_minor' => $minor] : []));
        // A head needs no successor entry, and a child or a guest cannot be one.
        if ($role !== 'adult') {
            $this->forgetSuccessor($householdId, [$userId]);
        }
        // household-kit lane: the grants from the preset follow the new role.
        $this->kit()->syncGrants($householdId, false);

        return null;
    }

    /** The head picks how the household decides. The rule is recorded and shown to every member. */
    public function setRule(string $byId, string $householdId, string $rule): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head' && $this->membership($byId, $householdId)?->role !== 'adult') {
            return __('Only the head of the household changes how it decides.');
        }
        if (! in_array($rule, self::RULES, true)) {
            return __('Choose one of the listed rules.');
        }
        // household-kit lane: the rule is the delegation preset. Changing it is a household act, and the rail follows it.
        if ($problem = $this->kit()->gate($byId, $householdId, 'set_preset', ['preset' => $rule], __('Only the head of the household changes how it decides.'))) {
            return $problem;
        }
        DB::table('households')->where('id', $householdId)->update(['decision_rule' => $rule, 'updated_at' => now()]);
        // household-rules lane (W-0719): with per-setting rules the preset is written into them, so the household acts as it chose.
        if (app(HouseholdRules::class)->on()) {
            app(HouseholdRules::class)->writePreset($byId, $householdId, $rule);
        }
        $this->kit()->syncGrants($householdId, true);

        return null;
    }

    /** The head names the adult who becomes head when the head leaves or closes their account. Null clears the name. */
    public function setSuccessor(string $byId, string $householdId, ?string $userId): ?string
    {
        // household-rules lane (W-0719): with per-setting rules the succession rule decides, after the choice is checked.
        $rules = app(HouseholdRules::class);
        if (! $rules->on() && $this->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household names who takes over.');
        }
        $next = $userId !== null ? $this->membership($userId, $householdId) : null;
        if ($userId !== null && ($next?->role !== 'adult' || ! empty($next->is_minor))) {
            return __('Choose an adult who has joined the household.');
        }
        if ($rules->on() && ($problem = $this->kit()->gate($byId, $householdId, 'set_successor', ['user_id' => $userId], __('Only the head of the household names who takes over.')))) {
            return $problem;
        }
        DB::table('households')->where('id', $householdId)->update(['successor_user_id' => $userId, 'updated_at' => now()]);

        return null;
    }

    /**
     * The head registers the household with a community they belong to. The household becomes a
     * formal organization there, and its name goes on the public record.
     *
     * The organization and the link from the household to it are written in one transaction. When
     * the link cannot be written, the organization is undone with it, so no organization is left
     * without a household. A refusal by the organizations module changes nothing and is kept on
     * the record there.
     */
    public function register(string $byId, string $householdId, string $jurisdictionId): ?string
    {
        // household-rules lane (W-0719): with per-setting rules the registration rule decides, after the choice is checked.
        $rules = app(HouseholdRules::class);
        if (! $rules->on() && $this->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household registers it.');
        }
        if ($this->registeredOrg($householdId) !== null) {
            return __('This household is already registered.');
        }
        $registrar = app(HouseholdRegistrar::class);
        if (! in_array($jurisdictionId, array_column($registrar->places($byId), 'id'), true)) {
            return __('Choose a community you belong to.');
        }
        if ($rules->on() && ($problem = $this->kit()->gate($byId, $householdId, 'register', ['jurisdiction_id' => $jurisdictionId], __('Only the head of the household registers it.')))) {
            return $problem;
        }
        try {
            return DB::transaction(function () use ($registrar, $byId, $householdId, $jurisdictionId) {
                // The row is held for the length of the transaction, so two requests cannot both register it.
                $household = DB::table('households')->where('id', $householdId)->whereNull('deleted_at')->lockForUpdate()->first();
                if (! $household) {
                    throw new RegistrationUndone;
                }
                if ($this->registeredOrg($householdId) !== null) {
                    return __('This household is already registered.');
                }
                try {
                    $organizationId = $registrar->register($byId, (string) $household->name, $jurisdictionId);
                } catch (ConstitutionalViolation $e) {
                    // The refusal is caught inside the transaction, so the record of it is kept.
                    return $e->getMessage();
                }
                $linked = DB::table('households')->where('id', $householdId)->whereNull('deleted_at')->update(['organization_id' => $organizationId, 'updated_at' => now()]);
                if ($linked !== 1) {
                    throw new RegistrationUndone;
                }

                return null;
            });
        } catch (RegistrationUndone) {
            return __('The household could not be registered. Nothing was changed. Try again.');
        }
    }

    /** The head withdraws the registration. The household is private again. */
    public function withdraw(string $byId, string $householdId): ?string
    {
        // household-rules lane (W-0719): with per-setting rules the registration rule decides, after the state is checked.
        $rules = app(HouseholdRules::class);
        if (! $rules->on() && $this->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household withdraws the registration.');
        }
        $organizationId = DB::table('households')->where('id', $householdId)->value('organization_id');
        if ($organizationId === null) {
            return __('This household is not registered.');
        }
        // A closing account of the last member withdraws without a rule: nobody is left to agree.
        if ($rules->on() && ! $this->closingLast && ($problem = $this->kit()->gate($byId, $householdId, 'withdraw', [], __('Only the head of the household withdraws the registration.')))) {
            return $problem;
        }
        if ($this->registeredOrg($householdId) === null) {
            // The organization was dissolved from its own page. Only the link is left to clear.
            DB::table('households')->where('id', $householdId)->update(['organization_id' => null, 'updated_at' => now()]);

            return null;
        }
        $registrar = app(HouseholdRegistrar::class);
        // The withdrawal is a filing in the agent's own name. Another head cannot file it.
        if (($registrar->describe([(string) $organizationId])[(string) $organizationId]['agent_user_id'] ?? null) !== $byId) {
            return __('The household is registered in the name of another head. That person withdraws the registration.');
        }
        if ($problem = $registrar->withdrawBlocker((string) $organizationId)) {
            return $problem;
        }
        try {
            $registrar->withdraw($byId, (string) $organizationId);
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }
        // When this write is lost, the household still shows as private, because a dissolved
        // organization is no registration. The next withdrawal clears the link.
        DB::table('households')->where('id', $householdId)->update(['organization_id' => null, 'updated_at' => now()]);

        return null;
    }

    /**
     * Call this before a person's account closes. In each household they head alone, the named
     * successor becomes head. With nobody named, the adult who joined first becomes head. A household
     * with no other member is closed, and its registration is withdrawn. A household whose
     * other members are all children or guests stays open with no head. The person then leaves every
     * household.
     *
     * Returns one entry for each household the person was in. "outcome" is left, passed_on, closed
     * or no_head. "head_user_id" is the new head when there is one. "registration_problem" is the
     * sentence the organizations module gave when it refused the hand-over or the withdrawal.
     *
     * @return list<array{household_id: string, outcome: string, head_user_id: ?string, registration_problem: ?string}>
     */
    public function accountClosing(string $userId): array
    {
        $report = [];
        $rows = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->whereIn('m.status', ['active', 'invited'])->get(['m.id', 'm.household_id', 'm.role', 'm.status', 'h.organization_id']);
        foreach ($rows as $row) {
            $householdId = (string) $row->household_id;
            $entry = ['household_id' => $householdId, 'outcome' => 'left', 'head_user_id' => null, 'registration_problem' => null];
            if ($row->status === 'active' && $row->role === 'head') {
                $other = $this->otherHead($householdId, $userId);
                $heir = $other ?? $this->successor($householdId, $userId)
                    ?? DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->where('role', 'adult')->where('user_id', '!=', $userId)->orderBy('joined_at')->value('user_id');
                $others = DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->where('user_id', '!=', $userId)->exists();
                if ($heir !== null) {
                    // A refusal to hand the organization on does not hold up the closing account.
                    $entry['registration_problem'] = $this->passAgency($userId, $householdId, $userId, (string) $heir);
                    if ($entry['registration_problem'] !== null) {
                        // The person's own filing was refused. The node passes the record on itself.
                        $entry['registration_problem'] = $this->passAgencyBySystem($householdId, (string) $heir, __('The account of the registered contact closed. The household passed to its next head.'));
                    }
                    DB::table('household_members')->where('household_id', $householdId)->where('user_id', $heir)->update(['role' => 'head', 'updated_at' => now()]);
                    $entry['outcome'] = $other !== null ? 'left' : 'passed_on';
                    $entry['head_user_id'] = (string) $heir;
                } elseif (! $others) {
                    if ($row->organization_id !== null) {
                        // household-rules lane (W-0719): the last member closing an account withdraws with no rule to pass.
                        $this->closingLast = true;
                        try {
                            $entry['registration_problem'] = $this->withdraw($userId, $householdId);
                        } finally {
                            $this->closingLast = false;
                        }
                    }
                    DB::table('households')->where('id', $householdId)->update(['deleted_at' => now(), 'updated_at' => now()]);
                    $entry['outcome'] = 'closed';
                } else {
                    $entry['outcome'] = 'no_head';
                }
                $this->forgetSuccessor($householdId, array_values(array_filter([$userId, $heir !== null ? (string) $heir : null])));
            }
            DB::table('household_members')->where('id', $row->id)->update(['status' => 'left', 'updated_at' => now()]);
            $this->forgetSuccessor($householdId, [$userId]);
            $report[] = $entry;
        }

        return $report;
    }

    /** Another active head of the household, the one who joined first. */
    private function otherHead(string $householdId, string $exceptUserId): ?string
    {
        $id = DB::table('household_members')->where('household_id', $householdId)->where('role', 'head')->where('status', 'active')
            ->where('user_id', '!=', $exceptUserId)->orderBy('joined_at')->value('user_id');

        return $id !== null ? (string) $id : null;
    }

    /** The named successor, when that person is still an adult member of the household. */
    private function successor(string $householdId, string $exceptUserId): ?string
    {
        $id = DB::table('households')->find($householdId)->successor_user_id ?? null;
        if ($id === null || (string) $id === $exceptUserId || $this->membership((string) $id, $householdId)?->role !== 'adult') {
            return null;
        }

        return (string) $id;
    }

    /** Clears the successor entry when it names one of these people. */
    private function forgetSuccessor(string $householdId, array $userIds): void
    {
        $named = DB::table('households')->find($householdId)->successor_user_id ?? null;
        if ($named !== null && in_array((string) $named, $userIds, true)) {
            DB::table('households')->where('id', $householdId)->update(['successor_user_id' => null, 'updated_at' => now()]);
        }
    }

    /**
     * A registered household has one agent in the organizations module. When that agent stops
     * being head, the next head becomes the agent. Returns a sentence when the hand-over is refused.
     */
    private function passAgency(string $byId, string $householdId, string $fromUserId, string $toUserId): ?string
    {
        $organizationId = $this->registeredOrg($householdId);
        if ($organizationId === null) {
            return null;
        }
        $registrar = app(HouseholdRegistrar::class);
        if (($registrar->describe([$organizationId])[$organizationId]['agent_user_id'] ?? null) !== $fromUserId) {
            return null;
        }
        // The hand-over is a filing in the agent's own name. Nobody else files it for them.
        if ($byId !== $fromUserId) {
            return __('This person is the registered agent of the household. They pass the head role on themselves.');
        }
        try {
            $registrar->handOver($fromUserId, $toUserId, $organizationId);
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** The node passes the registration to the new head. Returns a sentence when that is refused too. */
    private function passAgencyBySystem(string $householdId, string $toUserId, string $why): ?string
    {
        $organizationId = $this->registeredOrg($householdId);
        if ($organizationId === null) {
            return null;
        }
        try {
            app(HouseholdRegistrar::class)->handOverBySystem($toUserId, $organizationId, $why);
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * For a household whose head is gone and whose registration still names a closed account, or
     * that has no head at all. The node operator names an adult member. That person becomes head and
     * the registration passes to them. Returns a sentence when it cannot be done.
     */
    public function appointHead(string $householdId, string $userId): ?string
    {
        $member = $this->membership($userId, $householdId);
        if ($member === null || ! in_array($member->role, ['adult', 'head'], true) || ! empty($member->is_minor)) {
            return __('This person is not an adult member of the household.');
        }
        $head = DB::table('household_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.household_id', $householdId)
            ->where('m.role', 'head')->where('m.status', 'active')->where('m.user_id', '!=', $userId)->whereNotIn('u.status', ['closed', 'deceased'])->exists();
        if ($head) {
            return __('This household has a head. The head passes the role on from the Household page.');
        }
        $problem = $this->passAgencyBySystem($householdId, $userId, __('The box operator named a new head for a household that had none.'));
        if ($problem !== null) {
            return $problem;
        }
        // A head whose account is closed leaves the household. Their membership row is kept as history.
        $gone = DB::table('household_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.household_id', $householdId)
            ->where('m.status', 'active')->whereIn('u.status', ['closed', 'deceased'])->pluck('m.id');
        if ($gone->isNotEmpty()) {
            DB::table('household_members')->whereIn('id', $gone)->update(['status' => 'left', 'updated_at' => now()]);
        }
        DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->update(['role' => 'head', 'updated_at' => now()]);

        return null;
    }

    /**
     * The id of the household's organization while that organization stands. An organization that
     * was dissolved from its own page, or that no longer exists, does not count as a registration.
     */
    private function registeredOrg(string $householdId): ?string
    {
        $id = DB::table('households')->where('id', $householdId)->value('organization_id');
        if ($id === null) {
            return null;
        }
        $org = app(HouseholdRegistrar::class)->describe([(string) $id])[(string) $id] ?? null;

        return $org !== null && $org['status'] !== 'dissolved' ? (string) $id : null;
    }

    /** A new shared calendar or task list, owned by the household. Any member but a guest makes one. */
    public function addSpace(string $userId, string $householdId, string $kind, string $name): ?string
    {
        $m = $this->membership($userId, $householdId);
        if (! $m || $m->role === 'guest') {
            return __('Guests read what is shared. They do not add to it.');
        }
        // household-rules lane (W-0719): with per-setting rules the shared spaces rule decides who adds one.
        if (app(HouseholdRules::class)->on() && trim($name) === '') {
            return __('Enter a name.');
        }
        if (app(HouseholdRules::class)->on() && ($problem = $this->kit()->gate($userId, $householdId, 'add_space', ['kind' => $kind === 'calendar' ? 'calendar' : 'tasks', 'name' => mb_substr(trim($name), 0, 80)], __('Guests read what is shared. They do not add to it.')))) {
            return $problem;
        }
        $row = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'household_id' => $householdId, 'name' => mb_substr(trim($name), 0, 80), 'created_at' => now(), 'updated_at' => now()];
        $kind === 'calendar' ? DB::table('personal_calendars')->insert($row + ['source' => 'native']) : DB::table('task_projects')->insert($row);

        return null;
    }

    /** What the household page shows. */
    public function view(string $userId): array
    {
        $home = $this->home($userId);
        $mine = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->whereIn('m.status', ['active', 'invited'])->orderBy('h.created_at')->get(['h.id', 'h.name', 'h.organization_id', 'm.role', 'm.status', 'm.invited_by']);
        $names = fn ($ids) => DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name', 'email'])->keyBy('id');
        $out = ['home_id' => $home->id, 'households' => [], 'invitations' => [], 'rules' => self::RULES, 'relationships' => app(\App\Services\Relationships\Ties::class)->words($userId)]; // relationship-roles lane (W-0492)
        $rows = DB::table('households')->whereIn('id', $mine->pluck('id'))->get()->keyBy('id');
        $registered = $mine->where('status', 'active')->pluck('organization_id')->filter()->map(fn ($v) => (string) $v)->values()->all();
        $registrations = $registered ? app(HouseholdRegistrar::class)->describe($registered) : [];
        $stands = fn ($id) => $id !== null && (($registrations[(string) $id]['status'] ?? 'dissolved') !== 'dissolved');
        foreach ($mine as $h) {
            if ($h->status === 'invited') {
                $by = $h->invited_by ? $names([$h->invited_by])->first() : null;
                $out['invitations'][] = ['id' => $h->id, 'name' => $h->name, 'role' => $h->role, 'by' => $by ? ($by->display_name ?: $by->name) : ''];

                continue;
            }
            $members = DB::table('household_members')->where('household_id', $h->id)->whereIn('status', ['active', 'invited'])->orderBy('created_at')->get();
            $people = $names($members->pluck('user_id'));
            // household-kit lane: the preset, open proposals, succession triggers and the organization toolkit.
            $kit = $this->kit()->view((string) $h->id, $userId);
            $out['households'][] = [
                'id' => $h->id, 'name' => $h->name, 'my_role' => $h->role, 'registered' => $stands($h->organization_id),
                'registration' => $stands($h->organization_id) ? ['organization_id' => (string) $h->organization_id, 'community' => $registrations[(string) $h->organization_id]['community'] ?? ''] : null,
                'decision_rule' => $rows[$h->id]->decision_rule ?? self::RULES[0],
                'successor_user_id' => $rows[$h->id]->successor_user_id ?? null,
                'members' => $members->map(fn ($m) => ['user_id' => $m->user_id, 'name' => ($people[$m->user_id]->display_name ?? null) ?: ($people[$m->user_id]->name ?? ''),
                    'email' => $h->role === 'head' ? ($people[$m->user_id]->email ?? null) : null, 'role' => $m->role, 'relationship' => $m->relationship, 'is_minor' => ! empty($m->is_minor), 'status' => $m->status, 'me' => (string) $m->user_id === $userId])->values(),
                'link_invites' => ($h->role === 'head' || $kit['may_act']) ? $this->linkInvites((string) $h->id) : [],
                'calendars' => DB::table('personal_calendars')->where('household_id', $h->id)->orderBy('name')->get(['id', 'name']),
                'task_lists' => DB::table('task_projects')->where('household_id', $h->id)->orderBy('name')->get(['id', 'name']),
                'notes' => DB::table('personal_notes')->where('household_id', $h->id)->whereNull('deleted_at')->where('status', 'active')->count(),
                'kit' => $kit,
                // household-rules lane (W-0719): who decides each setting, open requests for a second person, and confirmed go-aheads.
                'rules' => app(HouseholdRules::class)->view((string) $h->id, $userId),
                // household-of-one lane (W-0491): "Just you" while one person is in it. With one adult no rule, successor or confirmation is asked.
                'just_you' => app(HomeHousehold::class)->justYou((string) $h->id),
                'one_adult' => app(HomeHousehold::class)->oneAdult((string) $h->id),
                // Lane people (W-0789): people the head added by name, with no account. Claimed records stay as history.
                'people' => $this->records((string) $h->id),
                // Lane people (W-0778, S9.5): the setup steps the head switched on for a child, and the steps the head may switch.
                'setup_shown' => $this->shownSteps((string) $h->id),
                'setup_switchable' => $h->role === 'head' && $this->hasShownTable() ? SetupSteps::childSwitchable() : [],
            ];
        }
        // household-of-one lane (W-0491): after joining another household the person keeps or leaves their household of one.
        $out['home_choice'] = app(HomeHousehold::class)->choice($userId);

        return $out;
    }

    // ── Relationship roles, the minor flag, and invite links for people with no account yet ──

    /** What a member is to the household. The head picks one for each person. */
    public const RELATIONSHIPS = ['partner', 'parent', 'child', 'relative', 'housemate', 'carer', 'friend', 'guest'];

    /** An invite link works for this many days unless the head picks another number. */
    public const LINK_DAYS = 7;

    private ?bool $minorFlag = null;

    /** household-rules lane (W-0719): true while the last member's closing account withdraws the registration. */
    private bool $closingLast = false;

    private ?bool $linkTable = null;

    /**
     * The head makes a one-time link for a person who has no account on this node. The head passes
     * the link on; the node sends no mail. The person who makes an account through the link joins
     * the household with the chosen role. Returns a sentence when it cannot be done.
     */
    public function linkInvite(string $byId, string $householdId, string $name, string $email, string $role, ?string $relationship, bool $minor = false, int $days = self::LINK_DAYS): ?string
    {
        // household-kit lane: the household preset decides who makes an invite link.
        if ($problem = $this->kit()->gate($byId, $householdId, 'link', ['name' => $name, 'email' => $email, 'role' => $role, 'relationship' => $relationship, 'minor' => $minor, 'days' => $days], __('Only the head of the household invites people.'))) {
            return $problem;
        }
        if (! $this->hasLinkTable()) {
            return __('Invite links are not set up on this box yet.');
        }
        if (\App\Support\RegistrationGate::mode() === 'closed') {
            return __('This box does not take new accounts. The operator of the box makes the account first.');
        }
        $name = mb_substr(trim($name), 0, 120);
        $email = mb_strtolower(trim($email));
        if ($name === '' || ! RealPeople::isReal($email)) {
            return __('Enter the name and a working email address of the person.');
        }
        if (RealPeople::byEmail($email)) {
            return __('That person already has an account on this box. Invite them with their email address instead.');
        }
        $relationship = $this->relationshipOrNull($relationship);
        // relationship-roles lane (W-0492): the word counts as the word of each head, so only a head writes it.
        if ($relationship !== null && ! $this->namesMembers($byId, $householdId, 'link')) {
            return __(self::HEAD_NAMES);
        }
        // relationship-roles lane (W-0492): the list is the starting words plus the inviter's own words (Ties).
        if ($relationship !== null && ! app(\App\Services\Relationships\Ties::class)->known($byId, $relationship)) {
            return __('Choose one of the listed relationships.');
        }
        if (DB::table('household_link_invites')->where('household_id', $householdId)->where('email', $email)->where('status', 'pending')->where('expires_at', '>', now())->exists()) {
            return __('That person already has an invite link. Cancel it to make a new one.');
        }
        $inviter = User::query()->find($byId);
        if (! $inviter) {
            return __('Only the head of the household invites people.');
        }
        [$role, $minor] = $this->shape(in_array($role, ['adult', 'child', 'guest'], true) ? $role : 'adult', $minor);
        try {
            DB::transaction(function () use ($inviter, $byId, $householdId, $name, $email, $role, $relationship, $minor, $days) {
                [, $invite] = app(InviteService::class)->mint($inviter, ['kind' => Invite::KIND_HOUSEHOLD, 'household_id' => $householdId, 'max_uses' => 1, 'ttl_days' => max(1, min(30, $days))]);
                DB::table('household_link_invites')->insert(['id' => (string) Str::uuid(), 'household_id' => $householdId, 'invite_id' => (string) $invite->getKey(),
                    'name' => $name, 'email' => $email, 'role' => $role, 'relationship' => $relationship, 'is_minor' => $minor, 'status' => 'pending',
                    'invited_by' => $byId, 'expires_at' => $invite->expires_at, 'created_at' => now(), 'updated_at' => now()]);
            });
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** The head cancels a link that nobody has used. The link stops working at once. */
    public function cancelLink(string $byId, string $householdId, string $linkId): ?string
    {
        // household-kit lane: the household preset decides who cancels an invite link.
        if ($problem = $this->kit()->gate($byId, $householdId, 'cancel_link', ['link_id' => $linkId], __('Only the head of the household cancels an invite link.'))) {
            return $problem;
        }
        $row = $this->hasLinkTable() ? DB::table('household_link_invites')->where('id', $linkId)->where('household_id', $householdId)->where('status', 'pending')->first() : null;
        if (! $row) {
            return __('That invite link is not open.');
        }
        DB::table('household_link_invites')->where('id', $row->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
        $handle = DB::table('invites')->where('id', $row->invite_id)->value('handle');
        if ($handle !== null) {
            app(InviteService::class)->revoke((string) $handle);
        }

        return null;
    }

    /** True while this person can still join through the link: it is unused, not cancelled, not expired, and they are not a member yet. */
    public function linkOpenFor(string $inviteId, string $userId): bool
    {
        return $this->openLink($inviteId, $userId) !== null;
    }

    /**
     * The person who came through an invite link joins the household with the role the head chose.
     * A link admits one person, once. Returns false when the link is used, cancelled or expired.
     */
    public function joinByLink(string $inviteId, string $userId): bool
    {
        $row = $this->openLink($inviteId, $userId);
        if (! $row) {
            return false;
        }

        return DB::transaction(function () use ($row, $userId): bool {
            // Only the first person to arrive changes the link from pending to joined.
            if (DB::table('household_link_invites')->where('id', $row->id)->where('status', 'pending')->update(['status' => 'joined', 'joined_user_id' => $userId, 'updated_at' => now()]) !== 1) {
                return false;
            }
            [$role, $minor] = $this->shape(in_array($row->role, ['adult', 'child', 'guest'], true) ? (string) $row->role : 'adult', (bool) $row->is_minor);
            $set = ['role' => $role, 'relationship' => $row->relationship, 'status' => 'active', 'invited_by' => $row->invited_by, 'joined_at' => now(), 'updated_at' => now()]
                + ($this->hasMinorFlag() ? ['is_minor' => $minor] : []);
            $old = DB::table('household_members')->where('household_id', $row->household_id)->where('user_id', $userId)->first();
            $old ? DB::table('household_members')->where('id', $old->id)->update($set)
                : DB::table('household_members')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $row->household_id, 'user_id' => $userId, 'created_at' => now()]);

            return true;
        });
    }

    /** The open link row for an invite, when this person may still use it. */
    private function openLink(string $inviteId, string $userId): ?object
    {
        if (! $this->hasLinkTable()) {
            return null;
        }
        $row = DB::table('household_link_invites as l')->join('households as h', 'h.id', '=', 'l.household_id')->whereNull('h.deleted_at')
            ->where('l.invite_id', $inviteId)->where('l.status', 'pending')->where('l.expires_at', '>', now())->select('l.*')->first();

        return $row && ! $this->membership($userId, (string) $row->household_id) ? $row : null;
    }

    /** @return list<array<string, mixed>> the open invite links of a household, with the address the head passes on */
    private function linkInvites(string $householdId): array
    {
        if (! $this->hasLinkTable()) {
            return [];
        }

        // Lane address (W-0777): the link starts with the box address (reach, then home network, then the
        // page address), so a page opened at localhost does not hand out a localhost link. The note says
        // which kind of address the link uses.
        $base = BoxAddress::base();
        $note = BoxAddress::note();

        return DB::table('household_link_invites as l')->join('invites as i', 'i.id', '=', 'l.invite_id')->whereNull('i.revoked_at')
            ->where('l.household_id', $householdId)->where('l.status', 'pending')->where('l.expires_at', '>', now())->orderBy('l.created_at')
            ->get(['l.id', 'l.name', 'l.email', 'l.role', 'l.relationship', 'l.is_minor', 'l.expires_at', 'i.handle'])
            ->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'email' => $l->email, 'role' => $l->role, 'relationship' => $l->relationship,
                'is_minor' => (bool) $l->is_minor, 'expires_at' => \Illuminate\Support\Carbon::parse($l->expires_at)->toIso8601String(),
                'url' => $base.'/i/'.$l->handle, 'note' => $note])->values()->all();
    }

    /**
     * The role and the minor flag that go together. A minor is a child or a guest, so a minor has
     * no head rights and cannot be named to take over. The child role always means a minor.
     *
     * @return array{0:string,1:bool}
     */
    private function shape(string $role, bool $minor): array
    {
        if ($role === 'child' || ($minor && $role === 'adult')) {
            return ['child', true];
        }

        return [$role, $minor && $role === 'guest'];
    }

    private function relationshipOrNull(?string $relationship): ?string
    {
        $relationship = $relationship !== null ? mb_substr(trim($relationship), 0, 60) : '';

        return $relationship !== '' ? $relationship : null;
    }

    /** household-kit lane: the one check for household acts under the delegation preset. */
    private function kit(): HouseholdKit
    {
        return app(HouseholdKit::class);
    }

    private const HEAD_NAMES = 'Only a head of the household sets the relationship word of a member.';

    /**
     * relationship-roles lane (W-0492): may this person write the relationship word of a member? A head
     * may. So may an act that every adult agreed to, while it runs. The word of a member counts as the
     * word of each head (Ties), and rules read it, so another member does not write it.
     */
    private function namesMembers(string $byId, string $householdId, string $act): bool
    {
        return $this->membership($byId, $householdId)?->role === 'head' || $this->kit()->running($householdId, $act);
    }

    /** True when the membership table has the minor flag. Older test fixtures do not. */
    private function hasMinorFlag(): bool
    {
        return $this->minorFlag ??= Schema::hasColumn('household_members', 'is_minor');
    }

    private function hasLinkTable(): bool
    {
        return $this->linkTable ??= Schema::hasTable('household_link_invites') && Schema::hasTable('invites');
    }

    // ── Lane people (W-0778, W-0789): person records with no account, and the steps a head shows a child ──

    /** A claim link works for this many days. */
    public const CLAIM_DAYS = 7;

    private ?bool $recordTable = null;

    private ?bool $shownTable = null;

    /**
     * W-0789: the head adds a person with a name only. The record has no email, no sign-in and no
     * voting or candidacy right. A child record counts as the role child for the setup step list.
     * Returns a sentence when it cannot be done.
     */
    public function addPerson(string $byId, string $householdId, string $name, string $role, ?string $relationship): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household adds a person.');
        }
        if (! $this->hasRecordTable()) {
            return __('Adding a person with no email is not set up on this box yet.');
        }
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            return __('Enter the name of the person.');
        }
        $relationship = $this->relationshipOrNull($relationship);
        if ($relationship !== null && ! app(\App\Services\Relationships\Ties::class)->known($byId, $relationship)) {
            return __('Choose one of the listed relationships.');
        }
        $role = in_array($role, HouseholdPersonRecord::ROLES, true) ? $role : 'child';
        [$role, $minor] = $this->shape($role, $role === 'child');
        HouseholdPersonRecord::query()->create([
            'household_id' => $householdId, 'name' => $name, 'role' => $role, 'relationship' => $relationship,
            'is_minor' => $minor, 'status' => HouseholdPersonRecord::STATUS_UNCLAIMED, 'created_by' => $byId,
        ]);

        return null;
    }

    /** The head removes a record nobody has claimed. The row is kept, marked removed. */
    public function removePerson(string $byId, string $householdId, string $recordId): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household removes a person.');
        }
        $record = $this->openRecord($householdId, $recordId);
        if ($record === null) {
            return __('The record of that person cannot be changed.');
        }
        $this->revokeClaimLink($record);
        $record->forceFill(['status' => HouseholdPersonRecord::STATUS_REMOVED, 'claim_invite_id' => null])->save();
        $record->delete();

        return null;
    }

    /**
     * W-0789: the head makes a one-time link for the person of a record. The person opens it, makes
     * an account or signs in, and the record becomes that account. A new link replaces the old one.
     *
     * @return array{0: ?string, 1: ?string} a sentence when it cannot be done, and the link
     */
    public function claimLink(string $byId, string $householdId, string $recordId, ?\Illuminate\Http\Request $request = null): array
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return [__('Only the head of the household makes this link.'), null];
        }
        $record = $this->openRecord($householdId, $recordId);
        $inviter = User::query()->find($byId);
        if ($record === null || $inviter === null) {
            return [__('The record of that person cannot be changed.'), null];
        }
        if (\App\Support\RegistrationGate::mode() === 'closed') {
            return [__('This box does not take new accounts. The box owner joins the record to an account.'), null];
        }
        try {
            $code = DB::transaction(function () use ($inviter, $householdId, $record) {
                $this->revokeClaimLink($record);
                [$code, $invite] = app(InviteService::class)->mint($inviter, ['kind' => Invite::KIND_HOUSEHOLD, 'household_id' => $householdId,
                    'label' => $record->name, 'max_uses' => 1, 'ttl_days' => self::CLAIM_DAYS]);
                $record->forceFill(['claim_invite_id' => (string) $invite->getKey()])->save();

                return $code;
            });
        } catch (\InvalidArgumentException $e) {
            return [$e->getMessage(), null];
        }

        return [null, BoxAddress::link('/household/claim/'.$code, $request)];
    }

    /** The open record a claim link points at, or null when the link is not for an open record. */
    public function recordForInvite(string $inviteId): ?HouseholdPersonRecord
    {
        if (! $this->hasRecordTable()) {
            return null;
        }
        $record = HouseholdPersonRecord::query()->where('claim_invite_id', $inviteId)->where('status', HouseholdPersonRecord::STATUS_UNCLAIMED)->first();

        return $record !== null && DB::table('households')->where('id', $record->household_id)->whereNull('deleted_at')->exists() ? $record : null;
    }

    /**
     * The person who made a new account through a claim link takes the record. Returns false when
     * the link is not open. An account that existed before is never joined here: see offerByInvite.
     */
    public function claimByInvite(string $inviteId, string $userId): bool
    {
        $record = $this->recordForInvite($inviteId);

        return $record !== null && $this->claim($record, $userId, $userId) === null;
    }

    /**
     * An account that already exists opened a claim link (signed in, or by signing in). The account
     * is invited, never joined at once: the person sees the invitation on /household and accepts or
     * refuses it, like an offer of the box owner (design S9.4). On accept the record becomes that
     * account; on refuse the record is open again. The link is spent. Returns false when the link is
     * not open or the account is already in the household.
     */
    public function offerByInvite(string $inviteId, string $userId): bool
    {
        $record = $this->recordForInvite($inviteId);
        if ($record === null) {
            return false;
        }
        $householdId = (string) $record->household_id;
        $row = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->first();
        if ($row && $row->status !== 'left') {
            return false;
        }
        $done = DB::transaction(function () use ($record, $row, $userId, $householdId): bool {
            if (DB::table('household_person_records')->where('id', $record->id)->where('status', HouseholdPersonRecord::STATUS_UNCLAIMED)
                ->update(['status' => HouseholdPersonRecord::STATUS_OFFERED, 'claimed_user_id' => $userId, 'claimed_by' => $userId, 'updated_at' => now()]) !== 1) {
                return false;
            }
            [$role, $minor] = $this->shape((string) $record->role, (bool) $record->is_minor);
            $set = ['role' => $role, 'relationship' => $record->relationship, 'status' => 'invited', 'invited_by' => $record->created_by, 'joined_at' => null, 'updated_at' => now()]
                + ($this->hasMinorFlag() ? ['is_minor' => $minor] : []);
            $row ? DB::table('household_members')->where('id', $row->id)->update($set)
                : DB::table('household_members')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $userId, 'created_at' => now()]);

            return true;
        });
        if (! $done) {
            return false;
        }
        $this->revokeClaimLink($record);
        $this->noticeInvite($userId, $householdId);

        return true;
    }

    /**
     * W-0789: the box owner offers a record to an account that exists on this box. The caller checks
     * that the actor is the box owner. The box owner must also be the head of the household, and the
     * household's rules for an invitation apply. The account is invited, never joined at once: the
     * person sees the invitation on /household and accepts or refuses it (design S2.2, S9.4). On
     * accept the record becomes that account; on refuse the record is open again.
     * Returns a sentence when it cannot be done.
     */
    public function claimForAccount(string $byId, string $householdId, string $recordId, string $email): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household offers a person to an account.');
        }
        if ($problem = $this->kit()->refusal($byId, $householdId, 'invite', __('Only the head of the household invites people.'))) {
            return $problem;
        }
        $record = $this->openRecord($householdId, $recordId);
        if ($record === null) {
            return __('The record of that person cannot be changed.');
        }
        $user = RealPeople::byEmail($email);
        if (! $user) {
            return __('No account on this box has that email address.');
        }
        $userId = (string) $user->id;
        $row = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->first();
        if ($row && $row->status !== 'left') {
            return $row->status === 'active' ? __('That account is already a member of this household.') : __('That person is already invited.');
        }
        $done = DB::transaction(function () use ($record, $row, $userId, $byId, $householdId): bool {
            // Only an open record is offered. It waits for the person's answer and takes no claim link meanwhile.
            if (DB::table('household_person_records')->where('id', $record->id)->where('status', HouseholdPersonRecord::STATUS_UNCLAIMED)
                ->update(['status' => HouseholdPersonRecord::STATUS_OFFERED, 'claimed_user_id' => $userId, 'claimed_by' => $byId, 'updated_at' => now()]) !== 1) {
                return false;
            }
            [$role, $minor] = $this->shape((string) $record->role, (bool) $record->is_minor);
            $set = ['role' => $role, 'relationship' => $record->relationship, 'status' => 'invited', 'invited_by' => $byId, 'joined_at' => null, 'updated_at' => now()]
                + ($this->hasMinorFlag() ? ['is_minor' => $minor] : []);
            $row ? DB::table('household_members')->where('id', $row->id)->update($set)
                : DB::table('household_members')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $userId, 'created_at' => now()]);

            return true;
        });
        if (! $done) {
            return __('The record of that person cannot be changed.');
        }
        $this->revokeClaimLink($record);
        $this->noticeInvite($userId, $householdId);

        return null;
    }

    /** The person answered an invitation. A record offered to them is claimed on accept and open again otherwise. */
    private function settleOffer(string $householdId, string $userId, bool $accept): void
    {
        if (! $this->hasRecordTable()) {
            return;
        }
        $q = DB::table('household_person_records')->where('household_id', $householdId)->where('claimed_user_id', $userId)
            ->where('status', HouseholdPersonRecord::STATUS_OFFERED)->whereNull('deleted_at');
        if ($accept) {
            if ($q->update(['status' => HouseholdPersonRecord::STATUS_CLAIMED, 'claimed_at' => now(), 'updated_at' => now()]) > 0) {
                rescue(fn () => $this->kit()->syncGrants($householdId, false), null, false);
            }
        } else {
            $q->update(['status' => HouseholdPersonRecord::STATUS_UNCLAIMED, 'claimed_user_id' => null, 'claimed_by' => null, 'updated_at' => now()]);
        }
    }

    /**
     * S9.5: the head switches a step on, or back off, for the children of the household. Only a
     * step that the step list hides from a child by default can be switched.
     */
    public function setShown(string $byId, string $householdId, string $stepId, bool $shown): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household chooses what a child sees.');
        }
        if (! $this->hasShownTable()) {
            return __('This choice is not set up on this box yet.');
        }
        if (! in_array($stepId, SetupSteps::childSwitchable(), true)) {
            return __('That step is not one a child is kept from.');
        }
        $where = ['household_id' => $householdId, 'step_id' => $stepId];
        if ($shown) {
            if (! DB::table('household_setup_shown')->where($where)->exists()) {
                DB::table('household_setup_shown')->insert($where + ['id' => (string) Str::uuid(), 'set_by' => $byId, 'created_at' => now(), 'updated_at' => now()]);
            }
        } else {
            DB::table('household_setup_shown')->where($where)->delete();
        }

        return null;
    }

    /** @return list<string> the steps the head switched on for the children of the household */
    public function shownSteps(string $householdId): array
    {
        return $this->hasShownTable()
            ? DB::table('household_setup_shown')->where('household_id', $householdId)->orderBy('step_id')->pluck('step_id')->map(fn ($v) => (string) $v)->values()->all()
            : [];
    }

    /** The record becomes the account: the record is kept as history and the account joins with its role. */
    private function claim(HouseholdPersonRecord $record, string $userId, string $byId): ?string
    {
        if ($this->membership($userId, (string) $record->household_id) !== null) {
            return __('That account is already a member of this household.');
        }
        $done = DB::transaction(function () use ($record, $userId, $byId): bool {
            // Only the first claim changes the record from unclaimed to claimed.
            if (DB::table('household_person_records')->where('id', $record->id)->where('status', HouseholdPersonRecord::STATUS_UNCLAIMED)
                ->update(['status' => HouseholdPersonRecord::STATUS_CLAIMED, 'claimed_user_id' => $userId, 'claimed_by' => $byId, 'claimed_at' => now(), 'updated_at' => now()]) !== 1) {
                return false;
            }
            [$role, $minor] = $this->shape((string) $record->role, (bool) $record->is_minor);
            $set = ['role' => $role, 'relationship' => $record->relationship, 'status' => 'active', 'invited_by' => $record->created_by, 'joined_at' => now(), 'updated_at' => now()]
                + ($this->hasMinorFlag() ? ['is_minor' => $minor] : []);
            $old = DB::table('household_members')->where('household_id', $record->household_id)->where('user_id', $userId)->first();
            $old ? DB::table('household_members')->where('id', $old->id)->update($set)
                : DB::table('household_members')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $record->household_id, 'user_id' => $userId, 'created_at' => now()]);

            return true;
        });
        if (! $done) {
            return __('The record of that person cannot be changed.');
        }
        $this->revokeClaimLink($record);
        rescue(fn () => $this->kit()->syncGrants((string) $record->household_id, false), null, false);

        return null;
    }

    private function revokeClaimLink(HouseholdPersonRecord $record): void
    {
        if ($record->claim_invite_id === null) {
            return;
        }
        $handle = DB::table('invites')->where('id', $record->claim_invite_id)->whereNull('revoked_at')->value('handle');
        if ($handle !== null) {
            app(InviteService::class)->revoke((string) $handle);
        }
    }

    private function openRecord(string $householdId, string $recordId): ?HouseholdPersonRecord
    {
        if (! $this->hasRecordTable()) {
            return null;
        }

        return HouseholdPersonRecord::query()->where('id', $recordId)->where('household_id', $householdId)
            ->where('status', HouseholdPersonRecord::STATUS_UNCLAIMED)->first();
    }

    /** @return list<array<string, mixed>> the person records of a household, open ones first, then claimed ones as history */
    private function records(string $householdId): array
    {
        if (! $this->hasRecordTable()) {
            return [];
        }
        $rows = HouseholdPersonRecord::query()->where('household_id', $householdId)
            ->whereIn('status', [HouseholdPersonRecord::STATUS_UNCLAIMED, HouseholdPersonRecord::STATUS_OFFERED, HouseholdPersonRecord::STATUS_CLAIMED])
            ->orderByRaw("case status when 'unclaimed' then 0 when 'offered' then 1 else 2 end")->orderBy('created_at')->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('claimed_user_id')->filter()->all())->get(['id', 'name', 'display_name'])->keyBy('id');

        return $rows->map(fn (HouseholdPersonRecord $r) => [
            'id' => (string) $r->id, 'name' => $r->name, 'role' => $r->role, 'relationship' => $r->relationship, 'is_minor' => (bool) $r->is_minor,
            'status' => $r->status, 'has_link' => $r->claim_invite_id !== null,
            'claimed_name' => $r->claimed_user_id !== null ? (($names[$r->claimed_user_id]->display_name ?? null) ?: ($names[$r->claimed_user_id]->name ?? null)) : null,
            'claimed_at' => $r->claimed_at?->toIso8601String(),
        ])->values()->all();
    }

    private function hasRecordTable(): bool
    {
        return $this->recordTable ??= Schema::hasTable('household_person_records');
    }

    private function hasShownTable(): bool
    {
        return $this->shownTable ??= Schema::hasTable('household_setup_shown');
    }
}
