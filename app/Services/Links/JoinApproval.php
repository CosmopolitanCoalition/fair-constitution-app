<?php

namespace App\Services\Links;

use App\Domain\Organizations\StaffTask;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\PeerService;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Approval of a new node by the body it joins (W-0615, operator rulings 2026-12-12 and 2026-12-13).
 *
 * A node that reaches this one for the first time is not a known node. Its handshake carries a
 * join request that names one body: the community of this node, a household, an organization or
 * one person. The request waits in join_requests (node_join set) with the key the node presented.
 * The body decides by its own rule:
 *
 *   community     a node operator
 *   household     the household's decision rule: a head ("head_decides"), any adult
 *                 ("any_adult"), or every head and adult together ("adults_together")
 *   organization  the agent, or a delegate who holds the membership task
 *   person        that person
 *
 * An approval pins the key and makes the node a known node. A refusal leaves it unknown.
 *
 * The owners of a body can set it to accept with no approval. The setting is a recorded row
 * (who and when). The next request to that body is then accepted at once, and the owner who
 * chose the setting is recorded as its decider. The setting covers every join request to the
 * body, from a node or from a person.
 *
 * A node that is already known stays known. When a known node shows a different key, the old key
 * stays pinned and the new key waits for approval like a new node.
 */
class JoinApproval
{
    public const MODES = ['approve', 'open'];

    /** The household rules under which an adult also decides. */
    private const ADULT_RULES = ['any_adult', 'adults_together'];

    /** The scope a node join asks for when it names none. */
    private const NODE_SCOPES = ['members'];

    /** How many setting changes the page shows for each body. */
    private const HISTORY_LIMIT = 10;

    public function __construct(private readonly JoinLinks $links) {}

    /** True when this node holds the settings table. */
    public function ready(): bool
    {
        return Schema::hasTable('join_approval_settings');
    }

    /** True when a node that reaches this one must be approved first. */
    public function nodeGateOn(): bool
    {
        return $this->ready() && $this->links->ready() && Schema::hasColumn('join_requests', 'node_join') && Schema::hasColumn('join_requests', 'node_public_key');
    }

    // ── The setting of each body ─────────────────────────────────────────────────────────────

    /** The newest setting row of a body, or null when the body has never changed it. */
    public function settingRow(string $kind, ?string $targetId): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('join_approval_settings')->where('kind', $kind)
            ->when($targetId === null, fn ($q) => $q->whereNull('target_id'), fn ($q) => $q->where('target_id', $targetId))
            ->orderByDesc('seq')->first();
    }

    /** "approve" (the default) or "open". */
    public function mode(string $kind, ?string $targetId): string
    {
        $row = $this->settingRow($kind, $targetId);

        return $row !== null && in_array($row->mode, self::MODES, true) ? (string) $row->mode : 'approve';
    }

    /**
     * True when this person is an owner of the body and may change its setting. Community: a node
     * operator. Household: an active head. Organization: the agent, or a delegate with the
     * membership task. Person: that person.
     */
    public function mayOwn(User $by, string $kind, ?string $targetId): bool
    {
        $me = (string) $by->id;

        return match ($kind) {
            'community' => $targetId === null && (bool) ($by->is_operator ?? false),
            'person' => $targetId === $me,
            'household' => $targetId !== null && $this->roleIn($me, $targetId) === 'head',
            'organization' => $targetId !== null && Schema::hasTable('organizations')
                && app(OrgDelegationService::class)->mayPerform($targetId, $by, StaffTask::MEMBERSHIP),
            default => false,
        };
    }

    /** An owner changes how the body takes new requests. Returns null, or why nothing changed. */
    public function setMode(User $by, string $kind, ?string $targetId, string $mode): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for this setting yet.');
        }
        if (! in_array($mode, self::MODES, true)) {
            return __('Choose one of the listed settings.');
        }
        $targetId = $kind === 'community' ? null : $targetId;
        if (! in_array($kind, JoinLinks::KINDS, true) || ($targetId !== null && ! Str::isUuid($targetId)) || ! $this->mayOwn($by, $kind, $targetId)) {
            return __('Only the owners of this place change how it takes new members.');
        }
        if ($this->mode($kind, $targetId) === $mode) {
            return __('This is already the setting.');
        }
        $row = $this->settingRow($kind, $targetId);
        DB::table('join_approval_settings')->insert([
            'id' => (string) Str::uuid(), 'kind' => $kind, 'target_id' => $targetId, 'mode' => $mode, 'seq' => (int) ($row->seq ?? 0) + 1,
            'changed_by_user_id' => (string) $by->id, 'changed_by_name' => $this->nameOf($by), 'created_at' => now(),
        ]);

        return null;
    }

    /** The bodies this person owns, each with its setting and the record of its changes. */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'bodies' => []];
        if (! $out['ready']) {
            return $out;
        }
        $me = (string) $by->id;
        $bodies = [['kind' => 'person', 'id' => $me, 'label' => $this->nameOf($by)]];
        if ((bool) ($by->is_operator ?? false)) {
            $bodies[] = ['kind' => 'community', 'id' => null, 'label' => $this->links->thisNodeName()];
        }
        if (Schema::hasTable('household_members') && Schema::hasTable('households')) {
            $rule = Schema::hasColumn('households', 'decision_rule');
            $rows = DB::table('households as h')->join('household_members as m', 'm.household_id', '=', 'h.id')
                ->where('m.user_id', $me)->where('m.role', 'head')->where('m.status', 'active')->whereNull('h.deleted_at')
                ->orderBy('h.created_at')->limit(50)->get($rule ? ['h.id', 'h.name', 'h.decision_rule'] : ['h.id', 'h.name']);
            foreach ($rows as $h) {
                $bodies[] = ['kind' => 'household', 'id' => (string) $h->id, 'label' => (string) $h->name, 'rule' => (string) ($h->decision_rule ?? 'head_decides')];
            }
        }
        $orgs = array_slice($this->links->standingOf($by)['orgs'], 0, 50);
        if ($orgs !== [] && Schema::hasTable('organizations')) {
            foreach (DB::table('organizations')->whereIn('id', $orgs)->orderBy('name')->get(['id', 'name']) as $o) {
                $bodies[] = ['kind' => 'organization', 'id' => (string) $o->id, 'label' => (string) $o->name];
            }
        }
        foreach ($bodies as $b) {
            $out['bodies'][] = $b + [
                'mode' => $this->mode($b['kind'], $b['id']),
                'history' => DB::table('join_approval_settings')->where('kind', $b['kind'])
                    ->when($b['id'] === null, fn ($q) => $q->whereNull('target_id'), fn ($q) => $q->where('target_id', $b['id']))
                    ->orderByDesc('seq')->limit(self::HISTORY_LIMIT)->get(['mode', 'changed_by_name', 'created_at'])
                    ->map(fn ($r) => ['mode' => $r->mode, 'by' => $r->changed_by_name, 'at' => $r->created_at])->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * Accepts a waiting request at once when its body is set to "open". With $tell true another
     * node is told at once. True when the request was accepted.
     */
    public function acceptIfOpen(string $requestId, bool $tell): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $row = DB::table('join_requests')->where('id', $requestId)->first();
        if ($row === null || $row->status !== 'pending') {
            return false;
        }
        $setting = $this->settingRow((string) $row->kind, $row->target_id !== null ? (string) $row->target_id : null);
        if ($setting === null || $setting->mode !== 'open') {
            return false;
        }
        if ($this->refusesApproval($row) !== null) {
            return false;
        }
        $owner = $setting->changed_by_user_id !== null ? User::query()->find($setting->changed_by_user_id) : null;

        return $this->links->acceptBySetting($requestId, $owner, __('Accepted at once. The owners set this place to accept new members with no approval.'), $tell);
    }

    // ── The household rule ───────────────────────────────────────────────────────────────────

    /** The household's decision rule. A household with no recorded rule is "head_decides". */
    public function householdRule(string $householdId): string
    {
        if (! Schema::hasTable('households') || ! Schema::hasColumn('households', 'decision_rule')) {
            return 'head_decides';
        }
        $rule = (string) DB::table('households')->where('id', $householdId)->value('decision_rule');

        return $rule !== '' ? $rule : 'head_decides';
    }

    /** True when this person decides join requests for the household under its rule. */
    public function householdMayDecide(string $userId, string $householdId): bool
    {
        // household-rules lane (W-0719): with per-setting rules the household's joining rule says who decides.
        $rules = app(\App\Services\Household\HouseholdRules::class);
        if ($rules->on()) {
            return $rules->decidesJoins($userId, $householdId);
        }
        $role = $this->roleIn($userId, $householdId);

        return $role === 'head' || ($role === 'adult' && in_array($this->householdRule($householdId), self::ADULT_RULES, true));
    }

    /** The households where this person decides join requests. */
    public function householdsIDecide(string $userId): array
    {
        if (! Schema::hasTable('household_members')) {
            return [];
        }
        $heads = DB::table('household_members')->where('user_id', $userId)->where('role', 'head')->where('status', 'active')
            ->limit(200)->pluck('household_id')->map(fn ($v) => (string) $v)->all();
        if (! Schema::hasTable('households') || ! Schema::hasColumn('households', 'decision_rule')) {
            return $heads;
        }
        // household-rules lane (W-0719): with per-setting rules each household's joining rule says who decides.
        $rules = app(\App\Services\Household\HouseholdRules::class);
        if ($rules->on()) {
            $mine = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
                ->where('m.user_id', $userId)->where('m.status', 'active')->whereIn('m.role', ['head', 'adult'])
                ->limit(200)->pluck('m.household_id')->map(fn ($v) => (string) $v)->unique()->values()->all();

            return array_values(array_filter($mine, fn ($id) => $rules->decidesJoins($userId, $id)));
        }
        $adults = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->where('m.user_id', $userId)->where('m.role', 'adult')->where('m.status', 'active')->whereNull('h.deleted_at')
            ->whereIn('h.decision_rule', self::ADULT_RULES)
            ->when(Schema::hasColumn('household_members', 'is_minor'), fn ($q) => $q->where(fn ($w) => $w->where('m.is_minor', false)->orWhereNull('m.is_minor')))
            ->limit(200)->pluck('m.household_id')->map(fn ($v) => (string) $v)->all();

        return array_values(array_unique(array_merge($heads, $adults)));
    }

    /**
     * Under "adults_together" one yes does not decide. The yes is recorded, and the request waits
     * until every active head and adult has said yes. True while it still waits. The last yes is
     * the decision, so this returns false for it and the caller approves.
     */
    public function holdForOthers(User $by, object $request): bool
    {
        if ((string) $request->kind !== 'household' || $request->target_id === null) {
            return false;
        }
        $household = (string) $request->target_id;
        // household-rules lane (W-0719): with per-setting rules "two people" waits for two different yeses and "all" for every adult.
        $rules = app(\App\Services\Household\HouseholdRules::class);
        $needed = $rules->on() ? $rules->joinYesNeeded($household) : ($this->householdRule($household) === 'adults_together' ? 0 : 1);
        if ($needed === 1) {
            return false;
        }
        $me = (string) $by->id;
        $wire = (string) $request->wire_id;
        $said = fn () => DB::table('join_link_events')->where('wire_id', $wire)->where('event', 'assented')->whereNotNull('actor_user_id')
            ->limit(200)->pluck('actor_user_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        $deciders = $this->decidersOf($household);
        if (! in_array($me, $said(), true)) {
            $this->links->writeEvent($wire, 'assented', $by, null, ['rule' => $needed === 2 ? 'two_people' : 'adults_together']);
        }
        // household-rules lane (W-0719): two people means two different adults of the household said yes.
        if ($needed === 2) {
            return count(array_intersect($deciders, $said())) < 2;
        }
        $missing = array_diff($deciders, $said());

        return $missing !== [];
    }

    /**
     * household-rules lane (W-0719): null, or the sentence that stops a yes to a request to join a
     * household right now. The household has not chosen who decides joins, or it needs two people
     * and has one adult.
     */
    public function householdAsk(object $request): ?string
    {
        $rules = app(\App\Services\Household\HouseholdRules::class);
        if ((string) $request->kind !== 'household' || $request->target_id === null || ! $rules->on()) {
            return null;
        }

        return $rules->joinBlocker((string) $request->target_id);
    }

    // ── Node join ────────────────────────────────────────────────────────────────────────────

    /**
     * Opens the join request a node sends in its handshake. The node is not known yet, or it is
     * known and shows a new key. Nothing is written when the named body is not on this node.
     *
     * @param  array<string, mixed>  $join  kind, target_ref, scopes, message and wire_id, as sent
     * @return array{state: string, wire_id?: string, scopes?: list<string>, decided_by_name?: string}
     */
    public function openNodeJoin(string $serverId, string $publicKey, string $nodeName, bool $keyChange, array $join): array
    {
        $kind = in_array($join['kind'] ?? null, JoinLinks::KINDS, true) ? (string) $join['kind'] : 'community';
        $ref = mb_substr(trim((string) ($join['target_ref'] ?? '')), 0, 190);
        if ($keyChange) {
            // A new key for a known node replaces a key that this node pinned. The operators of
            // this node decide that, whatever body the handshake names.
            $kind = 'community';
            $ref = '';
        }
        $target = $this->links->targetFor($kind, $ref);
        if ($target === null) {
            return ['state' => 'not_found'];
        }
        $scopes = $this->links->scopesFrom(is_array($join['scopes'] ?? null) ? $join['scopes'] : []);
        $scopes = $scopes !== [] ? $scopes : self::NODE_SCOPES;
        $name = mb_substr(trim($nodeName) !== '' ? trim($nodeName) : __('A new box'), 0, 160);
        $message = mb_substr(trim((string) ($join['message'] ?? '')), 0, 500);

        // One waiting request per node. The same key again answers with the same request.
        $open = DB::table('join_requests')->where('direction', 'incoming')->where('node_join', true)
            ->where('peer_server_id', $serverId)->where('status', 'pending')->first();
        if ($open !== null) {
            if ((string) $open->node_public_key === $publicKey) {
                return ['state' => 'pending', 'wire_id' => (string) $open->wire_id];
            }
            // A different key under the same name. The old request ends, so an approval always binds the key it shows.
            DB::table('join_requests')->where('id', $open->id)->where('status', 'pending')
                ->update(['status' => 'withdrawn', 'decided_at' => now(), 'decision_note' => __('The box showed a different key.'), 'updated_at' => now()]);
            $this->links->writeEvent((string) $open->wire_id, 'withdrawn', null, $serverId, ['reason' => 'key_changed']);
        }

        $wire = (string) ($join['wire_id'] ?? '');
        if (! Str::isUuid($wire) || DB::table('join_requests')->where('wire_id', $wire)->exists()) {
            $wire = (string) Str::uuid();
        }
        $id = (string) Str::uuid();
        DB::table('join_requests')->insert([
            'id' => $id, 'wire_id' => $wire, 'direction' => 'incoming', 'kind' => $kind,
            'target_id' => $target['id'], 'target_ref' => $ref !== '' ? $ref : null, 'target_label' => $target['label'],
            'requester_user_id' => null, 'requester_name' => $name, 'peer_server_id' => $serverId, 'peer_name' => $name,
            'scopes' => json_encode($scopes), 'message' => $message !== '' ? $message : null, 'status' => 'pending',
            'node_join' => true, 'node_public_key' => $publicKey, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->links->writeEvent($wire, 'received', null, $serverId, ['kind' => $kind, 'scopes' => $scopes, 'node_join' => true, 'key_change' => $keyChange]);

        // The answer rides the handshake response, so nothing is sent on its own here.
        // Lane sec-hostile-node (W-0658): a new key for a known node is never accepted by the
        // "accept at once" setting. Otherwise any node could take the name of a linked node.
        if (! $keyChange && $this->acceptIfOpen($id, false)) {
            $row = DB::table('join_requests')->where('id', $id)->first();

            return ['state' => 'approved', 'wire_id' => $wire, 'scopes' => $scopes, 'decided_by_name' => (string) ($row->decided_by_name ?? '')];
        }
        JoinAlerts::request($id);

        return ['state' => 'pending', 'wire_id' => $wire];
    }

    /**
     * Runs after a request is decided on this node. An approved node join pins the key the node
     * presented and makes it a known node. A refused node join owes the node no message, because
     * this node does not know it.
     */
    public function afterDecision(object $request, bool $approve): void
    {
        if (empty($request->node_join) || $request->direction !== 'incoming' || $request->peer_server_id === null) {
            return;
        }
        if (! $approve) {
            DB::table('join_requests')->where('id', $request->id)->update(['owed' => null]);

            return;
        }
        $this->trustNode((string) $request->peer_server_id, (string) ($request->node_public_key ?? ''));
    }

    /**
     * Null, or why this request cannot be approved. A node join that would replace the key this
     * node has pinned for a known node is approved only as a community request, by an operator.
     * A request to a household, an organization or a person never replaces a pinned key.
     */
    public function refusesApproval(object $request): ?string
    {
        if (empty($request->node_join) || $request->direction !== 'incoming' || $request->peer_server_id === null || (string) $request->kind === 'community') {
            return null;
        }
        $peer = FederationPeer::query()->where('server_id', (string) $request->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || (string) $peer->public_key === (string) ($request->node_public_key ?? '')) {
            return null;
        }

        return __('This box is already known with another key. Only the operators of this box can accept a new key for it.');
    }

    /** Makes the node a known node with the key it presented. The peer row keeps what it learned. */
    public function trustNode(string $serverId, string $publicKey): void
    {
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();
        $key = $publicKey !== '' ? $publicKey : (string) ($peer?->public_key ?? '');
        if ($key === '') {
            return;
        }
        $meta = (array) ($peer?->metadata ?? []);
        app(PeerService::class)->upsertTrustedPeer($serverId, $key, [
            'name' => $peer?->name, 'url' => $peer?->url,
            'schema_version' => $meta['schema_version'] ?? null,
            'instance_class' => $meta['instance_class'] ?? null,
            'game_mode' => $meta['game_mode'] ?? null,
            'matrix_server_name' => $meta['matrix_server_name'] ?? null,
        ], (string) ($peer?->relation ?: FederationPeer::RELATION_SOVEREIGN), 'approved');
    }

    /**
     * The join block this node sends in its own handshake. With no body named it asks to join
     * the community of the other node.
     *
     * @param  array<string, mixed>|null  $join
     * @return array{wire_id: string, kind: string, target_ref: string, scopes: list<string>, message: string}
     */
    public function joinBlock(?array $join): array
    {
        $join ??= [];
        $kind = in_array($join['kind'] ?? null, JoinLinks::KINDS, true) ? (string) $join['kind'] : 'community';
        $scopes = $this->links->scopesFrom(is_array($join['scopes'] ?? null) ? $join['scopes'] : []);

        return [
            'wire_id' => (string) Str::uuid(), 'kind' => $kind,
            'target_ref' => mb_substr(trim((string) ($join['target_ref'] ?? '')), 0, 190),
            'scopes' => $scopes !== [] ? $scopes : self::NODE_SCOPES,
            'message' => mb_substr(trim((string) ($join['message'] ?? '')), 0, 500),
        ];
    }

    /**
     * Keeps the answer of the other node to this node's join request. A waiting answer makes an
     * outgoing request, so the later decision has a row to land on. An answer that accepted at
     * once is applied here at once.
     *
     * @param  array<string, mixed>  $sent  the join block this node sent
     * @param  array<string, mixed>  $answer  the "join" part of the other node's answer
     */
    public function recordAnswer(FederationPeer $peer, array $sent, array $answer, ?string $requesterUserId = null): void
    {
        $state = (string) ($answer['state'] ?? '');
        if (! in_array($state, ['pending', 'approved'], true) || ! $this->links->ready() || ! Schema::hasColumn('join_requests', 'node_join')) {
            return;
        }
        $wire = Str::isUuid((string) ($answer['wire_id'] ?? '')) ? (string) $answer['wire_id'] : (string) $sent['wire_id'];
        $server = (string) $peer->server_id;
        $existing = DB::table('join_requests')->where('wire_id', $wire)->first();
        if ($existing !== null && ($existing->direction !== 'outgoing' || (string) $existing->peer_server_id !== $server)) {
            return;
        }
        if ($existing === null) {
            $peerName = mb_substr((string) ($peer->name ?: $peer->url ?: $server), 0, 160);
            $ref = (string) ($sent['target_ref'] ?? '');
            DB::table('join_requests')->insert([
                'id' => (string) Str::uuid(), 'wire_id' => $wire, 'direction' => 'outgoing', 'kind' => (string) $sent['kind'],
                'target_id' => null, 'target_ref' => $ref !== '' ? $ref : null, 'target_label' => mb_substr($ref !== '' ? $ref : $peerName, 0, 160),
                'requester_user_id' => $requesterUserId, 'requester_name' => $this->links->thisNodeName(),
                'peer_server_id' => $server, 'peer_name' => $peerName,
                'scopes' => json_encode(array_values((array) $sent['scopes'])), 'message' => ($sent['message'] ?? '') !== '' ? $sent['message'] : null,
                'status' => 'pending', 'owed' => null, 'node_join' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->links->writeEvent($wire, 'sent', null, $server, ['kind' => $sent['kind'], 'scopes' => $sent['scopes'], 'node_join' => true]);
        }
        if ($state === 'approved') {
            $this->links->receive($peer, [
                'type' => 'decision', 'wire_id' => $wire, 'decision' => 'approved',
                'scopes' => is_array($answer['scopes'] ?? null) ? $answer['scopes'] : $sent['scopes'],
                'decided_by_name' => (string) ($answer['decided_by_name'] ?? ''),
            ]);
        }
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The active role of this person in the household, or null. A minor never counts as an adult here. */
    private function roleIn(string $userId, string $householdId): ?string
    {
        if (! Schema::hasTable('household_members') || ! Str::isUuid($householdId)) {
            return null;
        }
        $minor = Schema::hasColumn('household_members', 'is_minor');
        $q = DB::table('household_members as m')->where('m.household_id', $householdId)->where('m.user_id', $userId)->where('m.status', 'active');
        if (Schema::hasTable('households')) {
            $q->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at');
        }
        $row = $q->first($minor ? ['m.role', 'm.is_minor'] : ['m.role']);
        if ($row === null) {
            return null;
        }
        if ($row->role === 'adult' && $minor && ! empty($row->is_minor)) {
            return 'child';
        }

        return (string) $row->role;
    }

    /** Every active head and adult (not a minor) of the household. */
    private function decidersOf(string $householdId): array
    {
        $minor = Schema::hasColumn('household_members', 'is_minor');

        return DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->whereIn('role', ['head', 'adult'])
            ->when($minor, fn ($q) => $q->where(fn ($w) => $w->where('role', 'head')->orWhere('is_minor', false)->orWhereNull('is_minor')))
            ->limit(200)->pluck('user_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
    }

    private function nameOf(User $by): string
    {
        return mb_substr((string) (($by->display_name ?? null) ?: $by->name), 0, 160);
    }
}
