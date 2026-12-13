<?php

namespace App\Services\Household;

use App\Domain\Engine\ConstitutionalViolation;
use Illuminate\Support\Facades\DB;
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

    /** The person's own household, made on first use. */
    public function home(string $userId): object
    {
        $h = DB::table('households as h')->join('household_members as m', 'm.household_id', '=', 'h.id')
            ->where('m.user_id', $userId)->where('m.status', 'active')->whereNull('h.deleted_at')
            ->orderByRaw("case when h.created_by = ? then 0 else 1 end", [$userId])->orderBy('h.created_at')->select('h.*')->first();
        if ($h) {
            return $h;
        }
        $name = (string) (DB::table('users')->where('id', $userId)->value('display_name') ?: DB::table('users')->where('id', $userId)->value('name'));

        return $this->create($userId, mb_substr(trim($name) !== '' ? trim($name).' household' : 'My household', 0, 120));
    }

    public function create(string $userId, string $name): object
    {
        $id = (string) Str::uuid();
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
    public function invite(string $byId, string $householdId, string $email, string $role, ?string $relationship): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return 'Only the head of the household invites people.';
        }
        $user = \App\Support\RealPeople::byEmail($email);
        if (! $user) {
            return 'No account on this node has that email address. The person makes an account first.';
        }
        $row = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $user->id)->first();
        if ($row && $row->status !== 'left') {
            return $row->status === 'active' ? 'That person is already a member.' : 'That person is already invited.';
        }
        $set = ['role' => in_array($role, ['adult', 'child', 'guest'], true) ? $role : 'adult', 'relationship' => $relationship ? mb_substr(trim($relationship), 0, 60) : null,
            'status' => 'invited', 'invited_by' => $byId, 'joined_at' => null, 'updated_at' => now()];
        $row ? DB::table('household_members')->where('id', $row->id)->update($set)
            : DB::table('household_members')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $user->id, 'created_at' => now()]);

        return null;
    }

    public function respond(string $userId, string $householdId, bool $accept): bool
    {
        return DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->where('status', 'invited')
            ->update($accept ? ['status' => 'active', 'joined_at' => now(), 'updated_at' => now()] : ['status' => 'left', 'updated_at' => now()]) === 1;
    }

    /**
     * A member leaves, or the head removes one. A household keeps a head: when the last head leaves,
     * the person they named takes over. With nobody named, the head stays.
     */
    public function remove(string $byId, string $householdId, string $userId): ?string
    {
        $by = $this->membership($byId, $householdId);
        $target = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->whereIn('status', ['active', 'invited'])->first();
        if (! $by || ! $target || ($byId !== $userId && $by->role !== 'head')) {
            return 'You cannot remove this member.';
        }
        $heir = null;
        if ($target->role === 'head' && $target->status === 'active') {
            $heir = $this->otherHead($householdId, $userId) ?? $this->successor($householdId, $userId);
            if ($heir === null) {
                return 'A household keeps one head. Name who takes over, or make another member the head first.';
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

        return null;
    }

    public function setRole(string $byId, string $householdId, string $userId, string $role, ?string $relationship): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head' || ! in_array($role, self::ROLES, true)) {
            return 'Only the head of the household changes roles.';
        }
        $target = $this->membership($userId, $householdId);
        if (! $target) {
            return 'That person is not an active member.';
        }
        if ($target->role === 'head' && $role !== 'head') {
            $other = $this->otherHead($householdId, $userId);
            if ($other === null) {
                return 'A household keeps one head. Make another member the head first.';
            }
            if ($problem = $this->passAgency($byId, $householdId, $userId, $other)) {
                return $problem;
            }
        }
        DB::table('household_members')->where('id', $target->id)->update(['role' => $role, 'relationship' => $relationship ? mb_substr(trim($relationship), 0, 60) : null, 'updated_at' => now()]);
        // A head needs no successor entry, and a child or a guest cannot be one.
        if ($role !== 'adult') {
            $this->forgetSuccessor($householdId, [$userId]);
        }

        return null;
    }

    /** The head picks how the household decides. The rule is recorded and shown to every member. */
    public function setRule(string $byId, string $householdId, string $rule): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return 'Only the head of the household changes how it decides.';
        }
        if (! in_array($rule, self::RULES, true)) {
            return 'Choose one of the listed rules.';
        }
        DB::table('households')->where('id', $householdId)->update(['decision_rule' => $rule, 'updated_at' => now()]);

        return null;
    }

    /** The head names the adult who becomes head when the head leaves or closes their account. Null clears the name. */
    public function setSuccessor(string $byId, string $householdId, ?string $userId): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return 'Only the head of the household names who takes over.';
        }
        if ($userId !== null && $this->membership($userId, $householdId)?->role !== 'adult') {
            return 'Choose an adult who has joined the household.';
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
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return 'Only the head of the household registers it.';
        }
        if ($this->registeredOrg($householdId) !== null) {
            return 'This household is already registered.';
        }
        $registrar = app(HouseholdRegistrar::class);
        if (! in_array($jurisdictionId, array_column($registrar->places($byId), 'id'), true)) {
            return 'Choose a community you belong to.';
        }
        try {
            return DB::transaction(function () use ($registrar, $byId, $householdId, $jurisdictionId) {
                // The row is held for the length of the transaction, so two requests cannot both register it.
                $household = DB::table('households')->where('id', $householdId)->whereNull('deleted_at')->lockForUpdate()->first();
                if (! $household) {
                    throw new RegistrationUndone;
                }
                if ($this->registeredOrg($householdId) !== null) {
                    return 'This household is already registered.';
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
            return 'The household could not be registered. Nothing was changed. Try again.';
        }
    }

    /** The head withdraws the registration. The household is private again. */
    public function withdraw(string $byId, string $householdId): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return 'Only the head of the household withdraws the registration.';
        }
        $organizationId = DB::table('households')->where('id', $householdId)->value('organization_id');
        if ($organizationId === null) {
            return 'This household is not registered.';
        }
        if ($this->registeredOrg($householdId) === null) {
            // The organization was dissolved from its own page. Only the link is left to clear.
            DB::table('households')->where('id', $householdId)->update(['organization_id' => null, 'updated_at' => now()]);

            return null;
        }
        $registrar = app(HouseholdRegistrar::class);
        // The withdrawal is a filing in the agent's own name. Another head cannot file it.
        if (($registrar->describe([(string) $organizationId])[(string) $organizationId]['agent_user_id'] ?? null) !== $byId) {
            return 'The household is registered in the name of another head. That person withdraws the registration.';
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
                    DB::table('household_members')->where('household_id', $householdId)->where('user_id', $heir)->update(['role' => 'head', 'updated_at' => now()]);
                    $entry['outcome'] = $other !== null ? 'left' : 'passed_on';
                    $entry['head_user_id'] = (string) $heir;
                } elseif (! $others) {
                    if ($row->organization_id !== null) {
                        $entry['registration_problem'] = $this->withdraw($userId, $householdId);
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
            return 'This person is the registered agent of the household. They pass the head role on themselves.';
        }
        try {
            $registrar->handOver($fromUserId, $toUserId, $organizationId);
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }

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
            return 'Guests read what is shared. They do not add to it.';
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
        $out = ['home_id' => $home->id, 'households' => [], 'invitations' => [], 'rules' => self::RULES];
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
            $out['households'][] = [
                'id' => $h->id, 'name' => $h->name, 'my_role' => $h->role, 'registered' => $stands($h->organization_id),
                'registration' => $stands($h->organization_id) ? ['organization_id' => (string) $h->organization_id, 'community' => $registrations[(string) $h->organization_id]['community'] ?? ''] : null,
                'decision_rule' => $rows[$h->id]->decision_rule ?? self::RULES[0],
                'successor_user_id' => $rows[$h->id]->successor_user_id ?? null,
                'members' => $members->map(fn ($m) => ['user_id' => $m->user_id, 'name' => ($people[$m->user_id]->display_name ?? null) ?: ($people[$m->user_id]->name ?? ''),
                    'email' => $h->role === 'head' ? ($people[$m->user_id]->email ?? null) : null, 'role' => $m->role, 'relationship' => $m->relationship, 'status' => $m->status, 'me' => (string) $m->user_id === $userId])->values(),
                'calendars' => DB::table('personal_calendars')->where('household_id', $h->id)->orderBy('name')->get(['id', 'name']),
                'task_lists' => DB::table('task_projects')->where('household_id', $h->id)->orderBy('name')->get(['id', 'name']),
                'notes' => DB::table('personal_notes')->where('household_id', $h->id)->whereNull('deleted_at')->where('status', 'active')->count(),
            ];
        }

        return $out;
    }
}
