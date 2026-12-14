<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Services\Consent\ConsentLedger;
use App\Services\Links\JoinLinks;
use App\Services\Links\NodeConnect;
use App\Services\Node\RelayPlan;
use App\Services\Replication\ReplicationOwner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0619 - the mesh health page. It lists each node this node knows, with its state, the time of
 * the last contact in each direction, the last error in plain words, and the deliveries that wait
 * for it. Retry starts the resend that already exists for each queue, for one node or for all.
 *
 * Retry is an escape hatch. It is never refused because a delivery is marked as waiting, failed
 * or already being sent: it calls the same send steps the scheduler calls, without the
 * scheduler's lock. Each send step still checks the link and the trust of the other node.
 *
 * Anyone signed in reads the page. Only the node operator retries. The reads touch the small
 * table of known nodes and the owed rows of each queue. No read walks a large table.
 */
class MeshHealth
{
    /** The most known nodes the page lists. */
    private const LIST_LIMIT = 100;

    /** The most connect requests one retry sends again. */
    private const CONNECT_LIMIT = 50;

    public function __construct(private readonly WaitingDeliveries $waiting) {}

    public function view(bool $operator): array
    {
        $out = ['ready' => Schema::hasTable('federation_peers'), 'enabled' => $this->federationOn(), 'operator' => $operator,
            'contact_notes' => PeerContact::ready(), 'nodes' => [], 'waiting_total' => 0, 'refusals' => []];
        if (! $out['ready']) {
            return $out;
        }
        $waiting = $this->waiting->byNode();
        $nodes = [];
        $columns = ['id', 'server_id', 'name', 'url', 'status'];
        if ($out['contact_notes']) {
            $columns = array_merge($columns, ['last_answer_at', 'last_received_at', 'last_error', 'last_error_at']);
        }
        foreach (DB::table('federation_peers')->whereNull('deleted_at')->orderBy('name')->limit(self::LIST_LIMIT)->get($columns) as $p) {
            $server = (string) $p->server_id;
            $nodes[$server] = $this->shape($p, $waiting[$server] ?? [], $operator);
        }
        // A node with deliveries waiting that is not a known node yet: a connect request in progress.
        $unknown = array_values(array_diff(array_keys($waiting), array_keys($nodes)));
        $names = $this->waiting->connectNames($unknown);
        foreach ($unknown as $server) {
            $nodes[$server] = [
                'id' => null, 'server_id' => $server, 'name' => $names[$server]['name'] ?? $server, 'address' => $names[$server]['address'] ?? null,
                'state' => 'not_known_yet', 'health' => 'unknown', 'last_answer_at' => null, 'last_received_at' => null,
                'last_error' => null, 'last_error_at' => null, 'waiting' => $waiting[$server], 'waiting_count' => $this->sum($waiting[$server]),
                'can_retry' => $operator,
            ];
        }
        $out['nodes'] = array_values($nodes);
        // Lane node-block-receipts (W-0691): a blocked node shows who blocked it, when, why and the requests refused since.
        $out['nodes'] = app(PeerBlocks::class)->decorate($out['nodes'], $operator);
        $out['waiting_total'] = array_sum(array_column($out['nodes'], 'waiting_count'));
        // Lane sec-hostile-node (W-0658): the messages from other nodes that this node refused, newest first.
        $out['refusals'] = PeerRefusals::recent();
        // Lane authority-handover (W-0690): the places this node handed to other nodes or took from them, and those moving now.
        try {
            $out['places_held'] = app(\App\Services\Federation\Handover\AuthorityHandovers::class)->meshView();
        } catch (\Throwable $e) {
            report($e);
            $out['places_held'] = [];
        }

        return $out;
    }

    /**
     * Starts the existing resend of every queue, for one node or, with null, for all. Returns how
     * many deliveries the other nodes took, or null when the node is not found.
     */
    public function retry(?string $serverId): ?int
    {
        if ($serverId !== null && ! Str::isUuid($serverId)) {
            return null;
        }
        $delivered = 0;
        // Each queue is tried on its own. A fault in one never keeps the others from being sent.
        $delivered += $this->attempt(fn () => app(ConsentLedger::class)->deliverOwed($serverId));
        $delivered += $this->attempt(fn () => app(JoinLinks::class)->resend(200, $serverId));
        $delivered += $this->attempt(fn () => $this->retryConnect($serverId));
        if ($this->owes('node_relays', 'peer_server_id', 'end', $serverId)) {
            $delivered += $this->attempt(fn () => app(RelayPlan::class)->resend());
        }
        if ($this->owes('replication_copies', 'holder_server_id', 'revoke', $serverId)) {
            $delivered += $this->attempt(fn () => (int) (app(ReplicationOwner::class)->upkeep()['told'] ?? 0));
        }
        // Lane node-block-receipts (W-0695): answers owed to nodes whose filings were carried here.
        if (FilingAnswers::ready()) {
            $delivered += $this->attempt(fn () => app(FilingAnswers::class)->deliverOwed($serverId));
        }
        // Lane authority-handover (W-0690): a handover message another node has not received yet.
        $delivered += $this->attempt(fn () => app(\App\Services\Federation\Handover\HandoverWire::class)->resend(50, $serverId));

        return $delivered;
    }

    /** The known node with this row id, as its server id, or null. */
    public function serverOf(string $peerId): ?string
    {
        if (! Str::isUuid($peerId) || ! Schema::hasTable('federation_peers')) {
            return null;
        }
        $server = DB::table('federation_peers')->where('id', $peerId)->whereNull('deleted_at')->value('server_id');

        return $server !== null ? (string) $server : null;
    }

    /** True when a node that is not a known node yet has deliveries waiting under this server id. */
    public function waitsFor(string $serverId): bool
    {
        return Str::isUuid($serverId) && isset($this->waiting->byNode()[$serverId]);
    }

    private function shape(object $p, array $waiting, bool $operator): array
    {
        $answer = $p->last_answer_at ?? null;
        $error = $p->last_error_at ?? null;
        $answerAt = WaitingDeliveries::iso($answer);
        $errorAt = WaitingDeliveries::iso($error);

        return [
            'id' => (string) $p->id, 'server_id' => (string) $p->server_id, 'name' => (string) ($p->name ?: $p->url ?: $p->server_id),
            'address' => $p->url, 'state' => $this->stateOf((string) $p->status),
            'health' => $this->healthOf($answerAt, $errorAt),
            'last_answer_at' => $answerAt, 'last_received_at' => WaitingDeliveries::iso($p->last_received_at ?? null),
            'last_error' => $p->last_error ?? null, 'last_error_at' => $errorAt,
            'waiting' => $waiting, 'waiting_count' => $this->sum($waiting),
            'can_retry' => $operator,
        ];
    }

    /** The state of a known node in a word the page explains. */
    private function stateOf(string $status): string
    {
        return match ($status) {
            FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
            FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED => 'linked',
            FederationPeer::STATUS_DISCOVERED, FederationPeer::STATUS_HANDSHAKE => 'starting',
            FederationPeer::STATUS_MERGED => 'merged',
            FederationPeer::STATUS_DEPARTED => 'ended',
            default => 'unknown',
        };
    }

    /** "good" when the last answer is newer than the last error, "trouble" when the error is newer, "unknown" with neither. */
    private function healthOf(?string $answerAt, ?string $errorAt): string
    {
        if ($errorAt !== null && ($answerAt === null || strcmp($errorAt, $answerAt) > 0)) {
            return 'trouble';
        }

        return $answerAt !== null ? 'good' : 'unknown';
    }

    /** Sends again the connect requests that owe a message, through the connect service. */
    private function retryConnect(?string $serverId): int
    {
        if (! Schema::hasTable('node_connections')) {
            return 0;
        }
        $rows = DB::table('node_connections')->whereNotNull('owed')
            ->when($serverId !== null, fn ($q) => $q->where('peer_server_id', $serverId))
            ->orderBy('updated_at')->limit(self::CONNECT_LIMIT)->get(['id', 'peer_server_id']);
        $connect = app(NodeConnect::class);
        $sent = 0;
        $down = [];
        foreach ($rows as $row) {
            // A node that did not take a message in this run is not tried again in this run, so one
            // node that is switched off does not hold the request for a full wait per row.
            $to = (string) $row->peer_server_id;
            if (isset($down[$to])) {
                continue;
            }
            // The caller already checked that this person is the node operator.
            if ($connect->resend(true, (string) $row->id) === null) {
                $sent++;
            } else {
                $down[$to] = true;
            }
        }

        return $sent;
    }

    private function owes(string $table, string $serverColumn, string $owed, ?string $serverId): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, 'owed')
            && DB::table($table)->where('owed', $owed)->when($serverId !== null, fn ($q) => $q->where($serverColumn, $serverId))->exists();
    }

    private function attempt(callable $send): int
    {
        try {
            return (int) $send();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    private function sum(array $waiting): int
    {
        return array_sum(array_column($waiting, 'count'));
    }

    private function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }
}
