<?php

namespace App\Services\Federation\Handover;

use App\Models\FederationPeer;
use App\Models\PartitionExport;
use App\Services\Federation\AuthorityFlipService;
use App\Services\Federation\BallotRewrapFailed;
use App\Services\Federation\Copy\MeshCopy;
use App\Services\Federation\Copy\MeshCopyRestore;
use App\Services\Federation\Copy\MeshCopyStore;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\OperationalBundleService;
use App\Services\Federation\PartitionExportService;
use App\Services\Mesh\PeerRefusals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane authority-handover (W-0690): the messages of a handover between two nodes, both sides.
 *
 * One signed route takes every message (POST /api/federation/authority-handover, pinned peers
 * only). The sender is the node the signature names, never a value in the body. Four types:
 *
 *   request   seeker to holder. Names one place and the reasons. Opens a decision on the holder.
 *   answer    holder to seeker. The decision failed, with the reason.
 *   transfer  holder to seeker. The signed place manifest and the election keys sealed to the
 *             seeker. The seeker re-wraps the keys through the existing fail-closed re-wrap,
 *             then takes the place through the existing flip, and answers "held" or "failed".
 *   return    holder to the node that gave the place. The community link between the two nodes
 *             ends (operator ruling 2026-12-19, rubric end-box-link). It carries what a transfer
 *             carries. The receiver takes it with no request of its own: it must hold the
 *             record that it handed this place to the sender. It is taken also after the link
 *             ended, because it gives the receiver back what the receiver gave.
 *   cancel    holder to seeker. The operator of the holder undid the handover before it was
 *             confirmed. A seeker that already took the place gives it back (the flip revert).
 *
 * Every message is safe to receive twice: a second copy gets the same answer and changes
 * nothing. A request and a transfer need an approved community link between the two nodes that
 * lets the sender be a member node. A cancel and a refusal move nothing to the sender, so they
 * are taken also after the link ended. Each refused message is recorded where the mesh health
 * page reads it (PeerRefusals). The request rate is bounded by the route throttle, the body size
 * by the peer channel, and the open requests per node by AuthorityHandovers::OPEN_PER_PEER.
 */
class HandoverWire
{
    public const WIRE_PATH = '/api/federation/authority-handover';

    /** Answers that end a delivery: the other node will never take this message. */
    private const FINAL_STATES = ['no_link', 'not_found', 'invalid', 'conflict'];

    /** Nodes that did not answer during this process. They are not tried again in it. */
    private array $unreachable = [];

    public function __construct(
        private readonly AuthorityHandovers $handovers,
        private readonly FederationClient $client,
        private readonly AuthorityFlipService $flips,
        private readonly OperationalBundleService $bundles,
        private readonly PartitionExportService $partition,
    ) {}

    // ── Receiving ─────────────────────────────────────────────────────────────────────────────

    /**
     * Takes one message from a trusted node. The signature is already checked.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        $server = (string) $peer->server_id;
        if (! $this->handovers->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'wire_id', 'jurisdiction_id', 'reasons', 'requester_name', 'reason', 'signature', 'sealed', 'state', 'copy_through'] as $field) {
            if (isset($body[$field]) && ! is_scalar($body[$field])) {
                return $this->refused($server, 'bad_shape', "field $field", 422, 'invalid');
            }
        }
        if (isset($body['manifest']) && ! is_array($body['manifest'])) {
            return $this->refused($server, 'bad_shape', 'field manifest', 422, 'invalid');
        }
        $wire = (string) ($body['wire_id'] ?? '');
        if (! Str::isUuid($wire) || ! Str::isUuid($server)) {
            return $this->refused($server, 'bad_shape', 'wire_id', 422, 'invalid');
        }

        return match ((string) ($body['type'] ?? '')) {
            'request' => $this->takeRequest($peer, $server, $wire, $body),
            'answer' => $this->takeAnswer($server, $wire, $body),
            'transfer' => $this->takeTransfer($peer, $server, $wire, $body),
            'return' => $this->takeReturn($peer, $server, $wire, $body),
            'cancel' => $this->takeCancel($server, $wire),
            default => $this->refused($server, 'bad_shape', 'type', 422, 'invalid'),
        };
    }

    /** Holder: a node asks this node for write authority over one place. */
    private function takeRequest(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $known = $this->rowBy('holder', $server, $wire);
        if ($known !== null) {
            return [200, $this->requestAnswer($known)];
        }
        $jid = (string) ($body['jurisdiction_id'] ?? '');
        $reasons = mb_substr(trim((string) ($body['reasons'] ?? '')), 0, 1000);
        if (! Str::isUuid($jid) || $reasons === '') {
            return $this->refused($server, 'bad_shape', 'jurisdiction_id or reasons', 422, 'invalid');
        }
        $link = $this->handovers->linkWith($server);
        if ($link === null) {
            return $this->refused($server, 'refused_entry', 'no approved community link', 403, 'no_link');
        }
        $place = $this->handovers->place($jid);
        if ($place === null) {
            return $this->refused($server, 'refused_entry', 'unknown place', 404, 'not_found');
        }
        $open = DB::table(AuthorityHandovers::TABLE)->where('side', 'holder')->where('peer_server_id', $server)
            ->whereIn('status', AuthorityHandovers::OPEN_HOLDER)->count();
        if ($open >= AuthorityHandovers::OPEN_PER_PEER) {
            return [429, ['state' => 'busy']];
        }

        // A request this node cannot take now is still kept, refused, so both nodes show the reason.
        $reason = $this->handovers->holderRefusal($jid);
        if ($reason === null && DB::table(AuthorityHandovers::TABLE)->where('side', 'holder')->where('jurisdiction_id', $jid)
            ->whereIn('status', AuthorityHandovers::OPEN_HOLDER)->exists()) {
            $reason = __('Another request for this place is being decided. Ask again when it has ended.');
        }
        $id = (string) Str::uuid();
        try {
            DB::table(AuthorityHandovers::TABLE)->insert([
                'id' => $id, 'wire_id' => $wire, 'side' => 'holder', 'jurisdiction_id' => (string) $place->id,
                'place_name' => mb_substr((string) $place->name, 0, 160), 'peer_server_id' => $server, 'peer_name' => AuthorityHandovers::nameOf($peer),
                'link_id' => (string) $link->id, 'reasons' => $reasons, 'status' => $reason === null ? 'deciding' : 'refused',
                'decided_by' => $this->handovers->seatedLegislature((string) $place->id) !== null ? 'legislature' : 'board',
                'reason' => $reason, 'requested_by_name' => mb_substr(trim((string) ($body['requester_name'] ?? '')), 0, 160) ?: null,
                'decided_at' => $reason === null ? null : now(), 'ended_at' => $reason === null ? null : now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            // The same request arrived twice at the same moment. One row stands.
            $known = $this->rowBy('holder', $server, $wire);

            return $known !== null ? [200, $this->requestAnswer($known)] : [409, ['state' => 'conflict']];
        }
        $this->handovers->publish((string) $place->id, $id, __('Request for write authority received'),
            __(':node asked for write authority over :place. Reasons: :reasons', ['node' => AuthorityHandovers::nameOf($peer), 'place' => $place->name, 'reasons' => $reasons]));
        if ($reason !== null) {
            $this->handovers->publish((string) $place->id, $id, __('Write authority handover refused'), $reason);
        }

        return [200, $this->requestAnswer($this->rowBy('holder', $server, $wire))];
    }

    /** The answer to a request, read from the holder row: the same every time it is asked. */
    private function requestAnswer(?object $row): array
    {
        if ($row === null) {
            return ['state' => 'not_found'];
        }

        return in_array($row->status, ['refused', 'failed', 'undone'], true)
            ? ['state' => 'refused', 'reason' => (string) $row->reason]
            : ['state' => 'deciding'];
    }

    /** Seeker: the holder refused the request. */
    private function takeAnswer(string $server, string $wire, array $body): array
    {
        $row = $this->rowBy('seeker', $server, $wire);
        if ($row === null) {
            return $this->refused($server, 'refused_entry', 'answer for an unknown request', 404, 'not_found');
        }
        if ((string) ($body['state'] ?? '') !== 'refused') {
            return $this->refused($server, 'bad_shape', 'state', 422, 'invalid');
        }
        if ($row->status === 'refused') {
            return [200, ['state' => 'refused']];
        }
        if (! in_array($row->status, AuthorityHandovers::OPEN_SEEKER, true)) {
            return [409, ['state' => 'conflict']];
        }
        $reason = mb_substr(trim((string) ($body['reason'] ?? '')), 0, 400);
        DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->whereIn('status', AuthorityHandovers::OPEN_SEEKER)->update([
            'status' => 'refused', 'reason' => __(':node did not hand the place over. :reason', ['node' => $row->peer_name, 'reason' => $reason]),
            'owed' => null, 'decided_at' => now(), 'ended_at' => now(), 'updated_at' => now(),
        ]);

        return [200, ['state' => 'refused']];
    }

    /**
     * Seeker: the holder sends the place. The keys are re-wrapped first, fail closed; only then
     * does this node take the place through the existing flip. Nothing is taken on a failure.
     */
    private function takeTransfer(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $row = $this->rowBy('seeker', $server, $wire);
        if ($row === null) {
            return $this->refused($server, 'refused_entry', 'transfer for an unknown request', 404, 'not_found');
        }
        if ($row->status === 'held') {
            return [200, ['state' => 'held']];
        }
        if ($row->status === 'failed') {
            return [422, ['state' => 'failed', 'reason' => (string) $row->reason]];
        }
        if (! in_array($row->status, AuthorityHandovers::OPEN_SEEKER, true)) {
            return [409, ['state' => 'conflict']];
        }
        if ($this->handovers->linkWith($server) === null) {
            return $this->refused($server, 'refused_entry', 'no approved community link', 403, 'no_link');
        }

        return $this->intake($peer, $server, $row, $body, null);
    }

    /**
     * The node that gave a place takes it back. The link between the two nodes ends, so the
     * sender returns the place. There is no request row: this node made none. The binding check
     * is this node's own record that it handed this place to the sender and the sender confirmed.
     */
    private function takeReturn(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $row = $this->rowBy('seeker', $server, $wire);
        $jid = (string) ($body['jurisdiction_id'] ?? '');
        if ($row === null) {
            if (! Str::isUuid($jid)) {
                return $this->refused($server, 'bad_shape', 'jurisdiction_id', 422, 'invalid');
            }
            $gave = $this->gaveTo($server, $jid);
            $place = $this->handovers->place($jid);
            if ($gave === null || $place === null) {
                return $this->refused($server, 'refused_entry', 'return of a place this node did not hand to that node', 404, 'not_found');
            }
            try {
                DB::table(AuthorityHandovers::TABLE)->insert([
                    'id' => (string) Str::uuid(), 'wire_id' => $wire, 'side' => 'seeker', 'jurisdiction_id' => (string) $place->id,
                    'place_name' => mb_substr((string) $place->name, 0, 160), 'peer_server_id' => $server, 'peer_name' => AuthorityHandovers::nameOf($peer),
                    'link_id' => $gave->link_id, 'reasons' => __('The link with the other node ended. The place returns to this node, which gave it.'),
                    'status' => 'deciding', 'decided_by' => 'return', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (\Throwable) {
                // The same message arrived twice at once. The row of the first copy is read next.
            }
            $row = $this->rowBy('seeker', $server, $wire);
            if ($row === null) {
                return [503, ['state' => 'not_ready']];
            }
        }
        if ($row->status === 'held') {
            return [200, ['state' => 'held']];
        }
        if ($row->status === 'failed') {
            return [422, ['state' => 'failed', 'reason' => (string) $row->reason]];
        }
        if (! in_array($row->status, AuthorityHandovers::OPEN_SEEKER, true)) {
            return [409, ['state' => 'conflict']];
        }

        return $this->intake($peer, $server, $row, $body, $this->gaveTo($server, (string) $row->jurisdiction_id));
    }

    /** This node's record that it handed a place to a node and that node confirmed it, or null. */
    private function gaveTo(string $server, string $jurisdictionId): ?object
    {
        return DB::table(AuthorityHandovers::TABLE)->where('side', 'holder')->where('status', 'confirmed')
            ->where('peer_server_id', $server)->where('jurisdiction_id', $jurisdictionId)->orderByDesc('confirmed_at')->first();
    }

    /**
     * Takes a place from its signed manifest and its sealed keys: the checks first, then the
     * copied rows, the keys and the existing flip in one transaction, fail closed (work row
     * W-1066). `$gave` is set for a return: this node's own earlier handover of
     * the place, which is closed as returned.
     */
    private function intake(FederationPeer $peer, string $server, object $row, array $body, ?object $gave): array
    {
        $manifest = is_array($body['manifest'] ?? null) ? $body['manifest'] : [];
        $signature = (string) ($body['signature'] ?? '');
        $sealed = (string) ($body['sealed'] ?? '');
        if ((string) ($manifest['root_jurisdiction_id'] ?? '') !== (string) $row->jurisdiction_id || $signature === '' || $sealed === '') {
            return $this->refused($server, 'bad_shape', 'manifest, signature or sealed keys', 422, 'invalid');
        }
        if ($peer->public_key === null
            || ! InstanceIdentityService::verify((string) $peer->public_key, $this->partition->signingPayload($manifest), $signature)) {
            return $this->refused($server, 'refused_entry', 'place manifest signature does not match', 422, 'invalid');
        }
        // The manifest may name only the asked place and the places inside it in this node's copy.
        // The flip and its revert set the holder of every listed place, so a place outside the
        // asked one is refused before any key is opened.
        if (! $this->insideAskedPlace((string) $row->jurisdiction_id, $manifest['descendant_ids'] ?? null)) {
            return $this->refused($server, 'refused_entry', 'place manifest names places outside the asked place', 422, 'invalid');
        }

        // Work row W-1066. CHECK FIRST: what can be proven without a write is proven before a row
        // is opened. The copy must reach the mark the sender names (a copy that does not is not
        // complete: nothing is taken and the sender sends the rest first), and the sealed keys
        // must open with this node's key and name this place.
        $copied = false;
        if (isset($body['copy_through']) && is_numeric($body['copy_through'])) {
            $store = app(MeshCopyStore::class);
            if ($store->ready()) {
                if ($store->holds($server)['through_seq'] < (int) $body['copy_through']) {
                    return [409, ['state' => 'behind']];
                }
                $copied = true;
            }
        }
        $bundle = $this->bundles->read($sealed);
        if ($bundle === null || ($bundle['root'] !== null && strtolower($bundle['root']) !== strtolower((string) $row->jurisdiction_id))) {
            return $this->seekerFailed($row, __('This node could not open the sealed election keys, so nothing was taken.'));
        }

        // OPEN AFTER, IN BOUNDED PARTS (work row W-1082). The rows the other node copied here are
        // opened (work rows W-0996 and W-0997: the place arrives with every record and every
        // ballot, also during an election). One message opens rows for a bounded time, in
        // committed chunks, and answers "opening" with the progress. The other node sends the
        // message again and this node continues where it stopped. Every written row has its undo
        // row. When every row is open, the keys are proven against the ballots and the place is
        // taken in one last transaction. That transaction holds the keys and the flip only, not
        // the rows. The proof of a key needs the ballots in this node's own tables, so it cannot
        // come before the open. When a key is refused or a step fails, the last transaction is
        // undone and the undo rows take back every opened row and close every row of the copy
        // in the store again, as it was before the first message (work row W-1066).
        $restore = $copied ? app(MeshCopyRestore::class) : null;
        $stage = 'rows';
        try {
            if ($restore !== null) {
                if (($row->intake_started_at ?? null) === null) {
                    // Rows left aside when another place of the same node was opened are looked at again, once.
                    $restore->lookAgain($server);
                    DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update(['intake_started_at' => now(), 'updated_at' => now()]);
                }
                $part = $restore->applyPart($server, (string) $row->jurisdiction_id, (string) $row->id, $this->partSeconds());
                $opened = (int) ($row->intake_opened ?? 0) + $part['applied'];
                DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update(['intake_opened' => $opened, 'intake_left' => $part['left'], 'updated_at' => now()]);
                if (! $part['done']) {
                    DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update([
                        'reason' => mb_substr(__('This node is opening the records of :place: :done opened, :left left. The place is taken when all are open.',
                            ['place' => $row->place_name, 'done' => $opened, 'left' => $part['left']]), 0, 500),
                    ]);

                    return [202, ['state' => 'opening', 'opened' => $opened, 'left' => $part['left']]];
                }
            }
            $export = DB::transaction(function () use ($restore, $server, $row, $sealed, $manifest, $signature, $peer, &$stage) {
                if ($restore !== null) {
                    // Every row is open. This run reads the election rows that wait for their key and takes the keys.
                    $last = $restore->applyFrom($server, (string) $row->jurisdiction_id, PHP_INT_MAX);
                    if ($last['key_failures'] > 0) {
                        $stage = 'copy_keys';
                        throw new \RuntimeException(__('An election key of the copy did not open the ballots of its election.'));
                    }
                }
                $stage = 'keys';
                $this->bundles->openAndApply($sealed, $server, null);
                $stage = 'flip';
                $export = $this->flips->importFlip($manifest, $signature, $peer);
                DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update([
                    'status' => 'held', 'reason' => null, 'owed' => null, 'partition_export_id' => (string) $export->id,
                    'decided_at' => $row->decided_at ?? now(), 'confirmed_at' => now(), 'updated_at' => now(),
                ]);

                return $export;
            });
            $restore?->forgetUndo((string) $row->id);
        } catch (\Throwable $e) {
            // The last transaction is undone. The undo rows take back what the parts opened:
            // no opened row and no key stays on this node.
            try {
                $restore?->undo((string) $row->id, $server);
            } catch (\Throwable $undo) {
                report($undo); // resend() continues the undo from where it stopped
            }
            if ($e instanceof BallotRewrapFailed && $stage === 'keys') {
                $this->bundles->noteRefused($sealed);
            } elseif ($stage !== 'copy_keys') {
                report($e);
            }

            return $this->seekerFailed($row, match (true) {
                $stage === 'rows' => __('This node could not open the records of the place that :node copied, so nothing was taken.', ['node' => $row->peer_name]),
                $stage === 'copy_keys', $e instanceof BallotRewrapFailed => __('This node could not take the election keys. The counted results of an election did not come out the same with the re-wrapped key, so nothing was taken.'),
                $stage === 'keys' => __('This node could not open the sealed election keys, so nothing was taken.'),
                default => __('This node could not take the place from the signed manifest, so nothing was taken.'),
            });
        }
        if ($gave !== null) {
            DB::table(AuthorityHandovers::TABLE)->where('id', $gave->id)->where('status', 'confirmed')
                ->update(['status' => 'returned', 'reason' => __('The link with :node ended. :node handed the place back.', ['node' => $row->peer_name]), 'updated_at' => now()]);
            $this->handovers->publish((string) $row->jurisdiction_id, (string) $row->id, __('Write authority returned'),
                __('The link with :node ended. :node handed :place back. This node holds write authority over :place again.', ['place' => $row->place_name, 'node' => $row->peer_name]), 'act');

            return [200, ['state' => 'held']];
        }
        $this->handovers->publish((string) $row->jurisdiction_id, (string) $row->id, __('Write authority taken'),
            __('This node now holds write authority over :place. :node handed it over after its decision.', ['place' => $row->place_name, 'node' => $row->peer_name]), 'act');

        return [200, ['state' => 'held']];
    }

    /**
     * Work row W-1082: the seconds one message may spend on opening rows. From the time limit of
     * the request (three tenths, between 2 and 20 seconds); cga.handover.intake_seconds sets it.
     */
    private function partSeconds(): float
    {
        $set = config('cga.handover.intake_seconds');
        if (is_numeric($set) && (float) $set >= 0) {
            return (float) $set;
        }
        $limit = (int) ini_get('max_execution_time');

        return $limit > 0 ? max(2.0, min(20.0, $limit * 0.3)) : 20.0;
    }

    private function seekerFailed(object $row, string $reason): array
    {
        DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update([
            'status' => 'failed', 'reason' => mb_substr($reason, 0, 500), 'owed' => null, 'ended_at' => now(), 'updated_at' => now(),
        ]);
        $this->handovers->publish((string) $row->jurisdiction_id, (string) $row->id, __('Write authority handover failed'), $reason);

        return [422, ['state' => 'failed', 'reason' => $reason]];
    }

    /** Seeker: the holder undid the handover. A place this node already took goes back. */
    private function takeCancel(string $server, string $wire): array
    {
        $row = $this->rowBy('seeker', $server, $wire);
        if ($row === null) {
            return $this->refused($server, 'refused_entry', 'cancel for an unknown request', 404, 'not_found');
        }
        if ($row->status === 'undone') {
            return [200, ['state' => 'undone']];
        }
        if ($row->status === 'held' && $row->partition_export_id !== null) {
            $export = PartitionExport::query()->find((string) $row->partition_export_id);
            if ($export !== null && $export->status !== PartitionExport::STATUS_REVERTED) {
                $this->flips->revert($export);
            }
        }
        // Work row W-1082: rows this node opened in parts before the cancel are taken back.
        $restore = app(MeshCopyRestore::class);
        if ($restore->undoReady() && $restore->hasUndo((string) $row->id)) {
            $restore->undo((string) $row->id, $server);
        }
        DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update([
            'status' => 'undone', 'reason' => __(':node undid the handover before it was confirmed. It keeps write authority over the place.', ['node' => $row->peer_name]),
            'owed' => null, 'ended_at' => now(), 'updated_at' => now(),
        ]);
        $this->handovers->publish((string) $row->jurisdiction_id, (string) $row->id, __('Write authority handover undone'),
            __(':node undid the handover of :place.', ['node' => $row->peer_name, 'place' => $row->place_name]));

        return [200, ['state' => 'undone']];
    }

    // ── Sending ───────────────────────────────────────────────────────────────────────────────

    /** Sends every message another node has not received yet. The mesh health Retry and the command call this. */
    public function resend(int $limit = 50, ?string $serverId = null): int
    {
        if (! $this->handovers->ready()) {
            return 0;
        }
        $this->unreachable = [];
        // Work row W-1082: an undo of a refused intake that a stop cut short continues here.
        $restore = app(MeshCopyRestore::class);
        if ($restore->undoReady()) {
            foreach ($restore->undoLeft() as $left) {
                $restore->undo((string) $left->id, (string) $left->peer_server_id);
            }
        }
        // A place this node still holds from a node whose link ended starts its way back here.
        $sent = $this->handovers->returnDue($serverId);
        // Work row W-0998: a link whose return the other node did not confirm for the wait of the mesh ends now.
        $this->handovers->endOverdue(null, $serverId);
        $ids = DB::table(AuthorityHandovers::TABLE)->whereNotNull('owed')
            ->when($serverId !== null, fn ($q) => $q->where('peer_server_id', $serverId))
            ->orderBy('updated_at')->limit(max(1, min($limit, 200)))->pluck('id');
        foreach ($ids as $id) {
            $sent += $this->deliver((string) $id) ? 1 : 0;
        }

        return $sent;
    }

    /** Delivers the message one row owes. True when the other node took it. */
    public function deliver(string $id): bool
    {
        $row = $this->handovers->row($id);
        if ($row === null || $row->owed === null) {
            return false;
        }
        $payload = match ($row->side.'/'.$row->owed) {
            'seeker/request' => ['type' => 'request', 'wire_id' => $row->wire_id, 'jurisdiction_id' => $row->jurisdiction_id,
                'reasons' => $row->reasons, 'requester_name' => (string) ($row->requested_by_name ?? '')],
            'holder/answer' => ['type' => 'answer', 'wire_id' => $row->wire_id, 'state' => 'refused', 'reason' => (string) $row->reason],
            'holder/transfer' => $row->status === 'sending'
                ? ['type' => 'transfer', 'wire_id' => $row->wire_id, 'jurisdiction_id' => $row->jurisdiction_id,
                    'manifest' => json_decode((string) $row->manifest, true), 'signature' => (string) $row->manifest_signature, 'sealed' => (string) $row->sealed]
                : null,
            'holder/return' => $row->status === 'sending'
                ? ['type' => 'return', 'wire_id' => $row->wire_id, 'jurisdiction_id' => $row->jurisdiction_id,
                    'manifest' => json_decode((string) $row->manifest, true), 'signature' => (string) $row->manifest_signature, 'sealed' => (string) $row->sealed]
                : null,
            'holder/cancel' => ['type' => 'cancel', 'wire_id' => $row->wire_id],
            default => null,
        };
        if ($payload === null) {
            DB::table(AuthorityHandovers::TABLE)->where('id', $id)->update(['owed' => null, 'updated_at' => now()]);

            return false;
        }
        DB::table(AuthorityHandovers::TABLE)->where('id', $id)->update(['attempts' => (int) $row->attempts + 1, 'updated_at' => now()]);
        if (in_array($payload['type'], ['transfer', 'return'], true)) {
            // Work rows W-0996 and W-0997: everything written for the place goes first, the open
            // hour of the ballots included. The place moves only when the other node has it all.
            $copy = $this->flushCopy((string) $row->peer_server_id);
            if ($copy === null) {
                return false;
            }
            $payload += $copy;
        }
        $answer = $this->tell((string) $row->peer_server_id, $payload);
        if ($answer === null) {
            return false;
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        $ok = $status >= 200 && $status < 300;

        return match ($row->owed) {
            'request' => $this->afterRequest($row, $ok, $state, $body),
            'transfer', 'return' => $this->afterTransfer($row, $ok, $state, $body),
            default => $this->afterNotice($row, $ok, $state),
        };
    }

    private function afterRequest(object $row, bool $ok, string $state, array $body): bool
    {
        if ($ok && $state === 'deciding') {
            DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->where('status', 'asked')->update(['status' => 'deciding', 'owed' => null, 'updated_at' => now()]);

            return true;
        }
        $reason = match (true) {
            $ok && $state === 'refused' => __(':node did not hand the place over. :reason', ['node' => $row->peer_name, 'reason' => mb_substr((string) ($body['reason'] ?? ''), 0, 400)]),
            $state === 'no_link' => __(':node has no approved community link with this node.', ['node' => $row->peer_name]),
            $state === 'not_found' => __(':node does not know this place.', ['node' => $row->peer_name]),
            in_array($state, ['invalid', 'conflict'], true) => __(':node did not take the request.', ['node' => $row->peer_name]),
            default => null,
        };
        if ($reason === null) {
            return false;
        }
        DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->whereIn('status', AuthorityHandovers::OPEN_SEEKER)->update([
            'status' => 'refused', 'reason' => mb_substr($reason, 0, 500), 'owed' => null, 'decided_at' => now(), 'ended_at' => now(), 'updated_at' => now(),
        ]);

        return true;
    }

    /** Holder: the seeker answered the transfer. Authority moves here only on "held". */
    private function afterTransfer(object $row, bool $ok, string $state, array $body): bool
    {
        if ($ok && $state === 'held') {
            $done = $this->confirm((string) $row->id);
            // A ballot is never refused, so one may have been cast here while the transfer was on
            // its way. It follows now, and the other node opens it at once.
            if ($done) {
                try {
                    if (MeshCopy::ready()) {
                        app(MeshCopy::class)->flushTo((string) $row->peer_server_id, true);
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return $done;
        }
        if ($state === 'behind') {
            return false; // the copy did not reach the other node yet; the next send flushes it again
        }
        if ($state === 'opening') {
            // Work row W-1082: the other node opens the records in bounded parts. The transfer
            // stays owed, and the next send lets the other node continue.
            DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->where('status', 'sending')->update([
                'reason' => mb_substr(__(':node is opening the records of :place: :done opened, :left left.',
                    ['node' => $row->peer_name, 'place' => $row->place_name, 'done' => (int) ($body['opened'] ?? 0), 'left' => (int) ($body['left'] ?? 0)]), 0, 500),
                'updated_at' => now(),
            ]);

            return false;
        }
        // The operator may have undone the handover while the transfer was out. That row keeps
        // its own state and the cancel it owes.
        if ($this->handovers->row((string) $row->id)?->status !== 'sending') {
            return false;
        }
        if ($state === 'failed') {
            $why = mb_substr(trim((string) ($body['reason'] ?? '')), 0, 300);
            $this->handovers->end((string) $row->id, 'failed', __(':node could not take the place. Nothing moved. :reason', ['node' => $row->peer_name, 'reason' => $why]), null);

            return true;
        }
        if (in_array($state, ['not_found', 'invalid', 'conflict'], true)) {
            $this->handovers->end((string) $row->id, 'failed', __(':node refused the transfer. Nothing moved.', ['node' => $row->peer_name]), null);

            return true;
        }
        if ($state === 'no_link') {
            DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update([
                'reason' => __('The link with :node has ended. The transfer waits. The operator can undo the handover.', ['node' => $row->peer_name]), 'updated_at' => now(),
            ]);
        }

        return false;
    }

    /**
     * Holder: the seeker holds the place and its keys. Only now does this node record the flip
     * to the seeker (the existing exportFlip) and end the transfer. A row that is no longer
     * sending (the operator undid it) is left as it is.
     */
    private function confirm(string $id): bool
    {
        try {
            return DB::transaction(function () use ($id): bool {
                $row = DB::table(AuthorityHandovers::TABLE)->where('id', $id)->lockForUpdate()->first();
                if ($row === null || $row->status !== 'sending') {
                    return false;
                }
                $peer = FederationPeer::query()->where('server_id', (string) $row->peer_server_id)->firstOrFail();
                $export = $this->flips->exportFlip((string) $row->jurisdiction_id, $peer);
                DB::table(AuthorityHandovers::TABLE)->where('id', $id)->update([
                    'status' => 'confirmed', 'owed' => null, 'sealed' => null, 'reason' => null, 'partition_export_id' => (string) $export->id,
                    'confirmed_at' => now(), 'ended_at' => now(), 'updated_at' => now(),
                ]);
                $this->handovers->publish((string) $row->jurisdiction_id, $id, __('Write authority handed over'),
                    __(':node confirmed that it holds :place and its election keys. Write authority over :place is now with :node.', ['node' => $row->peer_name, 'place' => $row->place_name]), 'act');
                if (in_array((string) $row->decided_by, AuthorityHandovers::RETURN_BY, true)) {
                    // The link end is told to the other node after this transaction commits.
                    DB::afterCommit(fn () => $this->handovers->afterReturnConfirmed($row));
                }

                return true;
            });
        } catch (\Throwable $e) {
            report($e);
            DB::table(AuthorityHandovers::TABLE)->where('id', $id)->where('status', 'sending')->update([
                'reason' => __('The other node confirmed, but this node could not record the handover yet. Send it again.'), 'updated_at' => now(),
            ]);

            return false;
        }
    }

    /**
     * Sends the copy of the community rows that still waits for a node, before a place moves to
     * it. Returns the mark the message names, an empty list when this box keeps no copy for that
     * node, or null when rows still wait (the node did not take them all).
     */
    private function flushCopy(string $serverId): ?array
    {
        try {
            if (! MeshCopy::ready()) {
                return [];
            }
            $copy = app(MeshCopy::class)->flushTo($serverId);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        if (! $copy['ready']) {
            return [];
        }

        return $copy['drained'] ? ['copy_through' => $copy['through']] : null;
    }

    private function afterNotice(object $row, bool $ok, string $state): bool
    {
        if ($ok || in_array($state, self::FINAL_STATES, true)) {
            DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->where('owed', $row->owed)->update(['owed' => null, 'updated_at' => now()]);

            return true;
        }

        return false;
    }

    /**
     * Posts one signed message to a trusted node. Returns the HTTP status and the answer, or null
     * when the node was not reached.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function tell(string $serverId, array $payload): ?array
    {
        if (isset($this->unreachable[$serverId])) {
            return null;
        }
        try {
            if (! $this->handovers->federationOn()) {
                return null;
            }
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                $this->unreachable[$serverId] = true;

                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $body = $response->json();

            return [$response->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            $this->unreachable[$serverId] = true;

            return null;
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────────────────────

    /**
     * True when every listed place is the asked place or a place inside it in this node's copy.
     * A listed id this node does not hold is ignored by the flip, so it passes. The ids must be
     * uuid strings and must include the asked place. The read of the outside ids is chunked.
     */
    private function insideAskedPlace(string $rootId, mixed $listed): bool
    {
        if (! is_array($listed) || $listed === []) {
            return false;
        }
        $ids = [];
        foreach ($listed as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                return false;
            }
            $ids[strtolower($id)] = true;
        }
        if (! isset($ids[strtolower($rootId)])) {
            return false;
        }
        $inside = [];
        foreach ($this->partition->descendants($rootId) as $id) {
            $inside[strtolower($id)] = true;
        }
        $outside = array_keys(array_diff_key($ids, $inside));
        foreach (array_chunk($outside, 1000) as $chunk) {
            if (DB::table('jurisdictions')->whereIn('id', $chunk)->exists()) {
                return false;
            }
        }

        return true;
    }

    private function rowBy(string $side, string $server, string $wire): ?object
    {
        return DB::table(AuthorityHandovers::TABLE)->where('side', $side)->where('wire_id', $wire)->where('peer_server_id', $server)->first();
    }

    /** Records one refused message where the mesh health page reads it, and builds the answer. */
    private function refused(string $server, string $reason, string $detail, int $status, string $state): array
    {
        PeerRefusals::record($server, $reason, ltrim(self::WIRE_PATH, '/'), $detail);

        return [$status, ['state' => $state]];
    }
}
