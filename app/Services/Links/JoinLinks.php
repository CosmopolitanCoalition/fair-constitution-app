<?php

namespace App\Services\Links;

use App\Domain\Organizations\StaffTask;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Organizations\OrgDelegationService;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Join requests and peer links (W-0528, operator ruling 2026-12-12).
 *
 * A node or a person REQUESTS a link. The side that is asked approves it. There is one model for
 * four kinds of target:
 *
 *   community     the operators of the community node approve
 *   household     a head of the household approves
 *   organization  the agent approves, or a delegate who holds the membership task
 *   person        the person approves
 *
 * The target is on this node, or on another node that this node already trusts. A request to
 * another node travels over the signed peer channel (FederationClient). Both nodes then hold a
 * row with the same wire_id. A message that arrives twice never makes a second row and never
 * changes a request that is already decided.
 *
 * An approved request makes a peer link. The link is the permission. It moves no data. Either
 * side ends it at any time, and it stops on this node in the same step. The other node is told
 * right away, and again by `links:resend` if it could not be reached.
 *
 * THE TRANSITION (operator ruling 2026-12-19, rubric end-box-link): a community link with another
 * node can carry write authority for a place (AuthorityHandovers). When the owner of this box
 * ends such a link, the box first hands back each place it holds through the link, by the
 * handover path. It takes no changes for those places from that moment. The link ends when the
 * other node has confirmed (endWithTransition, linkEndsAfterReturn). The box keeps its own data.
 * Both nodes record the return and the end.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class JoinLinks
{
    public const KINDS = ['community', 'household', 'organization', 'person'];

    /** What a link can allow. The request names some of these. The approver may allow fewer. */
    // Lane shared-economy (W-0704): 'economy' lets payments and ledger reads cross the link.
    public const SCOPES = ['members', 'calendar', 'datastore', 'messages', 'storage', 'compute', 'economy'];

    /** Kinds that a node asks for when the target is on another node. Only the node operator sends these. */
    private const NODE_KINDS = ['community', 'organization'];

    /** The path on the other node that takes every join-link message. */
    public const WIRE_PATH = '/api/federation/join-link';

    private const TRUSTED = [
        FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
        FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED,
    ];

    /** How many rows each list on the page holds. */
    private const LIST_LIMIT = 100;

    /** Nodes that did not answer during the current resend() run. They are not tried again in that run. */
    private array $unreachable = [];

    public function __construct(private readonly FederationClient $client) {}

    /** True when this node holds the tables. A box before its database update has none. */
    public function ready(): bool
    {
        return Schema::hasTable('join_requests') && Schema::hasTable('peer_links') && Schema::hasTable('join_link_events');
    }

    // ── Sending a request ────────────────────────────────────────────────────────────────────

    /**
     * Sends a join request. With no peer the target is on this node. With a peer the request
     * goes to that node.
     *
     * @param  list<string>  $scopes
     * @param  bool  $ownBox  lane satellite-node: the request asks the person's main node to take this box as the person's own box
     */
    public function send(User $by, string $kind, ?string $peerId, string $targetRef, array $scopes, ?string $message, bool $ownBox = false): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for join requests yet.');
        }
        if (! in_array($kind, self::KINDS, true)) {
            return __('Choose what you want to join.');
        }
        // relationship-roles lane (W-0492): a household rule can refuse person ties to members named with a word. Ties is the one reader.
        if ($kind === 'person' && ($why = app(\App\Services\Relationships\Ties::class)->refusesAnywhere((string) $by->id, \App\Services\Relationships\Ties::PERSON_INVITE)) !== null) {
            return $why;
        }
        $scopes = $this->cleanScopes($scopes);
        if ($scopes === []) {
            return __('Choose at least one thing to ask for.');
        }
        $message = $message !== null && trim($message) !== '' ? mb_substr(trim($message), 0, 500) : null;
        $targetRef = mb_substr(trim($targetRef), 0, 190);

        return $peerId === null || $peerId === ''
            ? $this->sendLocal($by, $kind, $targetRef, $scopes, $message)
            : $this->sendRemote($by, $kind, $peerId, $targetRef, $scopes, $message, $ownBox);
    }

    private function sendLocal(User $by, string $kind, string $targetRef, array $scopes, ?string $message): ?string
    {
        $me = (string) $by->id;
        $target = $this->resolve($kind, $targetRef);
        if ($target === null) {
            return match ($kind) {
                'household' => __('No household was found. Enter the email address of a head of the household.'),
                'organization' => __('No organization was found. Enter the code of the organization.'),
                default => __('No person with that email address was found on this box.'),
            };
        }
        if ($kind === 'person' && $target['id'] === $me) {
            return __('You cannot send a request to yourself.');
        }
        if ($kind === 'household' && DB::table('household_members')->where('household_id', $target['id'])->where('user_id', $me)->where('status', 'active')->exists()) {
            return __('You are already a member of this household.');
        }

        $same = fn (string $table) => DB::table($table)->where('direction', 'local')->where('kind', $kind)->where('requester_user_id', $me)
            ->when($target['id'] === null, fn ($q) => $q->whereNull('target_id'), fn ($q) => $q->where('target_id', $target['id']));
        if ($same('join_requests')->where('status', 'pending')->exists()) {
            return __('You already have a request waiting there.');
        }
        if ($same('peer_links')->where('status', 'active')->exists()) {
            return __('You already have a link there.');
        }

        $id = (string) Str::uuid();
        DB::table('join_requests')->insert([
            'id' => $id, 'wire_id' => $id, 'direction' => 'local', 'kind' => $kind,
            'target_id' => $target['id'], 'target_ref' => $targetRef !== '' ? $targetRef : null, 'target_label' => $target['label'],
            'requester_user_id' => $me, 'requester_name' => $this->nameOf($by),
            'scopes' => json_encode($scopes), 'message' => $message, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->record($id, 'sent', $by, null, ['kind' => $kind, 'scopes' => $scopes]);
        // join-approval lane (W-0615): a body set to accept with no approval accepts the request at once.
        if (! app(JoinApproval::class)->acceptIfOpen($id, false)) {
            JoinAlerts::request($id);
        }

        return null;
    }

    private function sendRemote(User $by, string $kind, string $peerId, string $targetRef, array $scopes, ?string $message, bool $ownBox = false): ?string
    {
        if (! $this->federationOn()) {
            return __('Links to other boxes are switched off on this box.');
        }
        if (in_array($kind, self::NODE_KINDS, true) && ! $this->isOperator($by)) {
            return __('Only the operator of this box can ask another box for this.');
        }
        $peer = Str::isUuid($peerId) ? FederationPeer::query()->find($peerId) : null;
        if ($peer === null || ! $peer->isTrusted()) {
            return __('This box does not know that box yet.');
        }
        if ($kind !== 'community' && $targetRef === '') {
            return __('Say who or what you want to join on the other box.');
        }

        $me = (string) $by->id;
        $server = (string) $peer->server_id;
        $same = fn (string $table) => DB::table($table)->where('direction', 'outgoing')->where('kind', $kind)->where('peer_server_id', $server)
            ->when(! in_array($kind, self::NODE_KINDS, true), fn ($q) => $q->where('requester_user_id', $me));
        if ($same('join_requests')->where('status', 'pending')->when($targetRef !== '', fn ($q) => $q->where('target_ref', $targetRef))->exists()) {
            return __('A request is already waiting there.');
        }

        $id = (string) Str::uuid();
        $peerName = $this->peerName($peer);
        DB::table('join_requests')->insert([
            'id' => $id, 'wire_id' => $id, 'direction' => 'outgoing', 'kind' => $kind,
            'target_id' => null, 'target_ref' => $targetRef !== '' ? $targetRef : null,
            'target_label' => mb_substr($targetRef !== '' ? $targetRef : $peerName, 0, 160),
            'requester_user_id' => $me, 'requester_name' => $this->nameOf($by),
            'peer_server_id' => $server, 'peer_name' => $peerName,
            'scopes' => json_encode($scopes), 'message' => $message, 'status' => 'pending', 'owed' => 'request',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->record($id, 'sent', $by, null, ['kind' => $kind, 'scopes' => $scopes, 'to_server_id' => $server]);
        // Lane satellite-node (W-0723): a request for the person's own box carries that mark before it is sent.
        if ($ownBox && $kind === 'person') {
            app(\App\Services\Satellite\OwnBox::class)->stampRequest($id);
        }
        $this->deliverRequestRow($id);

        // The other node may have answered that it holds no such target.
        $row = DB::table('join_requests')->where('id', $id)->first();
        if ($row !== null && $row->status === 'refused') {
            return __('The other box did not find that. Check the address and send the request again.');
        }

        return null;
    }

    // ── Deciding, withdrawing, ending ────────────────────────────────────────────────────────

    /** True when this person is an approver of the request's target on this node. */
    public function mayDecide(User $by, object $request): bool
    {
        return in_array($request->direction, ['local', 'incoming'], true)
            && $this->approves($by, (string) $request->kind, $request->target_id !== null ? (string) $request->target_id : null);
    }

    /**
     * The approver decides a waiting request. With $approve true and a shorter $scopes list the
     * link allows only those. A request is decided once.
     *
     * @param  list<string>|null  $scopes
     */
    public function decide(User $by, string $requestId, bool $approve, ?array $scopes, ?string $note): ?string
    {
        $row = $this->ready() ? DB::table('join_requests')->where('id', $requestId)->first() : null;
        if ($row === null || ! $this->mayDecide($by, $row)) {
            return __('This request is not yours to decide.');
        }
        if ($row->status !== 'pending') {
            return __('This request is already decided.');
        }
        // join-approval lane (W-0615): only a community request, decided by an operator, replaces the pinned key of a known node.
        if ($approve && ($why = app(JoinApproval::class)->refusesApproval($row)) !== null) {
            return $why;
        }
        $asked = $this->listOf($row->scopes);
        $granted = $approve ? ($scopes === null ? $asked : array_values(array_intersect($asked, $this->cleanScopes($scopes)))) : [];
        if ($approve && $granted === []) {
            return __('Choose at least one thing to allow, or refuse the request.');
        }
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 300) : null;
        $remote = $row->direction === 'incoming';
        // household-rules lane (W-0719): a household that has not chosen who decides joins is asked to choose first.
        if ($approve && ($why = app(JoinApproval::class)->householdAsk($row)) !== null) {
            return $why;
        }
        // join-approval lane (W-0615): under the household rule "adults together" a yes is recorded and the request waits for the other adults.
        if ($approve && app(JoinApproval::class)->holdForOthers($by, $row)) {
            return null;
        }

        $done = DB::transaction(function () use ($row, $by, $approve, $granted, $note, $remote) {
            // The status check is part of the update, so two answers at the same moment make one decision.
            $changed = DB::table('join_requests')->where('id', $row->id)->where('status', 'pending')->update([
                'status' => $approve ? 'approved' : 'refused',
                'granted_scopes' => $approve ? json_encode($granted) : null,
                'decided_by_user_id' => (string) $by->id, 'decided_by_name' => $this->nameOf($by),
                'decision_note' => $note, 'decided_at' => now(), 'owed' => $remote ? 'decision' : null, 'updated_at' => now(),
            ]);
            if ($changed !== 1) {
                return false;
            }
            if ($approve) {
                $this->makeLink($row, $granted);
            }

            return true;
        });
        if (! $done) {
            return __('This request is already decided.');
        }
        // join-approval lane (W-0615): an approved node join makes the node a known node before it is told.
        app(JoinApproval::class)->afterDecision($row, $approve);

        if ($approve && $asked !== $granted) {
            $this->record((string) $row->wire_id, 'approved_narrower', $by, null, ['asked' => $asked, 'scopes' => $granted, 'note' => $note]);
        } else {
            $this->record((string) $row->wire_id, $approve ? 'approved' : 'refused', $by, null, ['scopes' => $granted, 'note' => $note]);
        }
        if ($remote) {
            $this->deliverRequestRow((string) $row->id);
        }
        // Lane satellite-node (W-0723): one approval of an own box sets own-sync, media streaming and the voice relay.
        if ($approve) {
            app(\App\Services\Satellite\OwnBox::class)->afterApproval($by, $row);
        }

        return null;
    }

    /** The person who asked takes a waiting request back. */
    public function withdraw(User $by, string $requestId): ?string
    {
        $row = $this->ready() ? DB::table('join_requests')->where('id', $requestId)->first() : null;
        if ($row === null || ! $this->onRequesterSide($row, $this->standing($by))) {
            return __('This request is not yours.');
        }
        $remote = $row->direction === 'outgoing';
        $changed = DB::table('join_requests')->where('id', $row->id)->where('status', 'pending')
            ->update(['status' => 'withdrawn', 'decided_at' => now(), 'owed' => $remote ? 'withdraw' : null, 'updated_at' => now()]);
        if ($changed !== 1) {
            return __('This request is already decided.');
        }
        $this->record((string) $row->wire_id, 'withdrawn', $by, null, []);
        if ($remote) {
            $this->deliverRequestRow((string) $row->id);
        }

        return null;
    }

    /** Either side ends a link. Null when it ended, or one plain sentence that says why it has not ended yet. */
    public function end(User $by, string $linkId): ?string
    {
        [$error, $waiting] = $this->endWithTransition($by, $linkId);

        return $error ?? $waiting;
    }

    /**
     * Either side ends a link, with the transition for authority the box holds through it.
     *
     * @return array{0: ?string, 1: ?string} why nothing changed; or why the link ends later (the return runs)
     */
    public function endWithTransition(User $by, string $linkId): array
    {
        $row = $this->ready() ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($row === null) {
            return [__('This link is not yours.'), null];
        }
        $standing = $this->standing($by);
        // The binding check for an organization asks the organizations module, as decide() does.
        $target = $this->onTargetSide($row, $standing) && $this->approves($by, (string) $row->kind, $row->target_id !== null ? (string) $row->target_id : null);
        $requester = $this->onRequesterSide($row, $standing);
        if (! $target && ! $requester) {
            return [__('This link is not yours.'), null];
        }
        if ($row->status !== 'active') {
            return [__('This link has already ended.'), null];
        }
        // The places this box holds through the link go back first. The link ends when the other node confirms.
        if ($row->direction !== 'local' && $row->kind === 'community') {
            $waiting = app(\App\Services\Federation\Handover\AuthorityHandovers::class)->leave($row, $by);
            if ($waiting !== null) {
                $this->record((string) $row->wire_id, 'leaving', $by, null, ['side' => $requester ? 'requester' : 'target']);

                return [null, $waiting];
            }
            // The other node confirmed in this step, so the link has ended already (linkEndsAfterReturn).
            if (DB::table('peer_links')->where('id', $row->id)->value('status') !== 'active') {
                return [null, null];
            }
        }

        return [$this->finishEnd($row, $requester ? 'requester' : 'target', (string) $by->id, $this->nameOf($by), $by), null];
    }

    /** The other node confirmed every return of a link the owner of this box ended. The link ends now. */
    public function linkEndsAfterReturn(string $linkId, ?string $userId): void
    {
        $row = $this->ready() ? DB::table('peer_links')->where('id', $linkId)->where('status', 'active')->first() : null;
        if ($row === null) {
            return;
        }
        $by = $userId !== null ? User::query()->find($userId) : null;
        $this->finishEnd($row, $row->direction === 'incoming' ? 'target' : 'requester', $userId, $by !== null ? $this->nameOf($by) : null, $by);
    }

    /** Marks an active link ended on this node, records it, and tells the other node. */
    private function finishEnd(object $row, string $side, ?string $userId, ?string $name, ?User $by): ?string
    {
        $remote = $row->direction !== 'local';
        $changed = DB::table('peer_links')->where('id', $row->id)->where('status', 'active')->update([
            'status' => 'ended', 'ended_side' => $side, 'ended_by_user_id' => $userId, 'ended_by_name' => $name,
            'ended_at' => now(), 'owed' => $remote ? 'end' : null, 'updated_at' => now(),
        ]);
        if ($changed !== 1) {
            return __('This link has already ended.');
        }
        $this->record((string) $row->wire_id, 'ended', $by, null, ['side' => $side]);
        $this->leaveHouseholdHere($row);
        if ($remote) {
            $this->deliverLinkRow((string) $row->id);
        }

        return null;
    }

    /** Does this link allow this thing right now? Later features that move data ask here. */
    public function allows(string $linkId, string $scope): bool
    {
        if (! Str::isUuid($linkId) || ! $this->ready()) {
            return false;
        }
        $row = DB::table('peer_links')->where('id', $linkId)->where('status', 'active')->first();

        return $row !== null && in_array($scope, $this->listOf($row->scopes), true);
    }

    /**
     * The links this person stands on, each with the sides they stand on: 'requester', 'target'
     * or both. With a link id it answers for that one link and uses the binding approver check.
     * The consent ledger asks here who may give or take back a grant under a link.
     *
     * @return list<array{link: object, sides: list<string>}>
     */
    public function linksOf(User $by, ?string $linkId = null): array
    {
        if (! $this->ready() || ($linkId !== null && ! Str::isUuid($linkId))) {
            return [];
        }
        $s = $this->standing($by);
        $rows = $linkId !== null
            ? DB::table('peer_links')->where('id', $linkId)->limit(1)->get()
            : DB::table('peer_links')->where(fn ($q) => $q->where(fn ($w) => $this->whereRequesterSide($w, $s))->orWhere(fn ($w) => $this->whereTargetSide($w, $s)))
                ->orderBy('status')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $out = [];
        foreach ($rows as $row) {
            $sides = [];
            if ($this->onRequesterSide($row, $s)) {
                $sides[] = 'requester';
            }
            if ($this->onTargetSide($row, $s) && ($linkId === null || $this->approves($by, (string) $row->kind, $row->target_id !== null ? (string) $row->target_id : null))) {
                $sides[] = 'target';
            }
            if ($sides !== []) {
                $out[] = ['link' => $row, 'sides' => $sides];
            }
        }

        return $out;
    }

    /**
     * The active links of this person that reach another node, oldest first. The capability map
     * (NodeCapability) reads the linked nodes from here. A link on this node only is left out.
     *
     * @return list<array{link_id: string, kind: string, direction: string, server_id: string, node: string, target: string, scopes: list<string>}>
     */
    public function nodeLinks(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $s = $this->standing($by);

        return DB::table('peer_links')->where('status', 'active')->whereNotNull('peer_server_id')
            ->where(fn ($q) => $q->where(fn ($w) => $this->whereRequesterSide($w, $s))->orWhere(fn ($w) => $this->whereTargetSide($w, $s)))
            ->orderBy('created_at')->limit(self::LIST_LIMIT)->get()
            ->map(fn ($l) => [
                'link_id' => (string) $l->id, 'kind' => (string) $l->kind, 'direction' => (string) $l->direction,
                'server_id' => strtolower((string) $l->peer_server_id), 'node' => (string) ($l->peer_name ?? ''),
                'target' => (string) $l->target_label, 'scopes' => $this->listOf($l->scopes),
            ])->values()->all();
    }

    // ── What the Sharing page shows ──────────────────────────────────────────────────────────

    /** My links, my requests, and the requests that wait for me. */
    public function view(User $by): array
    {
        $out = [
            'ready' => $this->ready(), 'kinds' => self::KINDS, 'scopes' => self::SCOPES,
            'operator' => $this->isOperator($by), 'peers' => [], 'links' => [], 'requests' => [], 'waiting' => [],
        ];
        if (! $out['ready']) {
            return $out;
        }
        $s = $this->standing($by);
        $out['peers'] = $this->peers();

        $waiting = DB::table('join_requests')->where('status', 'pending')->where(fn ($q) => $this->whereTargetSide($q, $s))
            ->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $mine = DB::table('join_requests')->where(fn ($q) => $this->whereRequesterSide($q, $s))
            ->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $links = DB::table('peer_links')->where(fn ($q) => $q->where(fn ($w) => $this->whereRequesterSide($w, $s))->orWhere(fn ($w) => $this->whereTargetSide($w, $s)))
            ->orderBy('status')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();

        $out['waiting'] = $waiting->map(fn ($r) => $this->shapeRequest($r, $s))->values()->all();
        $out['requests'] = $mine->map(fn ($r) => $this->shapeRequest($r, $s))->values()->all();
        $handovers = app(\App\Services\Federation\Handover\AuthorityHandovers::class);
        $paths = $this->pathFacts($links);
        // Work row W-1093: the choices about copies show on the link between the two boxes.
        $terms = app(\App\Services\Replication\CopyTerms::class)->forLinks($links->where('status', 'active')->all());
        $out['links'] = $links->map(fn ($l) => $this->transitionOf($l, $handovers) + $this->pathOf($l, $paths) + [
            'copy_terms' => $terms[(string) $l->id] ?? null,
            'id' => $l->id, 'kind' => $l->kind, 'direction' => $l->direction,
            'who' => $l->requester_name, 'target' => $l->target_label, 'node' => $l->peer_name,
            'scopes' => $this->listOf($l->scopes), 'status' => $l->status,
            'my_side' => $this->onRequesterSide($l, $s) ? 'requester' : 'target',
            'ended_side' => $l->ended_side, 'ended_by' => $l->ended_by_name, 'ended_at' => $l->ended_at,
            'since' => $l->created_at, 'not_told' => $l->owed !== null,
            'can_end' => $l->status === 'active',
        ])->values()->all();

        return $out;
    }

    /**
     * W-0528: what the path of each link reads from, read once for the whole list: the live
     * relays of this box and the known nodes.
     *
     * @return array{uplink: ?object, relayed: array<string, true>, peers: array<string, object>}
     */
    private function pathFacts(\Illuminate\Support\Collection $links): array
    {
        $out = ['uplink' => null, 'relayed' => [], 'peers' => []];
        $servers = $links->pluck('peer_server_id')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all();
        if ($servers !== [] && Schema::hasTable('federation_peers')) {
            foreach (DB::table('federation_peers')->whereIn('server_id', $servers)->whereNull('deleted_at')->get(['server_id', 'url', 'status']) as $p) {
                $out['peers'][(string) $p->server_id] = $p;
            }
        }
        if (Schema::hasTable('node_relays')) {
            $out['uplink'] = DB::table('node_relays')->where('role', 'client')->where('status', 'active')->first(['peer_name', 'peer_server_id']);
            foreach (DB::table('node_relays')->where('role', 'relay')->where('status', 'active')->limit(2000)->pluck('peer_server_id') as $server) {
                $out['relayed'][(string) $server] = true;
            }
        }

        return $out;
    }

    /**
     * W-0528: the path a link uses now, and the state of the other node, for the list.
     *   same_box  both sides are on this box
     *   relay     the traffic passes a community relay; `via` names the relaying box
     *   lan       the other box is on the same network
     *   direct    the boxes reach each other over the internet
     *   none      the other box has no address this box can use
     *
     * @param  array{uplink: ?object, relayed: array<string, true>, peers: array<string, object>}  $facts
     * @return array{path: ?string, via: ?string, peer_state: ?string}
     */
    private function pathOf(object $l, array $facts): array
    {
        if ($l->status !== 'active') {
            return ['path' => null, 'via' => null, 'peer_state' => null];
        }
        if ($l->direction === 'local' || $l->peer_server_id === null) {
            return ['path' => 'same_box', 'via' => null, 'peer_state' => null];
        }
        $server = (string) $l->peer_server_id;
        $peer = $facts['peers'][$server] ?? null;
        $state = $peer !== null ? (string) $peer->status : 'unknown';
        if (isset($facts['relayed'][$server])) {
            return ['path' => 'relay', 'via' => $this->nodeName(), 'peer_state' => $state];
        }
        if ($facts['uplink'] !== null) {
            return ['path' => 'relay', 'via' => (string) ($facts['uplink']->peer_name ?: $facts['uplink']->peer_server_id), 'peer_state' => $state];
        }
        $host = $peer !== null ? parse_url((string) $peer->url, PHP_URL_HOST) : null;
        $host = is_string($host) ? strtolower(trim($host, '[]')) : '';
        if ($host === '') {
            return ['path' => 'none', 'via' => null, 'peer_state' => $state];
        }
        $private = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            : (! str_contains($host, '.') || preg_match('/\.(local|lan|home|internal|home\.arpa)$/', $host) === 1);

        return ['path' => $private ? 'lan' : 'direct', 'via' => null, 'peer_state' => $state];
    }

    /**
     * What ending this link changes for write authority, for the page: the places this box hands
     * back (`loses`), the places it gave that stay with the other node (`stays`), and whether a
     * return already runs (`returning`). Read only for an active community link with another node.
     *
     * @return array{loses: list<string>, stays: list<string>, returning: bool}
     */
    private function transitionOf(object $l, \App\Services\Federation\Handover\AuthorityHandovers $handovers): array
    {
        if ($l->status !== 'active' || $l->kind !== 'community' || $l->direction === 'local') {
            return ['loses' => [], 'stays' => [], 'returning' => false];
        }
        try {
            return [
                'loses' => array_map(fn ($r) => (string) $r->place_name, $handovers->heldThrough($l)),
                'stays' => $handovers->gaveThrough($l),
                'returning' => $handovers->returnsWaiting((string) $l->id) > 0,
            ];
        } catch (\Throwable) {
            return ['loses' => [], 'stays' => [], 'returning' => false];
        }
    }

    private function shapeRequest(object $r, array $s): array
    {
        $pending = $r->status === 'pending';

        return [
            'id' => $r->id, 'kind' => $r->kind, 'direction' => $r->direction,
            'who' => $r->requester_name, 'target' => $r->target_label, 'node' => $r->peer_name,
            'scopes' => $this->listOf($r->scopes), 'granted' => $r->granted_scopes !== null ? $this->listOf($r->granted_scopes) : null,
            'message' => $r->message, 'status' => $r->status,
            'decided_by' => $r->decided_by_name, 'note' => $r->decision_note, 'decided_at' => $r->decided_at,
            'at' => $r->created_at, 'not_told' => $r->owed !== null,
            'can_decide' => $pending && $this->onTargetSide($r, $s),
            'can_withdraw' => $pending && $this->onRequesterSide($r, $s),
            // join-approval lane (W-0615): true when a whole node asks to join.
            'node_join' => ! empty($r->node_join),
        ];
    }

    // ── Messages from another node ───────────────────────────────────────────────────────────

    /**
     * Takes one join-link message from a trusted node. The signature is already checked. The
     * sender is the node the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $wire = (string) ($body['wire_id'] ?? '');
        if (! Str::isUuid($wire)) {
            return [422, ['state' => 'invalid']];
        }
        $server = (string) $peer->server_id;

        return match ((string) ($body['type'] ?? '')) {
            'request' => $this->receiveRequest($peer, $server, $wire, $body),
            'decision' => $this->receiveDecision($server, $wire, $body),
            'withdraw' => $this->receiveWithdraw($server, $wire),
            'end' => $this->receiveEnd($server, $wire),
            default => [422, ['state' => 'invalid']],
        };
    }

    private function receiveRequest(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $existing = DB::table('join_requests')->where('wire_id', $wire)->first();
        if ($existing !== null) {
            // The same request again. It makes no second row and it never reopens a decided request.
            return (string) $existing->peer_server_id === $server && $existing->direction === 'incoming'
                ? [200, ['state' => $existing->status]]
                : [409, ['state' => 'conflict']];
        }
        $kind = (string) ($body['kind'] ?? '');
        $scopes = $this->cleanScopes(is_array($body['scopes'] ?? null) ? $body['scopes'] : []);
        $who = mb_substr(trim((string) ($body['requester_name'] ?? '')), 0, 160);
        if (! in_array($kind, self::KINDS, true) || $scopes === [] || $who === '') {
            return [422, ['state' => 'invalid']];
        }
        $ref = mb_substr(trim((string) ($body['target_ref'] ?? '')), 0, 190);
        $target = $this->resolve($kind, $ref);
        if ($target === null) {
            return [404, ['state' => 'not_found']];
        }
        $message = trim((string) ($body['message'] ?? ''));
        $newId = (string) Str::uuid();

        try {
            DB::table('join_requests')->insert([
                'id' => $newId, 'wire_id' => $wire, 'direction' => 'incoming', 'kind' => $kind,
                'target_id' => $target['id'], 'target_ref' => $ref !== '' ? $ref : null, 'target_label' => $target['label'],
                'requester_user_id' => null, 'requester_name' => $who,
                'peer_server_id' => $server, 'peer_name' => $this->peerName($peer),
                'scopes' => json_encode($scopes), 'message' => $message !== '' ? mb_substr($message, 0, 500) : null, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // The same message arrived twice at the same moment. The first one made the row.
            if (! DB::table('join_requests')->where('wire_id', $wire)->where('peer_server_id', $server)->exists()) {
                throw $e;
            }

            return [200, ['state' => 'pending']];
        }
        $this->record($wire, 'received', null, $server, ['kind' => $kind, 'scopes' => $scopes, 'requester_name' => $who]);
        // Lane satellite-node (W-0723): a request from a box of the same person keeps its own-box mark.
        app(\App\Services\Satellite\OwnBox::class)->markIncoming($newId, $body);
        // The owner said "This is my own box" when they approved the link of that box (OwnPerson).
        if (app(\App\Services\Satellite\OwnPerson::class)->accept($newId)) {
            return [200, ['state' => 'approved']];
        }
        // join-approval lane (W-0615): a body set to accept with no approval accepts the request at once and tells the other node.
        if (app(JoinApproval::class)->acceptIfOpen($newId, true)) {
            return [200, ['state' => 'approved']];
        }
        JoinAlerts::request($newId);

        return [200, ['state' => 'pending']];
    }

    private function receiveDecision(string $server, string $wire, array $body): array
    {
        // Only the node this request was sent to can decide it.
        $row = DB::table('join_requests')->where('wire_id', $wire)->where('direction', 'outgoing')->where('peer_server_id', $server)->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        if ($row->status !== 'pending') {
            return [200, ['state' => $row->status]];
        }
        $decision = (string) ($body['decision'] ?? '');
        if (! in_array($decision, ['approved', 'refused'], true)) {
            return [422, ['state' => 'invalid']];
        }
        $approve = $decision === 'approved';
        // The link never allows more than was asked for.
        $granted = $approve ? array_values(array_intersect($this->listOf($row->scopes), $this->cleanScopes(is_array($body['scopes'] ?? null) ? $body['scopes'] : []))) : [];
        if ($approve && $granted === []) {
            return [422, ['state' => 'invalid']];
        }
        $by = mb_substr(trim((string) ($body['decided_by_name'] ?? '')), 0, 160);
        $note = mb_substr(trim((string) ($body['note'] ?? '')), 0, 300);

        $done = DB::transaction(function () use ($row, $approve, $granted, $by, $note) {
            $changed = DB::table('join_requests')->where('id', $row->id)->where('status', 'pending')->update([
                'status' => $approve ? 'approved' : 'refused', 'granted_scopes' => $approve ? json_encode($granted) : null,
                'decided_by_name' => $by !== '' ? $by : null, 'decision_note' => $note !== '' ? $note : null,
                'decided_at' => now(), 'owed' => null, 'updated_at' => now(),
            ]);
            if ($changed === 1 && $approve) {
                $this->makeLink($row, $granted);
            }

            return $changed === 1;
        });
        if ($done) {
            $this->record($wire, $approve ? 'approved' : 'refused', null, $server, ['scopes' => $granted, 'decided_by_name' => $by]);
            // Lane satellite-node (W-0723): the main node took this box as the person's own box.
            if ($approve) {
                app(\App\Services\Satellite\OwnBox::class)->afterRemoteDecision($row, $body);
            }
        }

        return [200, ['state' => $approve ? 'approved' : 'refused']];
    }

    private function receiveWithdraw(string $server, string $wire): array
    {
        $row = DB::table('join_requests')->where('wire_id', $wire)->where('direction', 'incoming')->where('peer_server_id', $server)->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        $changed = DB::table('join_requests')->where('id', $row->id)->where('status', 'pending')
            ->update(['status' => 'withdrawn', 'decided_at' => now(), 'updated_at' => now()]);
        if ($changed === 1) {
            $this->record($wire, 'withdrawn', null, $server, []);

            return [200, ['state' => 'withdrawn']];
        }
        // The approval and the withdrawal crossed on the way. The node that asked holds no link, so this one ends.
        if ($row->status === 'approved') {
            $ended = DB::table('peer_links')->where('wire_id', $wire)->where('direction', 'incoming')->where('peer_server_id', $server)->where('status', 'active')
                ->update(['status' => 'ended', 'ended_side' => 'requester', 'ended_at' => now(), 'owed' => null, 'updated_at' => now()]);
            if ($ended === 1) {
                $this->record($wire, 'ended', null, $server, ['side' => 'requester', 'reason' => 'withdrawn']);
            }
        }

        return [200, ['state' => $row->status]];
    }

    private function receiveEnd(string $server, string $wire): array
    {
        $row = DB::table('peer_links')->where('wire_id', $wire)->whereIn('direction', ['outgoing', 'incoming'])->where('peer_server_id', $server)->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        // The other node ended it, so the side that ended it is the side this node is not.
        $changed = DB::table('peer_links')->where('id', $row->id)->where('status', 'active')->update([
            'status' => 'ended', 'ended_side' => $row->direction === 'outgoing' ? 'target' : 'requester',
            'ended_at' => now(), 'owed' => null, 'updated_at' => now(),
        ]);
        if ($changed === 1) {
            $this->record($wire, 'ended', null, $server, ['side' => $row->direction === 'outgoing' ? 'target' : 'requester']);
            // The places this node holds from that node go back (ruling 2026-12-19). A fault here
            // never fails the receipt: the resend pass starts the return again.
            if ($row->kind === 'community') {
                try {
                    app(\App\Services\Federation\Handover\AuthorityHandovers::class)->returnDue($server);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return [200, ['state' => 'ended']];
    }

    // ── Delivery to another node ─────────────────────────────────────────────────────────────

    /**
     * Sends every message that another node has not received yet. `links:resend` calls this.
     * Returns how many were delivered.
     */
    public function resend(int $limit = 200, ?string $serverId = null): int
    {
        if (! $this->ready() || ! $this->federationOn()) {
            return 0;
        }
        $sent = 0;
        $this->unreachable = [];
        // mesh-health lane (W-0619): a server id limits the run to the messages owed to that node.
        $to = fn ($q) => $q->when($serverId !== null, fn ($q) => $q->where('peer_server_id', $serverId));
        foreach ($to(DB::table('join_requests')->whereNotNull('owed'))->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliverRequestRow((string) $id) ? 1 : 0;
        }
        foreach ($to(DB::table('peer_links')->whereNotNull('owed'))->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliverLinkRow((string) $id) ? 1 : 0;
        }

        return $sent;
    }

    /** Delivers the message a request row owes. True when the other node has it. */
    private function deliverRequestRow(string $id): bool
    {
        $row = DB::table('join_requests')->where('id', $id)->first();
        if ($row === null || $row->owed === null || $row->peer_server_id === null) {
            return false;
        }
        $payload = match ($row->owed) {
            'request' => ['type' => 'request', 'wire_id' => $row->wire_id, 'kind' => $row->kind, 'target_ref' => (string) ($row->target_ref ?? ''),
                'requester_name' => $row->requester_name, 'scopes' => $this->listOf($row->scopes), 'message' => (string) ($row->message ?? '')],
            'decision' => ['type' => 'decision', 'wire_id' => $row->wire_id, 'decision' => $row->status,
                'scopes' => $row->granted_scopes !== null ? $this->listOf($row->granted_scopes) : [],
                'decided_by_name' => (string) ($row->decided_by_name ?? ''), 'note' => (string) ($row->decision_note ?? '')],
            'withdraw' => ['type' => 'withdraw', 'wire_id' => $row->wire_id],
            default => null,
        };
        if ($payload === null) {
            return false;
        }
        // Lane satellite-node (W-0723): a request or decision about an own box carries its mark and the node kind.
        $payload += app(\App\Services\Satellite\OwnBox::class)->wire($row);
        $answer = $this->tell((string) $row->peer_server_id, $payload);
        if ($answer === null) {
            return $this->later('join_requests', $id);
        }
        [$status, $state] = $answer;
        // Only the answer of the join-link endpoint counts. A node with links switched off, or one
        // that does not have this feature yet, also answers 404, and the message stays owed.
        if ($row->owed === 'request' && in_array($state, ['not_found', 'invalid', 'conflict'], true)) {
            // The other node holds no such household, organization or person, or it did not take the request. The request ends here.
            DB::table('join_requests')->where('id', $id)->where('status', 'pending')->update([
                'status' => 'refused', 'decision_note' => $state === 'not_found' ? __('The other box did not find it.') : __('The other box did not take the request.'),
                'decided_at' => now(), 'owed' => null, 'updated_at' => now(),
            ]);
            $this->record((string) $row->wire_id, $state === 'not_found' ? 'not_found' : 'not_taken', null, (string) $row->peer_server_id, []);

            return true;
        }
        // "not_found" on a decision or a withdrawal means the other node no longer holds the request. Nothing more is owed.
        if (($status >= 200 && $status < 300) || $state === 'not_found') {
            DB::table('join_requests')->where('id', $id)->where('owed', $row->owed)->update(['owed' => null]);

            return true;
        }

        return $this->later('join_requests', $id);
    }

    /** Tells the other node that a link ended. True when the other node has it. */
    private function deliverLinkRow(string $id): bool
    {
        $row = DB::table('peer_links')->where('id', $id)->first();
        if ($row === null || $row->owed !== 'end' || $row->peer_server_id === null) {
            return false;
        }
        $answer = $this->tell((string) $row->peer_server_id, ['type' => 'end', 'wire_id' => $row->wire_id]);
        // "not_found" is the join-link endpoint saying it holds no such link. A plain 404 is not that answer.
        if ($answer !== null && (($answer[0] >= 200 && $answer[0] < 300) || $answer[1] === 'not_found')) {
            DB::table('peer_links')->where('id', $id)->update(['owed' => null]);

            return true;
        }

        return $this->later('peer_links', $id);
    }

    /** A message that was not delivered goes to the back of the line, so newer messages are not held up by it. Returns false. */
    private function later(string $table, string $id): bool
    {
        DB::table($table)->where('id', $id)->whereNotNull('owed')->update(['updated_at' => now()]);

        return false;
    }

    /**
     * Posts one signed message to a trusted node. Returns the HTTP status and the "state" of the
     * answer, or null when the node was not reached.
     *
     * @return array{0: int, 1: string}|null
     */
    private function tell(string $serverId, array $payload): ?array
    {
        if (isset($this->unreachable[$serverId])) {
            return null;
        }
        try {
            if (! $this->federationOn()) {
                return null;
            }
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                $this->unreachable[$serverId] = true;

                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $state = $response->json('state');

            return [$response->status(), is_string($state) ? $state : ''];
        } catch (\Throwable) {
            // The local step already stands. The message stays owed and is sent again later.
            $this->unreachable[$serverId] = true;

            return null;
        }
    }

    // ── Who stands where ─────────────────────────────────────────────────────────────────────

    /**
     * The binding approver check. Community: a node operator. Household: an active head.
     * Organization: the agent, or a delegate with the membership task. Person: that person.
     */
    private function approves(User $by, string $kind, ?string $targetId): bool
    {
        $me = (string) $by->id;

        return match ($kind) {
            'community' => $this->isOperator($by),
            'person' => $targetId !== null && $targetId === $me,
            // join-approval lane (W-0615): the household's own rule says who decides (a head, or an adult under an adult rule).
            'household' => $targetId !== null && app(JoinApproval::class)->householdMayDecide($me, $targetId),
            'organization' => $targetId !== null && Schema::hasTable('organizations')
                && app(OrgDelegationService::class)->mayPerform($targetId, $by, StaffTask::MEMBERSHIP),
            default => false,
        };
    }

    /**
     * What this person stands for on this node: the households they head and the organizations
     * they act for. The lists on the page are built from it.
     *
     * @return array{me: string, operator: bool, households: list<string>, orgs: list<string>}
     */
    private function standing(User $by): array
    {
        $me = (string) $by->id;
        // join-approval lane (W-0615): the households where this person decides by the household's rule.
        $households = app(JoinApproval::class)->householdsIDecide($me);
        $orgs = [];
        if (Schema::hasTable('organizations')) {
            $soft = Schema::hasColumn('organizations', 'deleted_at');
            $orgs = DB::table('organizations')->where('agent_user_id', $me)->when($soft, fn ($q) => $q->whereNull('deleted_at'))->limit(200)->pluck('id')->map(fn ($v) => (string) $v)->all();
            if (Schema::hasTable('org_staff_grants')) {
                $delegated = DB::table('org_staff_grants as g')->join('organizations as o', 'o.id', '=', 'g.organization_id')
                    ->where('g.grantee_user_id', $me)->where('g.task', StaffTask::MEMBERSHIP)->where('g.status', 'active')->whereNull('g.deleted_at')
                    ->where('o.status', '!=', 'dissolved')->when($soft, fn ($q) => $q->whereNull('o.deleted_at'))
                    ->limit(200)->pluck('o.id')->map(fn ($v) => (string) $v)->all();
                $orgs = array_values(array_unique(array_merge($orgs, $delegated)));
            }
        }

        return ['me' => $me, 'operator' => $this->isOperator($by), 'households' => $households, 'orgs' => $orgs];
    }

    /** Is this person on the asking side of a request or a link on this node? */
    private function onRequesterSide(object $row, array $s): bool
    {
        if (! in_array($row->direction, ['local', 'outgoing'], true)) {
            return false;
        }
        if ($row->requester_user_id !== null && (string) $row->requester_user_id === $s['me']) {
            return true;
        }

        // A request that the node made to another node belongs to every operator of the node.
        return $s['operator'] && $row->direction === 'outgoing' && in_array($row->kind, self::NODE_KINDS, true);
    }

    /** Is this person an approver of the target of a request or a link on this node? */
    private function onTargetSide(object $row, array $s): bool
    {
        if (! in_array($row->direction, ['local', 'incoming'], true)) {
            return false;
        }
        $target = $row->target_id !== null ? (string) $row->target_id : null;

        return match ((string) $row->kind) {
            'community' => $s['operator'],
            'person' => $target === $s['me'],
            'household' => $target !== null && in_array($target, $s['households'], true),
            'organization' => $target !== null && in_array($target, $s['orgs'], true),
            default => false,
        };
    }

    /** The same rule as onRequesterSide, as a query filter. */
    private function whereRequesterSide($q, array $s): void
    {
        $q->whereIn('direction', ['local', 'outgoing'])->where(function ($w) use ($s) {
            $w->where('requester_user_id', $s['me']);
            if ($s['operator']) {
                $w->orWhere(fn ($p) => $p->where('direction', 'outgoing')->whereIn('kind', self::NODE_KINDS));
            }
        });
    }

    /** The same rule as onTargetSide, as a query filter. */
    private function whereTargetSide($q, array $s): void
    {
        $q->whereIn('direction', ['local', 'incoming'])->where(function ($w) use ($s) {
            $w->where(fn ($p) => $p->where('kind', 'person')->where('target_id', $s['me']));
            if ($s['households'] !== []) {
                $w->orWhere(fn ($p) => $p->where('kind', 'household')->whereIn('target_id', $s['households']));
            }
            if ($s['orgs'] !== []) {
                $w->orWhere(fn ($p) => $p->where('kind', 'organization')->whereIn('target_id', $s['orgs']));
            }
            if ($s['operator']) {
                $w->orWhere('kind', 'community');
            }
        });
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /**
     * Finds the target on this node. A community is this node. A person is found by email
     * address. A household is found by the email address of one of its heads, or by its id.
     * An organization is found by its id.
     *
     * @return array{id: ?string, label: string}|null
     */
    private function resolve(string $kind, string $ref): ?array
    {
        $ref = trim($ref);
        if ($kind === 'community') {
            return ['id' => null, 'label' => $this->nodeName()];
        }
        if ($kind === 'person') {
            $p = RealPeople::byEmail($ref);

            return $p !== null ? ['id' => (string) $p->id, 'label' => mb_substr((string) (($p->display_name ?? null) ?: $p->name), 0, 160)] : null;
        }
        if ($kind === 'household') {
            if (! Schema::hasTable('households') || $ref === '') {
                return null;
            }
            if (Str::isUuid($ref)) {
                $h = DB::table('households')->where('id', $ref)->whereNull('deleted_at')->first(['id', 'name']);
            } else {
                $p = RealPeople::byEmail($ref);
                $h = $p === null ? null : DB::table('households as h')->join('household_members as m', 'm.household_id', '=', 'h.id')
                    ->where('m.user_id', $p->id)->where('m.role', 'head')->where('m.status', 'active')->whereNull('h.deleted_at')
                    ->orderBy('h.created_at')->select('h.id', 'h.name')->first();
            }

            return $h !== null ? ['id' => (string) $h->id, 'label' => mb_substr((string) $h->name, 0, 160)] : null;
        }
        if ($kind === 'organization') {
            if (! Schema::hasTable('organizations') || ! Str::isUuid($ref)) {
                return null;
            }
            $o = DB::table('organizations')->where('id', $ref)->where('status', '!=', 'dissolved')
                ->when(Schema::hasColumn('organizations', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->first(['id', 'name']);

            return $o !== null ? ['id' => (string) $o->id, 'label' => mb_substr((string) $o->name, 0, 160)] : null;
        }

        return null;
    }

    /** Makes the link row for an approved request. The link carries the request's wire_id. */
    private function makeLink(object $request, array $granted): void
    {
        DB::table('peer_links')->insert([
            'id' => (string) Str::uuid(), 'wire_id' => $request->wire_id, 'join_request_id' => $request->id,
            'direction' => $request->direction, 'kind' => $request->kind,
            'target_id' => $request->target_id, 'target_label' => $request->target_label,
            'requester_user_id' => $request->requester_user_id, 'requester_name' => $request->requester_name,
            'peer_server_id' => $request->peer_server_id, 'peer_name' => $request->peer_name,
            'scopes' => json_encode(array_values($granted)), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Lane join (W-0780): a household join on this same box makes the person a member at once.
        $this->joinHouseholdHere($request);
    }

    /**
     * Lane join (W-0780, design S2.3). An approved household request on this box (direction local)
     * adds the person who asked to the household as an active member. A new row is an adult. A
     * member row that exists (invited, or left before) is made active again with its own role and minor mark. A request from another node makes no
     * member row here: that person lives on the other node (HouseholdAcross reads the link).
     * Runs inside the transaction of the decision, so the link and the member come together.
     */
    private function joinHouseholdHere(object $request): void
    {
        if ((string) $request->kind !== 'household' || (string) $request->direction !== 'local'
            || $request->target_id === null || $request->requester_user_id === null || ! Schema::hasTable('household_members')) {
            return;
        }
        $household = (string) $request->target_id;
        $person = (string) $request->requester_user_id;
        $set = ['status' => 'active', 'joined_at' => now(), 'updated_at' => now()];
        $minorFlag = Schema::hasColumn('household_members', 'is_minor');
        $old = DB::table('household_members')->where('household_id', $household)->where('user_id', $person)->first();
        if ($old !== null) {
            if ($old->status !== 'active') {
                // The row keeps the role and the minor mark it had. The household rules hold: a minor
                // is a child (or a guest), never an adult, and a head who left comes back as an adult.
                $role = in_array((string) $old->role, ['adult', 'child', 'guest'], true) ? (string) $old->role : 'adult';
                $minor = $minorFlag && ! empty($old->is_minor);
                if ($role === 'child' || ($minor && $role === 'adult')) {
                    [$role, $minor] = ['child', true];
                } else {
                    $minor = $minor && $role === 'guest';
                }
                DB::table('household_members')->where('id', $old->id)->update($set + ['role' => $role] + ($minorFlag ? ['is_minor' => $minor] : []));
            }

            return;
        }
        // A new member is an adult, as an invitation with no word on age is (Households::invite).
        // The head changes the role or sets a birth date on the household page.
        DB::table('household_members')->insert($set + ['role' => 'adult', 'id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $person, 'created_at' => now()]
            + ($minorFlag ? ['is_minor' => false] : []));
    }

    /**
     * Lane join (W-0780). A household link on this box that ends takes the person out of the
     * household again: the link was the permission. A head is never taken out here.
     */
    private function leaveHouseholdHere(object $link): void
    {
        if ((string) $link->kind !== 'household' || (string) $link->direction !== 'local'
            || $link->target_id === null || $link->requester_user_id === null || ! Schema::hasTable('household_members')) {
            return;
        }
        DB::table('household_members')->where('household_id', (string) $link->target_id)->where('user_id', (string) $link->requester_user_id)
            ->where('status', 'active')->where('role', '!=', 'head')->update(['status' => 'left', 'updated_at' => now()]);
    }

    /** Writes one line of the record. Every step of a request and a link is kept. */
    private function record(string $wireId, string $event, ?User $actor, ?string $serverId, array $detail): void
    {
        DB::table('join_link_events')->insert([
            'id' => (string) Str::uuid(), 'wire_id' => $wireId, 'event' => $event,
            'actor_user_id' => $actor !== null ? (string) $actor->id : null, 'actor_name' => $actor !== null ? $this->nameOf($actor) : null,
            'actor_server_id' => $serverId, 'detail' => $detail !== [] ? json_encode($detail) : null, 'created_at' => now(),
        ]);
    }

    /** The trusted nodes a request can go to. Empty when links to other nodes are off. */
    private function peers(): array
    {
        if (! $this->federationOn() || ! Schema::hasTable('federation_peers')) {
            return [];
        }

        return DB::table('federation_peers')->whereNull('deleted_at')->whereIn('status', self::TRUSTED)->orderBy('created_at')->limit(50)->get(['id', 'name', 'url'])
            ->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) ($p->name ?: $p->url)])->all();
    }

    private function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }

    private function nodeName(): string
    {
        $name = Schema::hasTable('instance_settings') ? (string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name') : '';

        return trim($name) !== '' ? mb_substr(trim($name), 0, 160) : __('This community');
    }

    private function peerName(FederationPeer $peer): string
    {
        return mb_substr((string) ($peer->name ?: $peer->url ?: $peer->server_id), 0, 160);
    }

    private function isOperator(User $by): bool
    {
        return (bool) ($by->is_operator ?? false);
    }

    private function nameOf(User $by): string
    {
        return mb_substr((string) (($by->display_name ?? null) ?: $by->name), 0, 160);
    }

    /** Keeps the known scope names, once each, in the fixed order. */
    private function cleanScopes(array $scopes): array
    {
        $scopes = array_filter($scopes, 'is_string');

        return array_values(array_intersect(self::SCOPES, $scopes));
    }

    /** Reads a stored list. The database returns it as text or as a list. */
    private function listOf(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    // ── join-approval lane (W-0615): what JoinApproval reads and does through this class ───────

    /** Finds a target on this node, the same way a request does. Null when there is none. */
    public function targetFor(string $kind, string $ref): ?array
    {
        return in_array($kind, self::KINDS, true) ? $this->resolve($kind, $ref) : null;
    }

    /** Keeps the known scope names. */
    public function scopesFrom(array $scopes): array
    {
        return $this->cleanScopes($scopes);
    }

    /** The households and organizations this person stands for. */
    public function standingOf(User $by): array
    {
        return $this->standing($by);
    }

    /** Writes one line of the record of a request. */
    public function writeEvent(string $wireId, string $event, ?User $actor, ?string $serverId, array $detail): void
    {
        $this->record($wireId, $event, $actor, $serverId, $detail);
    }

    /** The name this node shows to other nodes. */
    public function thisNodeName(): string
    {
        return $this->nodeName();
    }

    /**
     * Accepts a waiting request because its body is set to accept with no approval. The owner who
     * chose that setting is recorded as the decider. With $tell true another node is told at once.
     * True when the request was accepted here.
     */
    public function acceptBySetting(string $requestId, ?User $owner, string $note, bool $tell): bool
    {
        $row = $this->ready() ? DB::table('join_requests')->where('id', $requestId)->first() : null;
        if ($row === null || $row->status !== 'pending' || ! in_array($row->direction, ['local', 'incoming'], true)) {
            return false;
        }
        $granted = $this->listOf($row->scopes);
        $owes = $row->direction === 'incoming' && $tell;
        $done = DB::transaction(function () use ($row, $owner, $note, $granted, $owes) {
            $changed = DB::table('join_requests')->where('id', $row->id)->where('status', 'pending')->update([
                'status' => 'approved', 'granted_scopes' => json_encode($granted),
                'decided_by_user_id' => $owner !== null ? (string) $owner->id : null, 'decided_by_name' => $owner !== null ? $this->nameOf($owner) : null,
                'decision_note' => mb_substr($note, 0, 300), 'decided_at' => now(), 'owed' => $owes ? 'decision' : null, 'updated_at' => now(),
            ]);
            if ($changed !== 1) {
                return false;
            }
            $this->makeLink($row, $granted);

            return true;
        });
        if (! $done) {
            return false;
        }
        $this->record((string) $row->wire_id, 'accepted_by_setting', $owner, null, ['scopes' => $granted]);
        if ($owes) {
            $this->deliverRequestRow((string) $row->id);
        }

        return true;
    }
}
