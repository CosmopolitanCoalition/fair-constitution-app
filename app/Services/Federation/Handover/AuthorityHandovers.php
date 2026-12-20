<?php

namespace App\Services\Federation\Handover;

use App\Models\FederationPeer;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\User;
use App\Services\ConstitutionalValidator;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\OperationalBundleService;
use App\Services\Federation\PartitionExportService;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\MeshSettings;
use App\Services\PublicRecordService;
use App\Support\RealPeople;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane authority-handover (W-0690): the handover of one place's write authority from this node to
 * another node, or from another node to this one. Every node runs both sides.
 *
 * The sequence, with node A holding the place and node B asking for it:
 *   1. B's operator asks A for the place, with reasons (ask). The request travels signed on the
 *      peer channel (HandoverWire) under an approved community link between the two nodes.
 *   2. A opens a decision. The place's seated legislature votes on it through the existing chamber
 *      vote (F-LEG-049, HandoverDecisions). With no seated legislature, the operator board of A
 *      decides (F-LEG-050). The request, the vote and the result are public records of the place.
 *   3. On a pass, A signs the place manifest and seals the place's election keys to B (pass). A
 *      refuses writes for the place from this moment (HandoverWriteGate) and sends the transfer.
 *   4. B opens the keys and re-wraps them for itself through the existing re-wrap code, which
 *      fails closed. Then B takes the place through the existing authority flip, and answers.
 *   5. Only on B's answer does A record the flip to B (AuthorityFlipService::exportFlip). On a
 *      failed re-wrap nothing moves and both rows hold the reason.
 * The operator of A can push a waiting step again (complete) or undo the handover (undo) at any
 * time before B's confirmation. A handover back uses the same path with the sides swapped.
 *
 * THE RETURN (operator ruling 2026-12-19, rubric end-box-link; work row W-0966). The owner of a box
 * may end a link at any time. The box then loses the authority it held through the link. When
 * the community link with a node ends, each place this node took from that node goes back to it
 * by the same transfer: this node signs the place manifest, seals the election keys, refuses
 * writes for the place, and sends a `return`. The node that gave the place takes it with no new
 * request and no new vote, because it handed the place over under the link that ends. The link
 * ends on this node when the other node has confirmed every return (leave, linkEndsAfterReturn).
 * When the other node ended the link, this node returns the places the same way (returnDue).
 * Rulings of 2026-12-19, night: the return does not wait for an election (W-0997), and when the
 * other node does not answer for the wait of the mesh the link ends anyway (endOverdue, W-0998).
 *
 * The rows are small. No read here walks a large table; the place subtree is read once, when the
 * manifest is made, by the same recursive read the existing flip uses.
 */
class AuthorityHandovers
{
    public const TABLE = 'authority_handovers';

    public const BOARD_TABLE = 'authority_handover_board_votes';

    /** The chamber-vote proposal kind of the handover act (F-LEG-049). */
    public const KIND = 'authority_handover';

    /**
     * The vote type of the handover act. The existing authority grant (LocalAutonomyService) is
     * driven by the granting legislature's own two-thirds chamber vote, and the chamber acts of
     * the same weight (union, disintermediation, election board) open under committee_create:
     * a supermajority of ALL serving members, one lane per chamber, so both chambers must agree.
     */
    public const VOTE_TYPE = 'committee_create';

    /** The link scope a node needs to ask for a place: it is a member node of this community. */
    public const LINK_SCOPE = 'members';

    /**
     * Election states from the opening of voting until certification. A handover that a node asks
     * for waits for them (holderRefusal). The return of a place when a link ends does not wait
     * (operator ruling 2026-12-19, night, rubric mesh-leave-during-election, work row W-0997): the
     * rows of the election, its ballots and its key travel with the place (MeshCopy), and the node
     * that takes the place runs the election on.
     */
    public const VOTING_STATUSES = ['approval_open', 'finalist_cutoff', 'ranked_open', 'voting_closed', 'tabulating', 'audit_rerun'];

    /** Holder states in which the decision or the transfer is still running. */
    public const OPEN_HOLDER = ['deciding', 'sending'];

    /** Seeker states in which the request is still running. */
    public const OPEN_SEEKER = ['asked', 'deciding'];

    /** `decided_by` of a return row: the owner of this box ended the link, or the other node ended it. */
    public const RETURN_BY = ['owner', 'peer'];

    /** The most places one link end returns. A node holds few places through one link. */
    private const RETURN_LIMIT = 50;

    /** The most open requests one other node may have waiting here. */
    public const OPEN_PER_PEER = 20;

    private const LIST_LIMIT = 20;

    private const BOARD_LIMIT = 100;

    private const CHUNK = 1000;

    public function __construct(
        private readonly JoinLinks $links,
        private readonly PartitionExportService $partition,
        private readonly PublicRecordService $records,
    ) {}

    /** True when this node holds the tables. A box before its database update has none. */
    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable(self::BOARD_TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    // ── The seeking node asks ─────────────────────────────────────────────────────────────────

    /**
     * The operator of this node asks a linked node for write authority over one place.
     *
     * @return array{0: ?string, 1: ?string} a plain sentence when refused, and the new row id
     */
    public function ask(User $by, string $jurisdictionId, ?string $peerId, string $reasons): array
    {
        if (! $this->ready()) {
            return ['This node is not ready for handovers yet.', null];
        }
        if (! (bool) ($by->is_operator ?? false)) {
            return ['Only the operator of this node can ask for a place.', null];
        }
        if (! $this->federationOn()) {
            return ['Links to other nodes are switched off on this node.', null];
        }
        $reasons = mb_substr(trim($reasons), 0, 1000);
        if ($reasons === '') {
            return ['Say why this node should hold the place.', null];
        }
        $place = $this->place($jurisdictionId);
        if ($place === null) {
            return ['This place was not found.', null];
        }
        $peer = null;
        if ($peerId !== null && Str::isUuid($peerId)) {
            $peer = FederationPeer::query()->find($peerId);
        } elseif ($place->authoritative_server_id !== null) {
            $peer = FederationPeer::query()->where('server_id', (string) $place->authoritative_server_id)->first();
        }
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return ['Choose a linked node that holds this place.', null];
        }
        $server = (string) $peer->server_id;
        $link = $this->linkWith($server);
        if ($link === null) {
            return ['This node has no approved community link with that node.', null];
        }
        $waiting = DB::table(self::TABLE)->where('side', 'seeker')->where('jurisdiction_id', (string) $place->id)
            ->whereIn('status', self::OPEN_SEEKER)->exists();
        if ($waiting) {
            return ['A request for this place is already waiting.', null];
        }

        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'side' => 'seeker', 'jurisdiction_id' => (string) $place->id,
            'place_name' => mb_substr((string) $place->name, 0, 160), 'peer_server_id' => $server, 'peer_name' => self::nameOf($peer),
            'link_id' => (string) $link->id, 'reasons' => $reasons, 'status' => 'asked', 'owed' => 'request',
            'requested_by_user_id' => (string) $by->id, 'requested_by_name' => mb_substr((string) ($by->display_name ?? $by->name ?? ''), 0, 160),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->publish((string) $place->id, $id, __('Request for write authority sent'),
            __('This node asked :node for write authority over :place. Reasons: :reasons', ['node' => self::nameOf($peer), 'place' => $place->name, 'reasons' => $reasons]));
        app(HandoverWire::class)->deliver($id);

        return [null, $id];
    }

    // ── The holding node decides ──────────────────────────────────────────────────────────────

    /**
     * Why this node cannot hand this place over now, in one plain sentence, or null. The place
     * must exist, this node must hold it, and no election inside it may be in its voting period.
     */
    public function holderRefusal(string $jurisdictionId): ?string
    {
        $place = $this->place($jurisdictionId);
        if ($place === null) {
            return 'This place was not found on this node.';
        }
        if ($place->authoritative_server_id !== null) {
            return 'This node does not hold this place, so it cannot hand it over.';
        }
        if ($this->votingElectionIn((string) $place->id)) {
            return 'An election in this place is in its voting period. The place can be handed over after the election is certified.';
        }

        return null;
    }

    /** True when an election in the place or a place inside it is between the opening of voting and certification. */
    public function votingElectionIn(string $rootId): bool
    {
        if (! Schema::hasTable('elections')) {
            return false;
        }
        foreach (array_chunk($this->partition->descendants($rootId), self::CHUNK) as $chunk) {
            if (DB::table('elections')->whereIn('jurisdiction_id', $chunk)->whereIn('status', self::VOTING_STATUSES)->whereNull('deleted_at')->exists()) {
                return true;
            }
        }

        return false;
    }

    /** The legislature that decides for the place, or null when none is seated and the operator board decides. */
    public function seatedLegislature(string $jurisdictionId): ?Legislature
    {
        return Legislature::ofPlace($jurisdictionId, seatedOnly: true);
    }

    /** Records the chamber vote that now decides the request. */
    public function noteVoteOpened(string $id, string $legislatureId, string $proposalId, string $voteId): void
    {
        DB::table(self::TABLE)->where('id', $id)->update([
            'decided_by' => 'legislature', 'legislature_id' => $legislatureId, 'proposal_id' => $proposalId, 'vote_id' => $voteId, 'updated_at' => now(),
        ]);
    }

    /**
     * The decision passed. This node signs the place manifest, seals the election keys to the
     * other node, refuses writes for the place from now on, and sends the transfer once the
     * current transaction commits. A row that is not deciding any more is left as it is.
     */
    public function pass(string $id, string $decidedBy): void
    {
        $row = $this->holderRow($id);
        if ($row === null || $row->status !== 'deciding') {
            return;
        }
        $refusal = $this->holderRefusal((string) $row->jurisdiction_id);
        if ($refusal !== null) {
            $this->end($id, 'failed', $refusal, 'answer', $decidedBy);

            return;
        }
        $peer = FederationPeer::query()->where('server_id', (string) $row->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || $peer->public_key === null) {
            $this->end($id, 'failed', __('This node no longer has a trusted link with :node, so it cannot hand the place over.', ['node' => $row->peer_name]), 'answer', $decidedBy);

            return;
        }

        try {
            $root = (string) $row->jurisdiction_id;
            $manifest = $this->partition->buildManifest($root, $this->partition->descendants($root), $this->headSeq());
            $signature = app(InstanceIdentityService::class)->sign($this->partition->signingPayload($manifest));
            $bundle = app(OperationalBundleService::class)->buildSealedFor($root, $peer);
        } catch (\Throwable $e) {
            report($e);
            $this->end($id, 'failed', __('This node could not prepare the place and its election keys for :node.', ['node' => $row->peer_name]), 'answer', $decidedBy);

            return;
        }

        DB::table(self::TABLE)->where('id', $id)->where('status', 'deciding')->update([
            'status' => 'sending', 'decided_by' => $decidedBy, 'decided_at' => now(), 'owed' => 'transfer', 'reason' => null,
            'manifest' => json_encode($manifest, JSON_UNESCAPED_SLASHES), 'manifest_signature' => $signature, 'sealed' => (string) $bundle['sealed'],
            'election_count' => (int) $bundle['export']->election_count, 'operational_export_id' => (string) $bundle['export']->id,
            'updated_at' => now(),
        ]);
        $this->publish((string) $row->jurisdiction_id, $id, __('Write authority handover passed'),
            __('The decision passed. Write authority over :place is being handed to :node. This node takes no changes for the place until :node confirms.', ['place' => $row->place_name, 'node' => $row->peer_name]),
            'act');
        DB::afterCommit(fn () => app(HandoverWire::class)->deliver($id));
    }

    /** The decision failed. Nothing moves. The other node is told the reason. */
    public function refuse(string $id, string $reason, string $decidedBy): void
    {
        $row = $this->holderRow($id);
        if ($row === null || $row->status !== 'deciding') {
            return;
        }
        $this->end($id, 'refused', $reason, 'answer', $decidedBy);
    }

    // ── The operator of the holding node completes or undoes ──────────────────────────────────

    /** Sends the waiting step of a handover again, now. The escape hatch: it is never refused because a delivery waits. */
    public function complete(User $by, string $id): ?string
    {
        if (! (bool) ($by->is_operator ?? false)) {
            return 'Only the operator of this node can do this.';
        }
        $row = $this->row($id);
        if ($row === null) {
            return 'This handover was not found.';
        }
        if ($row->owed === null) {
            return match ($row->status) {
                'deciding' => 'The decision is not made yet. Nothing waits to be sent.',
                'confirmed', 'held' => 'This handover is already confirmed.',
                default => 'Nothing waits to be sent for this handover.',
            };
        }
        DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);
        app(HandoverWire::class)->deliver($id);

        return null;
    }

    /** Undoes a handover that the other node has not confirmed. Nothing moves; the other node is told. */
    public function undo(User $by, string $id): ?string
    {
        if (! (bool) ($by->is_operator ?? false)) {
            return 'Only the operator of this node can do this.';
        }
        $row = $this->holderRow($id);
        if ($row === null) {
            return 'This handover was not found on the node that holds the place.';
        }
        if (! in_array($row->status, self::OPEN_HOLDER, true)) {
            return $row->status === 'confirmed'
                ? 'The other node has confirmed this handover. Ask it to hand the place back through the same steps.'
                : 'This handover has already ended.';
        }
        $changed = DB::table(self::TABLE)->where('id', $id)->whereIn('status', self::OPEN_HOLDER)->update([
            'status' => 'undone', 'reason' => 'The operator of the node that holds the place undid the handover before it was confirmed.',
            'owed' => 'cancel', 'sealed' => null, 'ended_by_user_id' => (string) $by->id, 'ended_at' => now(), 'updated_at' => now(),
        ]);
        if ($changed !== 1) {
            return 'This handover changed while you looked at it. Load the page again.';
        }
        $this->publish((string) $row->jurisdiction_id, $id, __('Write authority handover undone'),
            __('The operator of this node undid the handover of :place to :node. This node keeps write authority over the place.', ['place' => $row->place_name, 'node' => $row->peer_name]));
        app(HandoverWire::class)->deliver($id);

        return null;
    }

    // ── The return, when the community link with a node ends ─────────────────────────────────

    /**
     * The places this node holds through one community link: taken from the other node of the
     * link by a handover and still held here. Empty when another approved community link with
     * that node stays, because the authority then rests on that link.
     *
     * @return list<object> the seeker rows, oldest first
     */
    public function heldThrough(object $link): array
    {
        if (! $this->ready() || (string) ($link->kind ?? '') !== 'community' || ($link->peer_server_id ?? null) === null) {
            return [];
        }
        $server = (string) $link->peer_server_id;
        $other = DB::table('peer_links')->where('peer_server_id', $server)->where('kind', 'community')->where('status', 'active')
            ->where('id', '<>', (string) $link->id)->orderBy('created_at')->limit(10)->get(['id']);
        foreach ($other as $o) {
            if ($this->links->allows((string) $o->id, self::LINK_SCOPE)) {
                return [];
            }
        }
        $rows = DB::table(self::TABLE)->where('side', 'seeker')->where('status', 'held')->where('peer_server_id', $server)
            ->where(fn ($q) => $this->notOwnAgain($q))
            ->orderBy('created_at')->limit(self::RETURN_LIMIT)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $here = DB::table('jurisdictions')->whereIn('id', $rows->pluck('jurisdiction_id')->unique()->values()->all())
            ->whereNull('authoritative_server_id')->whereNull('deleted_at')->pluck('id')->map(fn ($i) => (string) $i)->all();

        return $rows->filter(fn ($r) => in_array((string) $r->jurisdiction_id, $here, true))->unique('jurisdiction_id')->values()->all();
    }

    /**
     * The places this node handed to the other node of a link, which that node still holds. They
     * stay with that node when the link ends. Names only, for the page.
     *
     * @return list<string>
     */
    public function gaveThrough(object $link): array
    {
        if (! $this->ready() || (string) ($link->kind ?? '') !== 'community' || ($link->peer_server_id ?? null) === null) {
            return [];
        }
        $server = (string) $link->peer_server_id;
        $rows = DB::table(self::TABLE)->where('side', 'holder')->where('status', 'confirmed')->where('peer_server_id', $server)
            ->orderBy('created_at')->limit(self::RETURN_LIMIT)->get(['jurisdiction_id', 'place_name']);
        if ($rows->isEmpty()) {
            return [];
        }
        $there = DB::table('jurisdictions')->whereIn('id', $rows->pluck('jurisdiction_id')->unique()->values()->all())
            ->where('authoritative_server_id', $server)->pluck('id')->map(fn ($i) => (string) $i)->all();

        return $rows->filter(fn ($r) => in_array((string) $r->jurisdiction_id, $there, true))->unique('jurisdiction_id')
            ->map(fn ($r) => (string) $r->place_name)->values()->all();
    }

    /** The returns of one link that the other node has not confirmed yet. */
    public function returnsWaiting(string $linkId): int
    {
        return $this->ready() ? DB::table(self::TABLE)->where('side', 'holder')->where('status', 'sending')
            ->whereIn('decided_by', self::RETURN_BY)->where('link_id', $linkId)->count() : 0;
    }

    /**
     * The owner of this box ends a community link. Every place this box holds through the link
     * starts its way back now, also during an election (work row W-0997: no wait). Null when
     * nothing waits and the link may end in this step. A plain sentence when the link ends later:
     * the other node has not confirmed a return yet. The link then ends when that node confirms,
     * or when it has not answered for the wait of the mesh (endOverdue, work row W-0998).
     */
    public function leave(object $link, User $by): ?string
    {
        $held = $this->heldThrough($link);
        foreach ($held as $row) {
            $this->startReturn($row, $link, 'owner', $by);
        }
        if ($this->returnsWaiting((string) $link->id) === 0) {
            return null;
        }
        // A wait of zero days ends the link in this step.
        $this->endOverdue((string) $link->id);
        if (DB::table('peer_links')->where('id', (string) $link->id)->value('status') !== 'active') {
            return null;
        }
        $days = 0;
        foreach ($held as $row) {
            $days = max($days, app(MeshSettings::class)->daysFor((string) $row->jurisdiction_id));
        }

        return __('This box is handing its places back to :node and takes no changes for them now. The link ends when :node confirms. If :node does not answer for :days days, the link ends then and the places stay readable on this box.',
            ['node' => $link->peer_name ?? '', 'days' => $days]);
    }

    /**
     * Ends the links whose return the other node has not confirmed for the wait of the mesh
     * (operator ruling 2026-12-19, night, rubric mesh-handback-unreachable, work row W-0998). The
     * wait of a place is the value its legislature set, or the mesh value (MeshSettings). The
     * link ends on this box. The place stays readable here and takes no changes, and the return
     * stays owed: it is sent again until the other node takes it (HandoverWire::resend), and the
     * resync brings the two boxes in step (MeshResync). Bounded: at most RETURN_LIMIT rows.
     * Returns the links that ended.
     */
    public function endOverdue(?string $linkId = null, ?string $serverId = null): int
    {
        if (! $this->ready() || ! $this->links->ready()) {
            return 0;
        }
        $rows = DB::table(self::TABLE)->where('side', 'holder')->where('status', 'sending')->where('decided_by', 'owner')->whereNotNull('link_id')
            ->when($linkId !== null, fn ($q) => $q->where('link_id', $linkId))
            ->when($serverId !== null, fn ($q) => $q->where('peer_server_id', $serverId))
            ->orderBy('created_at')->limit(self::RETURN_LIMIT)->get();
        $ended = [];
        $wait = app(MeshSettings::class);
        // A link ends when every return of it is overdue. One return inside its wait keeps the link.
        $due = [];
        foreach ($rows as $row) {
            $days = $wait->daysFor((string) $row->jurisdiction_id);
            $over = Carbon::parse($row->created_at)->lte(now()->subDays($days));
            $due[(string) $row->link_id] = ($due[(string) $row->link_id] ?? true) && $over;
        }
        foreach ($rows as $row) {
            $link = (string) $row->link_id;
            if (! ($due[$link] ?? false)) {
                continue;
            }
            if (! isset($ended[$link])) {
                if (DB::table('peer_links')->where('id', $link)->value('status') !== 'active') {
                    continue;
                }
                $this->links->linkEndsAfterReturn($link, $row->requested_by_user_id !== null ? (string) $row->requested_by_user_id : null);
                $ended[$link] = true;
            }
            $days = $wait->daysFor((string) $row->jurisdiction_id);
            $reason = __(':node did not answer for :days days. The link has ended. :place stays readable on this box and takes no changes. This box hands :place back when :node answers.',
                ['node' => $row->peer_name, 'days' => $days, 'place' => $row->place_name]);
            DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->update(['reason' => mb_substr($reason, 0, 500), 'updated_at' => now()]);
            $this->publish((string) $row->jurisdiction_id, (string) $row->id, __('Link ended while the other node did not answer'), $reason, 'act');
        }

        return count($ended);
    }

    /**
     * Returns the places this node still holds from a node with which no approved community link
     * stays. The link receive path calls this when the other node ended the link, and the resend
     * pass calls it again, so a place that waited for the other node goes back later. An election
     * in its voting period does not hold the return (work row W-0997). Bounded: at most RETURN_LIMIT held rows are read. Returns the returns started.
     */
    public function returnDue(?string $serverId = null): int
    {
        if (! $this->ready() || ! $this->links->ready()) {
            return 0;
        }
        $rows = DB::table(self::TABLE)->where('side', 'seeker')->where('status', 'held')
            ->where(fn ($q) => $this->notOwnAgain($q))
            ->when($serverId !== null, fn ($q) => $q->where('peer_server_id', $serverId))
            ->orderBy('created_at')->limit(self::RETURN_LIMIT)->get();
        $started = 0;
        $linked = [];
        foreach ($rows as $row) {
            $server = (string) $row->peer_server_id;
            $linked[$server] ??= $this->linkWith($server) !== null;
            if ($linked[$server]) {
                continue;
            }
            $place = $this->place((string) $row->jurisdiction_id);
            if ($place === null || $place->authoritative_server_id !== null) {
                continue;
            }
            $link = (object) ['id' => $row->link_id, 'peer_name' => $row->peer_name, 'peer_server_id' => $server];
            $started += $this->startReturn($row, $link, 'peer', null) !== null ? 1 : 0;
        }

        return $started;
    }

    /**
     * Leaves out the place a node handed back to this node. That place is this node's own again:
     * this node gave it first, so it never goes "back" to the node that returned it. Found by the
     * first test with two boxes (MeshRulingsTwoBoxTest): without this the two boxes passed the
     * place to and fro when the link ended.
     */
    private function notOwnAgain(\Illuminate\Database\Query\Builder $q): void
    {
        $q->whereNull('decided_by')->orWhere('decided_by', '<>', 'return');
    }

    /**
     * Starts the return of one held place: the same preparation as a passed handover (pass), with
     * no request and no vote. The row is a holder row in `sending`, so the write gate refuses
     * changes for the place from now on. Returns the row id, or null when nothing was started.
     */
    private function startReturn(object $held, object $link, string $decidedBy, ?User $by): ?string
    {
        $root = (string) $held->jurisdiction_id;
        $open = DB::table(self::TABLE)->where('side', 'holder')->where('jurisdiction_id', $root)->whereIn('status', self::OPEN_HOLDER)->first(['id', 'decided_by']);
        if ($open !== null) {
            // A return already runs: send it again. Another handover of the place keeps its own course.
            if (in_array((string) $open->decided_by, self::RETURN_BY, true)) {
                app(HandoverWire::class)->deliver((string) $open->id);
            }

            return null;
        }
        $peer = FederationPeer::query()->where('server_id', (string) $held->peer_server_id)->first();
        if ($peer === null || $peer->public_key === null) {
            return null;
        }
        try {
            $manifest = $this->partition->buildManifest($root, $this->partition->descendants($root), $this->headSeq());
            $signature = app(InstanceIdentityService::class)->sign($this->partition->signingPayload($manifest));
            $bundle = app(OperationalBundleService::class)->buildSealedFor($root, $peer);
        } catch (\Throwable $e) {
            report($e);
            $this->publish($root, (string) $held->id, __('Write authority return failed'),
                __('This node could not prepare :place and its election keys for the return to :node. This node still holds the place.', ['place' => $held->place_name, 'node' => $held->peer_name]));

            return null;
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'side' => 'holder', 'jurisdiction_id' => $root,
            'place_name' => (string) $held->place_name, 'peer_server_id' => (string) $held->peer_server_id, 'peer_name' => $held->peer_name,
            'link_id' => $link->id !== null ? (string) $link->id : null,
            'reasons' => $decidedBy === 'owner'
                ? 'The owner of the box ended the link. The place returns to the node that gave it.'
                : 'The other node ended the link. The place returns to the node that gave it.',
            'status' => 'sending', 'decided_by' => $decidedBy, 'decided_at' => now(), 'owed' => 'return',
            'manifest' => json_encode($manifest, JSON_UNESCAPED_SLASHES), 'manifest_signature' => $signature, 'sealed' => (string) $bundle['sealed'],
            'election_count' => (int) $bundle['export']->election_count, 'operational_export_id' => (string) $bundle['export']->id,
            'requested_by_user_id' => $by !== null ? (string) $by->id : null,
            'requested_by_name' => $by !== null ? mb_substr((string) ($by->display_name ?? $by->name ?? ''), 0, 160) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->publish($root, $id, __('Write authority return started'),
            __('The link with :node ends. Write authority over :place is being handed back to :node. This node takes no changes for the place from now on.', ['place' => $held->place_name, 'node' => $held->peer_name]),
            'act');
        app(HandoverWire::class)->deliver($id);

        return $id;
    }

    /**
     * The other node confirmed one return. The row this node took the place under is closed as
     * returned, and the link ends when no return of it still waits.
     */
    public function afterReturnConfirmed(object $row): void
    {
        DB::table(self::TABLE)->where('side', 'seeker')->where('status', 'held')->where('peer_server_id', (string) $row->peer_server_id)
            ->where('jurisdiction_id', (string) $row->jurisdiction_id)
            ->update(['status' => 'returned', 'ended_at' => now(), 'updated_at' => now()]);
        if ($row->decided_by === 'owner' && $row->link_id !== null && $this->returnsWaiting((string) $row->link_id) === 0) {
            $this->links->linkEndsAfterReturn((string) $row->link_id, $row->requested_by_user_id !== null ? (string) $row->requested_by_user_id : null);
        }
    }

    // ── The operator board, for a place with no seated legislature ───────────────────────────

    /**
     * The ids of the operator board: the real operators of this node. The order by created_at
     * matches the partial index users_operator_idx, so the read never walks the users table.
     */
    public function boardIds(): array
    {
        return RealPeople::query()->where('is_operator', true)->orderBy('created_at')->limit(self::BOARD_LIMIT)
            ->pluck('id')->map(fn ($i) => (string) $i)->all();
    }

    /**
     * The board's count for one handover. The threshold is the scaling consent of the operator
     * board: one operator decides alone, two decide together, three or more need two thirds
     * (ConstitutionalValidator::supermajority).
     *
     * @return array{size: int, required: int, yes: int, no: int}
     */
    public function boardTally(string $id): array
    {
        $board = $this->boardIds();
        $n = count($board);
        $votes = DB::table(self::BOARD_TABLE)->where('handover_id', $id)->whereIn('user_id', $board)->pluck('value')->all();

        return [
            'size' => $n,
            'required' => $n > 0 ? ConstitutionalValidator::supermajority($n) : 0,
            'yes' => count(array_filter($votes, fn ($v) => $v === 'yes')),
            'no' => count(array_filter($votes, fn ($v) => $v === 'no')),
        ];
    }

    // ── Rows, links and names ─────────────────────────────────────────────────────────────────

    public function row(string $id): ?object
    {
        return $this->ready() && Str::isUuid($id) ? DB::table(self::TABLE)->where('id', $id)->first() : null;
    }

    public function holderRow(string $id): ?object
    {
        $row = $this->row($id);

        return $row !== null && $row->side === 'holder' ? $row : null;
    }

    /** The approved community link between this node and another node that lets it be a member node, or null. */
    public function linkWith(string $serverId): ?object
    {
        if (! Str::isUuid($serverId) || ! $this->links->ready()) {
            return null;
        }
        foreach (DB::table('peer_links')->where('peer_server_id', $serverId)->where('kind', 'community')->where('status', 'active')
            ->orderBy('created_at')->limit(10)->get(['id']) as $link) {
            if ($this->links->allows((string) $link->id, self::LINK_SCOPE)) {
                return $link;
            }
        }

        return null;
    }

    /** One place by id, with the columns this lane reads. */
    public function place(string $jurisdictionId): ?object
    {
        if (! Str::isUuid($jurisdictionId)) {
            return null;
        }

        return DB::table('jurisdictions')->where('id', $jurisdictionId)->whereNull('deleted_at')
            ->first(['id', 'name', 'slug', 'parent_id', 'authoritative_server_id']);
    }

    /** Who holds the place, as this node's copy of the place says. */
    public function holderOf(object $place): array
    {
        $server = $place->authoritative_server_id !== null ? (string) $place->authoritative_server_id : null;
        if ($server === null) {
            return ['here' => true, 'name' => $this->thisNodeName(), 'server_id' => null];
        }
        try {
            $peer = DB::table('federation_peers')->where('server_id', $server)->first(['name', 'url']);
        } catch (\Throwable) {
            $peer = null;
        }

        return ['here' => false, 'name' => $peer !== null ? (string) ($peer->name ?: $peer->url ?: $server) : $server, 'server_id' => $server];
    }

    public function thisNodeName(): string
    {
        try {
            $name = DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name');
        } catch (\Throwable) {
            $name = null;
        }

        return trim((string) $name) !== '' ? (string) $name : 'This node';
    }

    public static function nameOf(FederationPeer $peer): string
    {
        return mb_substr((string) ($peer->name ?: $peer->url ?: $peer->server_id), 0, 160);
    }

    /** Ends a holder row with a reason, and owes the other node a message. */
    public function end(string $id, string $status, string $reason, ?string $owed, ?string $decidedBy = null): void
    {
        $row = $this->row($id);
        if ($row === null) {
            return;
        }
        DB::table(self::TABLE)->where('id', $id)->update([
            'status' => $status, 'reason' => mb_substr($reason, 0, 500), 'owed' => $owed, 'sealed' => null,
            'decided_by' => $decidedBy ?? $row->decided_by, 'decided_at' => $row->decided_at ?? now(), 'ended_at' => now(), 'updated_at' => now(),
        ]);
        $title = match ($status) {
            'refused' => __('Write authority handover refused'),
            'failed' => __('Write authority handover failed'),
            default => __('Write authority handover ended'),
        };
        $this->publish((string) $row->jurisdiction_id, $id, $title, __('The handover of :place to :node did not happen. :reason', ['place' => $row->place_name, 'node' => $row->peer_name, 'reason' => $reason]));
        if ($owed !== null) {
            DB::afterCommit(fn () => app(HandoverWire::class)->deliver($id));
        }
    }

    /** Publishes one public record of the place. A record that cannot be written never stops the handover. */
    public function publish(string $jurisdictionId, string $handoverId, string $title, string $body, string $kind = 'other'): void
    {
        try {
            $this->records->publish(kind: $kind, title: $title, body: $body, attrs: [
                'jurisdiction_id' => $jurisdictionId, 'subject_type' => self::TABLE, 'subject_id' => $handoverId,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function federationOn(): bool
    {
        try {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
                return false;
            }

            return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The newest sequence number of this node's audit chain, the checkpoint the manifest names. */
    private function headSeq(): int
    {
        try {
            return (int) DB::table('audit_log')->max('seq');
        } catch (\Throwable) {
            return 0;
        }
    }

    // ── What the pages show ───────────────────────────────────────────────────────────────────

    /**
     * The handover view of one place: who holds it, whether it is moving, the recent requests in
     * both directions, and what the viewer may do. Every read is bounded.
     */
    public function placeView(object $place, ?User $viewer, bool $operator): array
    {
        $id = (string) $place->id;
        $legislature = $this->seatedLegislature($id);
        $out = [
            'ready' => $this->ready(),
            'place' => ['id' => $id, 'name' => (string) $place->name, 'slug' => (string) ($place->slug ?? '')],
            'holder' => $this->holderOf($place),
            'moving' => null,
            'decider' => $legislature !== null ? 'legislature' : 'board',
            'legislature' => $legislature !== null ? ['id' => (string) $legislature->id] : null,
            'handovers' => [],
            'can' => ['ask' => false],
            'links' => [],
        ];
        if (! $out['ready']) {
            return $out;
        }
        $member = $legislature !== null && $viewer !== null
            && LegislatureMember::query()->where('legislature_id', $legislature->id)->where('user_id', (string) $viewer->getKey())
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists();
        $board = $legislature === null && $operator && $viewer !== null && in_array((string) $viewer->getKey(), $this->boardIds(), true);

        $rows = DB::table(self::TABLE)->where('jurisdiction_id', $id)->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        foreach ($rows as $r) {
            if ($r->side === 'holder' && $r->status === 'sending') {
                $out['moving'] = ['to' => $r->peer_name, 'handover_id' => (string) $r->id];
            }
            $voted = $board && DB::table(self::BOARD_TABLE)->where('handover_id', $r->id)->where('user_id', (string) $viewer->getKey())->exists();
            $proposalOpen = $r->proposal_id !== null && Schema::hasTable('chamber_vote_proposals')
                && DB::table('chamber_vote_proposals')->where('id', $r->proposal_id)->where('status', 'open')->exists();
            $deciding = $r->side === 'holder' && $r->status === 'deciding';
            $out['handovers'][] = $this->line($r) + [
                'board' => $r->side === 'holder' && ($r->decided_by === 'board' || ($deciding && $legislature === null)) ? $this->boardTally((string) $r->id) : null,
                'vote_open' => $proposalOpen,
                'can_vote' => $deciding && $member && ! $proposalOpen,
                'can_board' => $deciding && $board && ! $voted,
                'can_undo' => $operator && $r->side === 'holder' && in_array($r->status, self::OPEN_HOLDER, true),
                'can_complete' => $operator && $r->owed !== null,
            ];
        }
        if ($operator) {
            $out['links'] = $this->linkedNodes();
            $out['can']['ask'] = $out['links'] !== [];
        }

        return $out;
    }

    /** One row as the pages show it. */
    private function line(object $r): array
    {
        return [
            'id' => (string) $r->id, 'side' => (string) $r->side, 'status' => (string) $r->status,
            'place_name' => (string) $r->place_name, 'jurisdiction_id' => (string) $r->jurisdiction_id,
            'node' => $r->peer_name, 'reasons' => (string) $r->reasons, 'reason' => $r->reason,
            'decided_by' => $r->decided_by, 'legislature_id' => $r->legislature_id, 'vote_id' => $r->vote_id,
            'waiting' => $r->owed !== null, 'election_count' => (int) $r->election_count,
            'asked_at' => $r->created_at, 'decided_at' => $r->decided_at, 'confirmed_at' => $r->confirmed_at, 'ended_at' => $r->ended_at,
        ];
    }

    /** The linked community nodes the operator can ask: at most 50, each with its row id and name. */
    public function linkedNodes(): array
    {
        if (! $this->links->ready()) {
            return [];
        }
        $servers = DB::table('peer_links')->where('kind', 'community')->where('status', 'active')->whereNotNull('peer_server_id')
            ->orderBy('created_at')->limit(50)->pluck('peer_server_id')->map(fn ($s) => (string) $s)->unique()->values()->all();
        if ($servers === []) {
            return [];
        }
        $out = [];
        foreach (FederationPeer::query()->whereIn('server_id', $servers)->get() as $peer) {
            if ($peer->isTrusted() && $this->linkWith((string) $peer->server_id) !== null) {
                $out[] = ['peer_id' => (string) $peer->id, 'name' => self::nameOf($peer)];
            }
        }

        return $out;
    }

    /**
     * The places this node handed to other nodes or took from them, for the mesh page: at most
     * 50 rows, newest first, each with the place's holder as this node's copy says.
     */
    public function meshView(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table(self::TABLE)
            ->where(fn ($q) => $q->where(fn ($h) => $h->where('side', 'holder')->whereIn('status', ['sending', 'confirmed']))
                ->orWhere(fn ($s) => $s->where('side', 'seeker')->where('status', 'held')))
            ->orderByDesc('updated_at')->limit(50)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $places = DB::table('jurisdictions')->whereIn('id', $rows->pluck('jurisdiction_id')->unique()->values()->all())
            ->get(['id', 'name', 'slug', 'authoritative_server_id'])->keyBy(fn ($p) => (string) $p->id);
        $out = [];
        foreach ($rows as $r) {
            $place = $places[(string) $r->jurisdiction_id] ?? null;
            $out[] = $this->line($r) + [
                'slug' => $place?->slug,
                'holder' => $place !== null ? $this->holderOf($place) : null,
            ];
        }

        return $out;
    }
}
