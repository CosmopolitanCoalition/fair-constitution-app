<?php

namespace App\Services\Federation\Copy;

use App\Jobs\Federation\MeshCopyApplyJob;
use App\Models\FederationPeer;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Mesh\PeerRefusals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0996: the receiving side of the copy of community records.
 *
 * A linked node sends the working rows of its communities in signed chunks (MeshCopy). This node
 * keeps the newest copy of each row in mesh_copy_rows. A private row arrives sealed to this node
 * and stays sealed in the store. Nothing is written into this node's own tables here. The rows
 * are opened only when this node takes the community: by a handover or a return
 * (HandoverWire::intake), or when the other node is gone (MeshCopyRestore::open).
 *
 * A chunk that arrives twice changes nothing: the store holds one row per sending node, table and
 * row id. Only the tables of the config are kept, so a node cannot make this node keep rows for
 * any other table.
 */
class MeshCopyStore
{
    public function ready(): bool
    {
        try {
            return Schema::hasTable('mesh_copy_rows') && Schema::hasTable('mesh_copy_sources');
        } catch (\Throwable) {
            return false;
        }
    }

    /** True when this node keeps a copy for that node: an approved community link, or a place that moves between the two. */
    public function accepts(string $serverId): bool
    {
        $handovers = app(AuthorityHandovers::class);
        if ($handovers->linkWith($serverId) !== null) {
            return true;
        }
        if (! $handovers->ready()) {
            return false;
        }

        return DB::table(AuthorityHandovers::TABLE)->where('peer_server_id', $serverId)
            ->where(fn ($q) => $q->where(fn ($h) => $h->where('side', 'holder')->where('status', 'confirmed'))
                ->orWhere(fn ($s) => $s->where('side', 'seeker')->whereIn('status', ['asked', 'deciding', 'held'])))
            ->exists();
    }

    /**
     * Takes one chunk from a trusted node. The signature is already checked.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        $server = (string) $peer->server_id;
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        if (($body['type'] ?? '') !== 'rows' || ! is_array($body['rows'] ?? null) || ! Str::isUuid($server)) {
            return $this->refused($server, 'bad_shape', 'type or rows', 422, 'invalid');
        }
        if (! $this->accepts($server)) {
            return $this->refused($server, 'refused_entry', 'no approved community link', 403, 'no_link');
        }
        $tables = (array) config('cga.mesh_copy.tables', []);
        $rowMax = 2 * max(1024, (int) config('cga.mesh_copy.row_max_bytes', 262144));
        $rows = [];
        $closed = []; // ballot copies under a batch key
        $seen = []; // the batches this message names
        $batches = MeshCopyBatches::ready();
        foreach ($body['rows'] as $r) {
            if (! is_array($r) || ! is_string($r['t'] ?? null) || ! isset($tables[$r['t']]) || ! is_string($r['k'] ?? null) || ! Str::isUuid($r['k'])
                || ! in_array($r['op'] ?? '', ['U', 'D'], true) || ! is_string($r['d'] ?? '') || strlen((string) ($r['d'] ?? '')) > $rowMax) {
                return $this->refused($server, 'bad_shape', 'a row of the copy', 422, 'invalid');
            }
            // A row that is not public in this node's own list is kept only when it came sealed.
            $sealed = ! empty($r['s']);
            $batch = $r['b'] ?? null;
            if ($batch !== null && (! is_string($batch) || ! Str::isUuid($batch) || empty($tables[$r['t']]['held']) || $r['op'] !== 'U' || ! $batches)) {
                return $this->refused($server, 'bad_shape', 'a ballot row of a batch', 422, 'invalid');
            }
            if ($batch !== null) {
                $seen[] = strtolower($batch);
            }
            if ((int) ($r['s'] ?? 0) === MeshCopyBatches::BATCH_SEAL) {
                // A ballot under the key of its batch. It waits apart, with no time and no sequence.
                if ($batch === null || empty($tables[$r['t']]['batch'])) {
                    return $this->refused($server, 'bad_shape', 'a ballot row of a batch', 422, 'invalid');
                }
                $closed[] = [$r['t'], strtolower($r['k']), strtolower($batch), (string) $r['d']];

                continue;
            }
            if ($r['op'] === 'U' && ! $sealed && empty($tables[$r['t']]['public'])) {
                return $this->refused($server, 'refused_entry', 'a private row that is not sealed', 422, 'invalid');
            }
            $at = is_string($r['at'] ?? null) && strtotime($r['at']) !== false ? gmdate('Y-m-d H:i:s', strtotime($r['at'])) : null;
            $rows[$r['t'].'|'.strtolower($r['k'])] = [
                'source_server_id' => $server, 'table_name' => $r['t'], 'row_pk' => strtolower($r['k']), 'op' => $r['op'], 'sealed' => $sealed,
                'payload' => $r['op'] === 'U' ? (string) $r['d'] : null, 'row_time' => $at, 'received_at' => now(), 'applied_at' => null, 'error' => null,
            ] + ($batches ? ['batch_id' => $batch !== null ? strtolower($batch) : null] : []);
        }
        $keys = [];
        foreach (is_array($body['batch_keys'] ?? null) ? $body['batch_keys'] : [] as $k) {
            if (! $batches || ! is_array($k) || ! is_string($k['b'] ?? null) || ! Str::isUuid($k['b']) || ! is_string($k['k'] ?? null) || strlen($k['k']) > 1024) {
                return $this->refused($server, 'bad_shape', 'the key of a ballot batch', 422, 'invalid');
            }
            $keys[strtolower($k['b'])] = $k['k'];
        }
        $through = max(0, (int) ($body['through_seq'] ?? 0));
        $done = ! empty($body['baseline_done']);
        $state = DB::transaction(function () use ($server, $rows, $through, $done, $closed, $seen, $batches) {
            foreach (array_chunk(array_values($rows), 100) as $chunk) {
                DB::table('mesh_copy_rows')->upsert($chunk, ['source_server_id', 'table_name', 'row_pk'],
                    array_merge(['op', 'sealed', 'payload', 'row_time', 'received_at', 'applied_at', 'error'], $batches ? ['batch_id'] : []));
            }
            if ($batches) {
                $store = app(MeshCopyBatches::class);
                $store->seen($server, $seen);
                $store->keep($server, $closed);
            }
            $source = DB::table('mesh_copy_sources')->where('source_server_id', $server)->lockForUpdate()->first();
            if ($source === null) {
                DB::table('mesh_copy_sources')->insert(['id' => (string) Str::uuid(), 'source_server_id' => $server, 'through_seq' => $through,
                    'baseline_done' => $done, 'rows_received' => count($rows) + count($closed), 'last_received_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

                return $through;
            }
            $through = max($through, (int) $source->through_seq);
            DB::table('mesh_copy_sources')->where('id', $source->id)->update(['through_seq' => $through, 'baseline_done' => $done || (bool) $source->baseline_done,
                'rows_received' => (int) $source->rows_received + count($rows) + count($closed), 'last_received_at' => now(), 'updated_at' => now()]);

            return $through;
        });

        // The key of a batch opens the ballot copies of that batch together. A copy that came
        // after its key (a resend) is opened with the key this node already holds.
        if ($batches) {
            $store = app(MeshCopyBatches::class);
            foreach ($keys as $batch => $key) {
                $store->takeKey($server, $batch, $key);
            }
            foreach (array_diff(array_unique(array_column($closed, 2)), array_keys($keys)) as $batch) {
                $store->open($server, $batch);
            }
        }

        // The sending node handed a place to this node a moment ago and sends what was written in
        // between. The rows are opened now, so nothing of that gap stays in the store.
        if (! empty($body['apply'])) {
            foreach ($this->tookFrom($server) as $root) {
                $left = app(MeshCopyRestore::class)->applyFrom($server, $root)['left'];
                if ($left > 0) {
                    MeshCopyApplyJob::dispatch($server, $root);
                }
            }
        }

        return [200, ['state' => 'stored', 'through_seq' => $state]];
    }

    /** What this node holds from one node, for the resync: how far, how many rows, and whether the first copy ended. */
    public function holds(string $serverId): array
    {
        if (! $this->ready()) {
            return ['ready' => false, 'through_seq' => 0, 'rows' => 0, 'baseline_done' => false];
        }
        $source = DB::table('mesh_copy_sources')->where('source_server_id', $serverId)->first();

        return ['ready' => true, 'through_seq' => (int) ($source->through_seq ?? 0), 'rows' => (int) ($source->rows_received ?? 0),
            'baseline_done' => (bool) ($source->baseline_done ?? false)];
    }

    /**
     * The places this node took from that node within the last day. At most 20.
     *
     * @return list<string>
     */
    private function tookFrom(string $serverId): array
    {
        $handovers = app(AuthorityHandovers::class);
        if (! $handovers->ready()) {
            return [];
        }

        return DB::table(AuthorityHandovers::TABLE)->where('side', 'seeker')->where('status', 'held')
            ->where('peer_server_id', $serverId)->where('confirmed_at', '>=', now()->subDay())->limit(20)
            ->pluck('jurisdiction_id')->map(fn ($id) => (string) $id)->all();
    }

    private function refused(string $server, string $reason, string $detail, int $status, string $state): array
    {
        PeerRefusals::record($server, $reason, ltrim(MeshCopy::WIRE_PATH, '/'), $detail);

        return [$status, ['state' => $state]];
    }
}
