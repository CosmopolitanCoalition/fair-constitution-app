<?php

namespace App\Services\Household;

use App\Domain\Organizations\StaffTask;
use App\Models\Organization;
use App\Models\User;
use App\Services\Node\NodeKits;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The household kit (W-0493): the delegation preset, acts that wait for every adult, and the
 * organization toolkit switch.
 *
 * The preset is the household's decision rule (households.decision_rule). It is one of three:
 *
 *   head_decides     Only a head does a household act.
 *   any_adult        Any adult does a household act alone. Changing the preset stays with a head.
 *   adults_together  An adult proposes the act. It runs when every adult has agreed.
 *
 * The household acts are: invite (by email or by link), cancel a link, rename, remove a member who
 * is not a head, change the role of a member who is not a head, switch the organization toolkit,
 * and change the preset. Making a head, changing a head, registration, and naming who takes over
 * stay with a head under every preset.
 *
 * gate() is the one check. Households calls it before each household act. When the household is
 * registered as an organization, gate() also asks the organizations rail (OrgDelegationService) and
 * the preset is written onto that rail as staff grants. There is no second permission table.
 */
class HouseholdKit
{
    public const ACTS = ['invite', 'link', 'cancel_link', 'rename', 'remove_member', 'set_role', 'toolkit', 'set_preset'];

    /** Acts a head keeps when any adult may act alone. */
    private const KEEPER_UNDER_ANY = ['set_preset'];

    /** The rail buckets a household preset grants. The toolkit adds the business buckets. */
    private const BASE_BUCKETS = [StaffTask::MEMBERSHIP, StaffTask::PROFILE, StaffTask::DOCUMENTS];

    private const BUSINESS_BUCKETS = [StaffTask::CONTRACTS, StaffTask::HIRING];

    /** Acts every adult agreed to, while they run. Keyed "household id|act". */
    private static array $approved = [];

    /** The preset of the household. A household before the decision rule existed uses the first one. */
    public function preset(string $householdId): string
    {
        // household-rules lane (W-0719): with per-setting rules the membership rule stands for the preset.
        if (($fromRules = app(HouseholdRules::class)->presetFor($householdId)) !== null) {
            return $fromRules;
        }
        if (! Schema::hasColumn('households', 'decision_rule')) {
            return Households::RULES[0];
        }
        $rule = DB::table('households')->where('id', $householdId)->value('decision_rule');

        return in_array($rule, Households::RULES, true) ? (string) $rule : Households::RULES[0];
    }

    /** @return list<string> the active heads and adults of the household who are not minors, first joined first */
    public function adults(string $householdId): array
    {
        $minor = Schema::hasColumn('household_members', 'is_minor');
        $rows = DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')
            ->whereIn('role', ['head', 'adult'])->orderBy('joined_at')->get($minor ? ['user_id', 'is_minor'] : ['user_id']);

        return $rows->filter(fn ($m) => empty($m->is_minor))->map(fn ($m) => (string) $m->user_id)->values()->all();
    }

    /** relationship-roles lane (W-0492): true while an act that every adult agreed to runs for this household. */
    public function running(string $householdId, string $act): bool
    {
        return isset(self::$approved[$householdId.'|'.$act]);
    }

    /**
     * May this person start this household act now? Returns null when yes. Returns the sentence
     * $refusal when the person is not a member, or when only a head may do it. Pure: no write.
     */
    public function refusal(string $byId, string $householdId, string $act, string $refusal): ?string
    {
        if (isset(self::$approved[$householdId.'|'.$act])) {
            return null;
        }
        $member = app(Households::class)->membership($byId, $householdId);
        if (! $member) {
            return $refusal;
        }
        // relationship-roles lane (W-0492): a household rule can refuse an act to members named with a word. A head is never refused by it.
        if ($member->role !== 'head' && ($why = app(\App\Services\Relationships\Ties::class)->refuses($householdId, $byId, $act)) !== null) {
            return $why;
        }
        // household-rules lane (W-0719): with per-setting rules the household's rule for the act's setting decides (HouseholdRules::decide).
        $rules = app(HouseholdRules::class);
        if ($rules->on()) {
            $d = $rules->decide($byId, $householdId, $act);
            if ($d['outcome'] === 'no') {
                return $d['message'] ?? $refusal;
            }
        } else {
            $preset = $this->preset($householdId);
            if ($preset === 'head_decides' || ($preset === 'any_adult' && in_array($act, self::KEEPER_UNDER_ANY, true))) {
                if ($member->role !== 'head') {
                    return $refusal;
                }
            } elseif (! in_array($byId, $this->adults($householdId), true)) {
                return __('Only an adult of the household does this.');
            }
        }
        // household-rules lane (W-0719): the organizations rail covers the acts of this kit. The acts added with the per-setting rules keep their own rule.
        if (in_array($act, self::ACTS, true) && ! $this->railAllows($byId, $householdId)) {
            return __('Your permission to act for this household was taken back on its organization page.');
        }

        return null;
    }

    /**
     * The one check before a household act. Returns null when the act runs now. When every adult
     * must agree and other adults exist, the act is saved as a proposal and a sentence says so.
     */
    public function gate(string $byId, string $householdId, string $act, array $payload, string $refusal): ?string
    {
        if (isset(self::$approved[$householdId.'|'.$act])) {
            return null;
        }
        if ($problem = $this->refusal($byId, $householdId, $act, $refusal)) {
            return $problem;
        }
        // household-rules lane (W-0719): per-setting rules run now, wait for a second adult, ask the household to choose, or wait for every adult.
        $rules = app(HouseholdRules::class);
        $together = ! $rules->on() && $this->preset($householdId) === 'adults_together';
        if ($rules->on() && ($problem = $rules->gate($byId, $householdId, $act, $payload, $refusal, $together)) !== null) {
            return $problem;
        }
        // household-two-box lane (W-0618): an adult on another node also counts, so a lone local adult still makes a proposal.
        $across = app(HouseholdAcross::class);
        if (! $together
            || (array_values(array_diff($this->adults($householdId), [$byId])) === [] && ! $across->hasRemoteAdults($householdId))) {
            return null;
        }
        if (! Schema::hasTable('household_proposals')) {
            return __('Every adult must agree to this, and this box cannot save proposals yet.');
        }
        $proposalId = (string) Str::uuid();
        DB::table('household_proposals')->insert(['id' => $proposalId, 'household_id' => $householdId, 'act' => $act,
            'payload' => json_encode($payload), 'proposed_by' => $byId, 'agreed' => json_encode([$byId]), 'status' => 'open',
            'created_at' => now(), 'updated_at' => now()]);
        // household-two-box lane (W-0618): the proposal goes to the node of each adult who lives on another node.
        $across->announce($proposalId);

        return __('Every adult must agree to this. It is saved as a proposal. The other adults agree to it on the household page.');
    }

    /** An adult agrees to a proposal. When the last adult agrees, the act runs. Returns a sentence when it cannot be done. */
    public function agree(string $byId, string $householdId, string $proposalId): ?string
    {
        $p = $this->openProposal($householdId, $proposalId);
        if (! $p) {
            return __('That proposal is not open.');
        }
        $adults = $this->adults($householdId);
        if (! in_array($byId, $adults, true)) {
            return __('Only an adult of the household agrees to a proposal.');
        }
        // household-rules lane (W-0719): a request for two people is confirmed by a second adult, never by the person who asked.
        if ((string) ($p->needs ?? '') === 'two' && (string) $p->proposed_by === $byId) {
            return __('You asked for this. A second adult confirms it.');
        }
        $agreed = array_values(array_unique(array_merge((array) json_decode((string) $p->agreed, true), [$byId])));
        DB::table('household_proposals')->where('id', $p->id)->update(['agreed' => json_encode($agreed), 'updated_at' => now()]);

        return $this->complete($householdId, (string) $p->id, $byId);
    }

    /**
     * household-two-box lane (W-0618): runs the act when every adult agreed: every local adult in
     * the agreed list and every adult on another node in its signed answers. Returns null while it
     * still waits or when the act ran. $lastId is the local adult who agreed last, or null when the
     * last yes came from another node.
     */
    public function complete(string $householdId, string $proposalId, ?string $lastId): ?string
    {
        $p = $this->openProposal($householdId, $proposalId);
        if (! $p) {
            return __('That proposal is not open.');
        }
        $adults = $this->adults($householdId);
        $agreed = array_map('strval', (array) json_decode((string) $p->agreed, true));
        $across = app(HouseholdAcross::class);
        // household-rules lane (W-0719): a request for two people runs when two different adults agreed: the one who asked and a second one.
        if ((string) ($p->needs ?? '') === 'two') {
            if (count(array_intersect($agreed, $adults)) < 2) {
                return null;
            }
        } else {
            if (array_diff($adults, $agreed) !== []) {
                return null;
            }
            if (! $across->everyRemoteAdultAgreed($householdId, (string) $p->id)) {
                return null;
            }
        }
        // When the last yes came from another node, the act runs in the name of the local adult who agreed last.
        $local = array_values(array_intersect($agreed, $adults));
        $lastId ??= $local !== [] ? $local[count($local) - 1] : (string) $p->proposed_by;
        // Only one request closes the proposal. A second request that arrives at the same time finds it closed, so the act runs once.
        if (DB::table('household_proposals')->where('id', $p->id)->where('status', 'open')->update(['status' => 'done', 'decided_by' => $lastId, 'decided_at' => now(), 'updated_at' => now()]) !== 1) {
            return __('That proposal is not open.');
        }
        $problem = $this->execute($p, $lastId);
        if ($problem !== null) {
            DB::table('household_proposals')->where('id', $p->id)->update(['status' => 'failed', 'note' => mb_substr($problem, 0, 255), 'updated_at' => now()]);
        }
        // Both boxes hold the same result: every member on another node who was told of the proposal is told how it ended.
        $across->closed((string) $p->id);

        return $problem;
    }

    /** An adult says no to a proposal. The act does not run. The proposer withdraws it the same way. */
    public function refuse(string $byId, string $householdId, string $proposalId): ?string
    {
        $p = $this->openProposal($householdId, $proposalId);
        if (! $p) {
            return __('That proposal is not open.');
        }
        if (! in_array($byId, $this->adults($householdId), true)) {
            return __('Only an adult of the household says no to a proposal.');
        }
        DB::table('household_proposals')->where('id', $p->id)->update(['status' => 'refused', 'decided_by' => $byId, 'decided_at' => now(), 'updated_at' => now()]);
        // household-two-box lane (W-0618): members on other nodes are told that the proposal closed.
        app(HouseholdAcross::class)->closed((string) $p->id);

        return null;
    }

    /** Renames the household. A household act under the preset. */
    public function rename(string $byId, string $householdId, string $name): ?string
    {
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            return __('Enter a name.');
        }
        if ($problem = $this->gate($byId, $householdId, 'rename', ['name' => $name], __('Only the head of the household renames it.'))) {
            return $problem;
        }
        DB::table('households')->where('id', $householdId)->update(['name' => $name, 'updated_at' => now()]);

        return null;
    }

    /** Switches the organization toolkit on or off for the household. A household act under the preset. */
    public function setToolkit(string $byId, string $householdId, bool $on): ?string
    {
        if (! Schema::hasColumn('households', 'org_toolkit')) {
            return __('This box is not set up for the organization toolkit yet.');
        }
        if ($problem = $this->gate($byId, $householdId, 'toolkit', ['on' => $on], __('Only the head of the household switches the organization toolkit.'))) {
            return $problem;
        }
        DB::table('households')->where('id', $householdId)->update(['org_toolkit' => $on, 'updated_at' => now()]);
        $this->syncGrants($householdId, true);

        return null;
    }

    /**
     * Writes the preset onto the organizations rail when the household is registered. Under
     * head_decides every head who is not the agent holds the household buckets. Under any_adult
     * and adults_together every adult holds them. With the toolkit on, the business buckets join.
     *
     * $full false only adds the grants a member never had, so a grant the agent took back on the
     * organization page stays taken back. $full true (after the preset, the toolkit or the head
     * changes) makes the grants match the preset again.
     */
    public function syncGrants(string $householdId, bool $full): void
    {
        $org = $this->organization($householdId);
        if ($org === null || $org->agent_user_id === null || ! Schema::hasTable('org_staff_grants') || ! Schema::hasTable('household_preset_grants')) {
            return;
        }
        $agent = User::query()->find((string) $org->agent_user_id);
        if (! $agent) {
            return;
        }
        $preset = $this->preset($householdId);
        $toolkit = Schema::hasColumn('households', 'org_toolkit') && (bool) DB::table('households')->where('id', $householdId)->value('org_toolkit');
        $buckets = array_merge(self::BASE_BUCKETS, $toolkit ? self::BUSINESS_BUCKETS : []);
        $heads = DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->where('role', 'head')
            ->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        $want = [];
        foreach ($this->adults($householdId) as $userId) {
            if ($userId !== (string) $org->agent_user_id && ($preset !== 'head_decides' || in_array($userId, $heads, true))) {
                foreach ($buckets as $bucket) {
                    $want[$userId.'|'.$bucket] = [$userId, $bucket];
                }
            }
        }
        $rail = app(OrgDelegationService::class);
        $tracked = DB::table('household_preset_grants')->where('household_id', $householdId)->get();
        foreach ($tracked as $row) {
            $key = $row->user_id.'|'.$row->task;
            if (! isset($want[$key])) {
                $rail->revoke($org, (string) $row->user_id, (string) $row->task, null, __('The household changed who may act for it.'));
                DB::table('household_preset_grants')->where('id', $row->id)->delete();

                continue;
            }
            $active = DB::table('org_staff_grants')->where('id', $row->grant_id)->where('status', 'active')->whereNull('deleted_at')->exists();
            if ($full && ! $active) {
                $grant = $rail->grant($org, $agent, (string) $row->user_id, (string) $row->task);
                DB::table('household_preset_grants')->where('id', $row->id)->update(['grant_id' => (string) $grant->getKey(), 'updated_at' => now()]);
            }
            unset($want[$key]);
        }
        foreach ($want as [$userId, $bucket]) {
            // A grant the agent made by hand is left to the agent. The preset does not take it over.
            $own = DB::table('org_staff_grants')->where('organization_id', (string) $org->id)->where('grantee_user_id', $userId)
                ->where('task', $bucket)->where('status', 'active')->whereNull('deleted_at')->exists();
            if ($own) {
                continue;
            }
            $grant = $rail->grant($org, $agent, $userId, $bucket);
            DB::table('household_preset_grants')->insert(['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $userId,
                'task' => $bucket, 'grant_id' => (string) $grant->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** What the household page shows of the kit, for one household and one person. */
    public function view(string $householdId, string $userId): array
    {
        $org = $this->organization($householdId);
        $toolkit = Schema::hasColumn('households', 'org_toolkit') && (bool) DB::table('households')->where('id', $householdId)->value('org_toolkit');
        $proposals = [];
        if (Schema::hasTable('household_proposals')) {
            $rows = DB::table('household_proposals')->where('household_id', $householdId)->where('status', 'open')
                // household-rules lane (W-0719): requests for two people and the acts of the rules show in the rules part of the page.
                ->when(Schema::hasColumn('household_proposals', 'needs'), fn ($q) => $q->whereNull('needs')->whereIn('act', self::ACTS))
                ->orderBy('created_at')->limit(50)->get();
            $adults = $this->adults($householdId);
            $ids = $rows->pluck('proposed_by')->all();
            foreach ($rows as $row) {
                $ids = array_merge($ids, (array) json_decode((string) $row->agreed, true));
            }
            $names = $this->names(array_merge($ids, $adults));
            foreach ($rows as $row) {
                $agreed = (array) json_decode((string) $row->agreed, true);
                $proposals[] = ['id' => (string) $row->id, 'act' => (string) $row->act, 'details' => $this->details((string) $row->act, (array) json_decode((string) $row->payload, true)),
                    'by' => $names[(string) $row->proposed_by] ?? '', 'agreed' => array_values(array_map(fn ($id) => $names[(string) $id] ?? '', array_intersect($agreed, $adults))),
                    'waiting' => array_values(array_map(fn ($id) => $names[$id] ?? '', array_diff($adults, $agreed))),
                    'i_agreed' => in_array($userId, $agreed, true), 'may_answer' => in_array($userId, $adults, true)];
            }
        }

        return [
            'preset' => $this->preset($householdId),
            'may_act' => $this->refusal($userId, $householdId, 'invite', 'no') === null,
            'proposals' => $proposals,
            'toolkit' => $toolkit,
            'may_switch_toolkit' => $this->refusal($userId, $householdId, 'toolkit', 'no') === null,
            'organization_id' => $org !== null ? (string) $org->id : null,
            'organization_kit_on' => app(NodeKits::class)->on('organization'),
            'succession' => app(HouseholdSuccession::class)->view($householdId, $userId),
        ];
    }

    /** The household's organization while it stands, read without a query over the whole table. */
    public function organization(string $householdId): ?Organization
    {
        $orgId = Schema::hasColumn('households', 'organization_id') ? DB::table('households')->where('id', $householdId)->value('organization_id') : null;
        if ($orgId === null || ! Schema::hasTable('organizations')) {
            return null;
        }
        $row = DB::table('organizations')->where('id', $orgId)->first(['id', 'agent_user_id', 'status']);
        if (! $row || (string) $row->status === Organization::STATUS_DISSOLVED) {
            return null;
        }

        return (new Organization)->newFromBuilder($row);
    }

    /**
     * True when the organizations rail lets this person act for the registered household. A
     * private household has no organization, so its membership roles are the whole rule.
     */
    private function railAllows(string $byId, string $householdId): bool
    {
        $org = $this->organization($householdId);
        // A node that cannot write the preset onto the rail yet keeps the membership roles as the whole rule.
        if ($org === null || ! Schema::hasTable('org_staff_grants') || ! Schema::hasTable('household_preset_grants')) {
            return true;
        }
        $this->syncGrants($householdId, false);
        $actor = User::query()->find($byId);

        return $actor !== null && app(OrgDelegationService::class)->mayPerform($org, $actor, StaffTask::MEMBERSHIP);
    }

    /** Runs an act that every adult agreed to, in the name of the person who proposed it. */
    private function execute(object $p, string $lastId): ?string
    {
        $householdId = (string) $p->household_id;
        $act = (string) $p->act;
        $d = (array) json_decode((string) $p->payload, true);
        $households = app(Households::class);
        // A proposer who has since left is replaced by the adult who agreed last.
        $by = $households->membership((string) $p->proposed_by, $householdId) ? (string) $p->proposed_by : $lastId;
        $key = $householdId.'|'.$act;
        self::$approved[$key] = true;
        try {
            return match ($act) {
                'invite' => $households->invite($by, $householdId, (string) ($d['email'] ?? ''), (string) ($d['role'] ?? 'adult'), $d['relationship'] ?? null, (bool) ($d['minor'] ?? false)),
                'link' => $households->linkInvite($by, $householdId, (string) ($d['name'] ?? ''), (string) ($d['email'] ?? ''), (string) ($d['role'] ?? 'adult'), $d['relationship'] ?? null, (bool) ($d['minor'] ?? false), (int) ($d['days'] ?? Households::LINK_DAYS)),
                'cancel_link' => $households->cancelLink($by, $householdId, (string) ($d['link_id'] ?? '')),
                'rename' => $this->rename($by, $householdId, (string) ($d['name'] ?? '')),
                'remove_member' => $households->remove($by, $householdId, (string) ($d['user_id'] ?? '')),
                'set_role' => $households->setRole($by, $householdId, (string) ($d['user_id'] ?? ''), (string) ($d['role'] ?? ''), $d['relationship'] ?? null, isset($d['minor']) ? (bool) $d['minor'] : null),
                'toolkit' => $this->setToolkit($by, $householdId, (bool) ($d['on'] ?? false)),
                'set_preset' => $households->setRule($by, $householdId, (string) ($d['preset'] ?? '')),
                // household-rules lane (W-0719): the acts of the per-setting rules run in HouseholdRules.
                default => app(HouseholdRules::class)->run($act, $by, $householdId, $d, (string) $p->id),
            };
        } finally {
            unset(self::$approved[$key]);
        }
    }

    private function openProposal(string $householdId, string $proposalId): ?object
    {
        if (! Schema::hasTable('household_proposals')) {
            return null;
        }

        return DB::table('household_proposals')->where('id', $proposalId)->where('household_id', $householdId)->where('status', 'open')
            // household-rules lane (W-0719): a request whose time ran out is no longer open.
            ->when(Schema::hasColumn('household_proposals', 'expires_at'), fn ($q) => $q->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->first();
    }

    /** The words the page shows for a proposal. Only fields a member already sees are shown. */
    private function details(string $act, array $d): array
    {
        $out = [];
        foreach (['name', 'email', 'role', 'preset', 'on'] as $field) {
            if (array_key_exists($field, $d)) {
                $out[$field] = is_bool($d[$field]) ? $d[$field] : (string) $d[$field];
            }
        }
        if (isset($d['user_id'])) {
            $out['person'] = $this->names([(string) $d['user_id']])[(string) $d['user_id']] ?? '';
        }

        return $out;
    }

    /** @return array<string, string> display names by user id, for a short list of ids */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) ($u->display_name ?: $u->name)])->all();
    }
}
