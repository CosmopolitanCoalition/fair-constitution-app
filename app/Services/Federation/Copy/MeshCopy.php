<?php

namespace App\Services\Federation\Copy;

use App\Domain\Ballots\BallotBox;
use App\Jobs\Federation\MeshCopyPushJob;
use App\Models\FederationPeer;
use App\Services\Federation\BallotKeyRewrapService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Mesh\PeerBlocks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0996 (operator ruling 2026-12-19, night, rubric mesh-leave-during-election): "any
 * action taken on a community ... on someone's node should sync to the mesh as instantly as
 * humanly possible and be recorded so that even if the node were to explode, it wouldn't be a
 * problem."
 *
 * This is the sending side. The working rows of the communities on this box (config
 * cga.mesh_copy.tables) are copied to each node this box has an approved community link with.
 *
 * WHAT TRAVELS. Each message is one bounded chunk of rows, signed on the peer channel. A public
 * row travels as plain text. Every other row is sealed to the receiving node. The election key,
 * sealed to the receiving node by BallotKeyRewrapService, rides inside the sealed election row. The receiving node keeps the rows in its store
 * (MeshCopyStore) and opens them only when it takes the community (MeshCopyRestore).
 *
 * THREE STREAMS, each with its own mark per receiving node (mesh_copy_peers):
 *   first copy   the rows that existed before the capture started, table by table, by row id.
 *   journal      the rows changed since, in the order of the journal (MeshCopyCapture).
 *   ballot rows  the two ballot tables (work row W-1092, MeshCopyBatches). A ballot travels at
 *                once under the key of its batch, so the other node cannot read it. The record
 *                that a person voted travels at once in its own row. The key of a batch goes out
 *                at the set number of ballots or after one hour. A handover or a return sends
 *                the key of the open batch too (flush), because the place moves then.
 *
 * THE ETL PARADIGM. Every chunk is bounded by rows and by bytes, the mark is committed after each
 * chunk the other node took, and a stop costs one chunk. A run sends at most chunks_per_run
 * chunks to a node and the next run continues. The page and the command show the rows that wait.
 * Each filing starts the job after its commit (kick), and the scheduler starts it each minute.
 */
class MeshCopy
{
    public const WIRE_PATH = '/api/federation/mesh-copy';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(
        private readonly MeshCopyCapture $capture,
        private readonly FederationClient $client,
        private readonly BallotBox $ballots,
        private readonly MeshCopyBatches $batches,
    ) {}

    /**
     * True when this box has the tables. The answer is kept on the application container per
     * connection name, and only a found table is kept, so a worker sees the tables once the
     * database update lands.
     */
    public static function ready(): bool
    {
        $binding = 'mesh-copy.ready.'.DB::getDefaultConnection();
        if (app()->bound($binding)) {
            return true;
        }
        try {
            $found = Schema::hasTable('mesh_copy_peers') && Schema::hasTable('mesh_copy_journal');
        } catch (\Throwable) {
            return false;
        }
        if ($found) {
            app()->instance($binding, true);
        }

        return $found;
    }

    /**
     * Starts the copy job after a filing. One small read when this box copies to a node, and
     * nothing more when it does not. A fault here never reaches the filing.
     */
    public static function kick(): void
    {
        try {
            if (self::ready() && DB::table('mesh_copy_peers')->where('active', true)->exists()) {
                MeshCopyPushJob::dispatch();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ── The nodes this box copies to ─────────────────────────────────────────────────────────

    /**
     * The nodes that receive the copy: trusted, not blocked, with a key, and either under an
     * approved community link, or in the middle of a handover or a return with this box, or
     * within one day after one.
     *
     * @return array<string, FederationPeer> server id => peer
     */
    public function partners(): array
    {
        $handovers = app(AuthorityHandovers::class);
        if (! $handovers->federationOn()) {
            return [];
        }
        $moving = [];
        if ($handovers->ready()) {
            // A place on its way to a node, or one a node confirmed within the last day: a ballot
            // cast here while the place moved still follows it (HandoverWire::afterTransfer).
            $moving = DB::table(AuthorityHandovers::TABLE)->where('side', 'holder')
                ->where(fn ($q) => $q->where('status', 'sending')->orWhere(fn ($c) => $c->where('status', 'confirmed')->where('confirmed_at', '>=', now()->subDay())))
                ->limit(200)->pluck('peer_server_id')->map(fn ($s) => (string) $s)->flip()->all();
        }
        $out = [];
        foreach (FederationPeer::query()->whereNull('deleted_at')->whereNotNull('public_key')->orderBy('created_at')->limit(200)->get() as $peer) {
            $server = (string) $peer->server_id;
            if (! $peer->isTrusted() || trim((string) $peer->url) === '' || PeerBlocks::blocks($server)) {
                continue;
            }
            if (isset($moving[$server]) || $handovers->linkWith($server) !== null) {
                $out[$server] = $peer;
            }
        }

        return $out;
    }

    /**
     * Brings the marks and the capture in line with the nodes this box copies to now. A node that
     * is new, or that comes back after its link had ended, starts with the first copy.
     *
     * @return array<string, FederationPeer>
     */
    public function syncPartners(): array
    {
        $partners = $this->partners();
        if ($partners !== [] && ! $this->capture->installed()) {
            $this->capture->install();
        }
        $rows = DB::table('mesh_copy_peers')->get()->keyBy(fn ($r) => (string) $r->peer_server_id);
        foreach ($partners as $server => $peer) {
            $row = $rows[$server] ?? null;
            if ($row === null) {
                DB::table('mesh_copy_peers')->insert(['id' => (string) Str::uuid(), 'peer_server_id' => $server, 'active' => true,
                    'journal_seq' => $this->head(), 'created_at' => now(), 'updated_at' => now()]);
                if (MeshCopyBatches::ready()) {
                    $this->batches->enqueueFor($server);
                }
            } elseif (! $row->active) {
                $this->restart($server);
            }
        }
        foreach ($rows as $server => $row) {
            if ($row->active && ! isset($partners[$server])) {
                DB::table('mesh_copy_peers')->where('id', $row->id)->update(['active' => false, 'updated_at' => now()]);
                if (MeshCopyBatches::ready()) {
                    $this->batches->forget((string) $server);
                }
            }
        }
        if ($partners === [] && $rows->isNotEmpty() && $this->capture->installed()) {
            // No node receives the copy now. The capture stops, and the lines nobody will read go.
            $this->capture->remove();
            DB::table('mesh_copy_journal')->where('seq', '<=', $this->head())->delete();
        }

        return $partners;
    }

    /** One node starts again with the first copy. The resync calls this when that node lost rows. */
    public function restart(string $serverId): void
    {
        DB::table('mesh_copy_peers')->where('peer_server_id', $serverId)->update([
            'active' => true, 'journal_seq' => $this->head(), 'baseline_table' => null, 'baseline_pk' => null, 'baseline_done_at' => null,
            'held_bucket' => null, 'held_table' => null, 'held_pk' => null, 'updated_at' => now(),
        ]);
        if (MeshCopyBatches::ready()) {
            $this->batches->enqueueFor($serverId);
        }
    }

    // ── Sending ──────────────────────────────────────────────────────────────────────────────

    /**
     * Sends what waits, to one node or to all. With $flush the key of the open ballot batch is
     * sent too.
     *
     * @return array<string, array{sent: int, chunks: int, drained: bool, through: int, error: ?string}> per server id
     */
    public function run(?string $serverId = null, bool $flush = false, ?callable $progress = null, ?int $chunks = null, bool $apply = false): array
    {
        if (! self::ready()) {
            return [];
        }
        $out = [];
        $partners = $this->syncPartners();
        if ($partners !== [] && MeshCopyBatches::ready()) {
            // The new ballot rows join their batch. A handover or a return sends the key of the open batch too.
            $this->batches->assign(array_map('strval', array_keys($partners)), $flush);
        }
        foreach ($partners as $server => $peer) {
            if ($serverId !== null && $server !== $serverId) {
                continue;
            }
            $out[$server] = $this->pushPeer($server, $peer, $chunks ?? max(1, (int) config('cga.mesh_copy.chunks_per_run', 40)), $flush, $apply, $progress);
        }
        $this->prune();

        return $out;
    }

    /**
     * Sends everything that waits for one node now, the key of the open ballot batch included. A
     * handover and a return call this before the place moves.
     *
     * @return array{ready: bool, drained: bool, through: int}
     */
    public function flushTo(string $serverId, bool $apply = false): array
    {
        if (! self::ready()) {
            return ['ready' => false, 'drained' => true, 'through' => 0];
        }
        $run = $this->run($serverId, true, null, null, $apply)[$serverId] ?? null;
        if ($run === null) {
            return ['ready' => false, 'drained' => true, 'through' => 0];
        }

        return ['ready' => true, 'drained' => $run['drained'], 'through' => $run['through']];
    }

    private function pushPeer(string $server, FederationPeer $peer, int $budget, bool $flush, bool $apply, ?callable $progress): array
    {
        $sent = 0;
        $chunks = 0;
        $drained = false;
        $error = null;
        while ($budget-- > 0) {
            $row = DB::table('mesh_copy_peers')->where('peer_server_id', $server)->first();
            if ($row === null) {
                break;
            }
            $batch = $this->nextBatch($row, $peer, $flush);
            if ($batch === null) {
                $drained = true;
                break;
            }
            $error = $this->send($peer, $batch, $apply);
            if ($error !== null) {
                DB::table('mesh_copy_peers')->where('id', $row->id)->update(['last_error' => mb_substr($error, 0, 500), 'last_error_at' => now(), 'updated_at' => now()]);
                break;
            }
            // One committed step per chunk: the mark moves only after the other node took the chunk.
            DB::table('mesh_copy_peers')->where('id', $row->id)->update($batch['advance'] + [
                'rows_sent' => (int) $row->rows_sent + count($batch['rows']), 'last_sent_at' => now(), 'last_error' => null, 'last_error_at' => null, 'updated_at' => now(),
            ]);
            if (isset($batch['lines'])) {
                $this->batches->sent($server, $batch['lines']);
            }
            $sent += count($batch['rows']);
            $chunks++;
            if ($progress !== null) {
                $progress($server, $batch['phase'], count($batch['rows']), $this->waiting($server));
            }
        }
        if ($drained && $apply) {
            // Nothing waited, so no chunk carried the mark. One empty message asks the other node to open what it holds.
            $row = DB::table('mesh_copy_peers')->where('peer_server_id', $server)->first();
            $error = $this->send($peer, ['phase' => 'journal', 'rows' => [], 'through' => (int) ($row->journal_seq ?? 0), 'baseline_done' => ($row->baseline_done_at ?? null) !== null], true);
            $drained = $error === null;
        }
        $through = (int) DB::table('mesh_copy_peers')->where('peer_server_id', $server)->value('journal_seq');

        return ['sent' => $sent, 'chunks' => $chunks, 'drained' => $drained, 'through' => $through, 'error' => $error];
    }

    /**
     * The next chunk for one node, or null when nothing waits.
     *
     * @return array{phase: string, rows: list<array>, advance: array, through: int, baseline_done: bool, flush_pos?: array}|null
     */
    private function nextBatch(object $row, FederationPeer $peer, bool $flush): ?array
    {
        $tables = $this->capture->tables();
        $limit = max(1, (int) config('cga.mesh_copy.chunk_rows', 500));
        $through = (int) $row->journal_seq;

        // 1. The first copy.
        if ($row->baseline_done_at === null) {
            $names = array_keys($tables);
            $at = $row->baseline_table !== null ? array_search($row->baseline_table, $names, true) : 0;
            $at = $at === false ? 0 : $at;
            $after = $row->baseline_table !== null && isset($names[$at]) && $names[$at] === $row->baseline_table ? $row->baseline_pk : null;
            for (; $at < count($names); $at++, $after = null) {
                $table = $names[$at];
                $ids = ! empty($tables[$table]['held'])
                    ? $this->ballots->meshCopyIdsAfter($table, $after, $limit)
                    : DB::table($table)->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit($limit)
                        ->pluck('id')->map(fn ($i) => (string) $i)->all();
                if ($ids === []) {
                    continue;
                }
                if (! empty($tables[$table]['held']) && MeshCopyBatches::ready()) {
                    // A ballot row of a batch whose key is still here travels under that key, not in the first copy.
                    $wait = array_flip($this->batches->waitingIds($table, $ids));
                    $send = array_values(array_filter($ids, fn ($id) => ! isset($wait[$id])));
                    [$rows] = $send === [] ? [[]] : $this->wireRows($peer, $table, $tables[$table], $send, false, true);
                    $rows = array_values($rows);
                    $last = end($ids);
                } else {
                    [$rows, $last] = $this->wireRows($peer, $table, $tables[$table], $ids, false);
                }

                return ['phase' => 'baseline', 'rows' => $rows, 'through' => $through, 'baseline_done' => false,
                    'advance' => ['baseline_table' => $table, 'baseline_pk' => $last]];
            }

            return ['phase' => 'baseline', 'rows' => [], 'through' => $through, 'baseline_done' => true,
                'advance' => ['baseline_table' => null, 'baseline_pk' => null, 'baseline_done_at' => now()]];
        }

        // 2. The journal.
        $entries = DB::table('mesh_copy_journal')->where('seq', '>', $through)->orderBy('seq')->limit($limit)->get(['seq', 'table_name', 'row_pk']);
        if ($entries->isNotEmpty()) {
            $rows = [];
            $bytes = 0;
            $max = $this->chunkBytes();
            $last = $through;
            $seen = [];
            foreach ($entries->groupBy('table_name') as $table => $group) {
                $seen[$table] = isset($tables[$table]) && empty($tables[$table]['held'])
                    ? $this->wireRows($peer, (string) $table, $tables[$table], $group->pluck('row_pk')->map(fn ($k) => (string) $k)->unique()->values()->all(), true, true)[0]
                    : [];
            }
            $done = [];
            foreach ($entries as $e) {
                $key = $e->table_name.'|'.$e->row_pk;
                $wire = $seen[$e->table_name][(string) $e->row_pk] ?? null;
                if ($wire !== null && ! isset($done[$key])) {
                    $size = strlen((string) $wire['d']) + 200;
                    if ($rows !== [] && $bytes + $size > $max) {
                        break;
                    }
                    $rows[] = $wire;
                    $bytes += $size;
                    $done[$key] = true;
                }
                $last = (int) $e->seq;
            }

            return ['phase' => 'journal', 'rows' => $rows, 'through' => $last, 'baseline_done' => true, 'advance' => ['journal_seq' => $last]];
        }

        // 3. The ballot rows, at once: a ballot under the key of its batch, the record that a person
        //    voted sealed to the other node, and the key of a batch after every row of that batch.
        if (MeshCopyBatches::ready()) {
            $lines = $this->batches->next((string) $row->peer_server_id, $limit);
            if ($lines !== []) {
                [$rows, $keys, $taken] = $this->heldWire($peer, $tables, $lines);

                return ['phase' => 'held', 'rows' => $rows, 'keys' => $keys, 'lines' => $taken, 'through' => $through, 'baseline_done' => true, 'advance' => []];
            }
        }

        return null;
    }

    /**
     * The waiting ballot lines as they travel. A line that does not fit this chunk stays for the next.
     *
     * @return array{0: list<array>, 1: list<array>, 2: list<object>} the rows, the batch keys, the lines this chunk carries
     */
    private function heldWire(FederationPeer $peer, array $tables, array $lines): array
    {
        $rows = [];
        $keys = [];
        $taken = [];
        $bytes = 0;
        $max = $this->chunkBytes();
        foreach (collect($lines)->groupBy('table_name') as $table => $group) {
            if ($table === MeshCopyBatches::KEY_ROW) {
                foreach ($group as $line) {
                    $sealed = $this->batches->keyFor((string) $line->batch_id, (string) $peer->public_key);
                    if ($sealed !== null) {
                        $keys[] = ['b' => (string) $line->batch_id, 'k' => $sealed];
                    }
                    $taken[] = $line;
                }

                continue;
            }
            $conf = $tables[$table] ?? null;
            if ($conf === null || empty($conf['held'])) {
                array_push($taken, ...$group->all());

                continue;
            }
            $found = [];
            foreach ($this->ballots->meshCopyRows((string) $table, $group->pluck('row_pk')->map(fn ($k) => (string) $k)->all()) as $r) {
                $found[(string) $r['id']] = $r;
            }
            foreach ($group as $line) {
                $data = $found[(string) $line->row_pk] ?? null;
                $json = $data === null ? null : $this->encode((string) $table, $conf, $data, $peer);
                if ($json === null) {
                    $taken[] = $line;

                    continue;
                }
                $batch = ! empty($conf['batch']);
                $d = $batch ? $this->batches->seal((string) $line->batch_id, $json) : InstanceIdentityService::sealTo((string) $peer->public_key, $json);
                if ($d === null) {
                    $taken[] = $line;

                    continue;
                }
                $size = strlen($d) + 250;
                if ($rows !== [] && $bytes + $size > $max) {
                    break 2;
                }
                $rows[] = ['t' => (string) $table, 'k' => (string) $line->row_pk, 'op' => 'U', 's' => $batch ? MeshCopyBatches::BATCH_SEAL : 1, 'd' => $d, 'at' => null,
                    'b' => (string) $line->batch_id];
                $bytes += $size;
                $taken[] = $line;
            }
        }

        return [$rows, $keys, $taken];
    }

    /**
     * The rows of one table as they travel. With $byKey the list is keyed by row id, and with
     * $deletes a row that is gone travels as a delete.
     *
     * @param  list<string>  $ids  in the order of sending
     * @return array{0: array, 1: ?string} the rows, and the last id that was read
     */
    private function wireRows(FederationPeer $peer, string $table, array $conf, array $ids, bool $deletes, bool $byKey = false): array
    {
        $found = [];
        if (! empty($conf['held'])) {
            foreach ($this->ballots->meshCopyRows($table, $ids) as $r) {
                $found[(string) $r['id']] = $r;
            }
        } else {
            foreach (DB::table($table)->whereIn('id', $ids)->get() as $r) {
                $found[(string) $r->id] = (array) $r;
            }
        }
        $rowMax = max(1024, (int) config('cga.mesh_copy.row_max_bytes', 262144));
        $max = $this->chunkBytes();
        $out = [];
        $bytes = 0;
        $last = null;
        foreach ($ids as $id) {
            $data = $found[$id] ?? null;
            if ($data === null) {
                if ($deletes) {
                    $wire = ['t' => $table, 'k' => $id, 'op' => 'D', 's' => 0, 'd' => '', 'at' => null];
                    $byKey ? $out[$id] = $wire : $out[] = $wire;
                }
                $last = $id;

                continue;
            }
            $json = $this->encode($table, $conf, $data, $peer);
            if ($json === null || strlen($json) > $rowMax) {
                DB::table('mesh_copy_peers')->where('peer_server_id', (string) $peer->server_id)->update([
                    'last_error' => mb_substr(__('A row of :table is too large to copy, or cannot be written as text: :id', ['table' => $table, 'id' => $id]), 0, 500), 'last_error_at' => now()]);
                $last = $id;

                continue;
            }
            $sealed = empty($conf['public']);
            $wire = ['t' => $table, 'k' => $id, 'op' => 'U', 's' => $sealed ? 1 : 0,
                'd' => $sealed ? InstanceIdentityService::sealTo((string) $peer->public_key, $json) : $json,
                'at' => isset($data['updated_at']) ? (string) $data['updated_at'] : null];
            $size = strlen($wire['d']) + 200;
            if (! $byKey && $out !== [] && $bytes + $size > $max) {
                break; // the rest of the ids goes in the next chunk
            }
            $byKey ? $out[$id] = $wire : $out[] = $wire;
            $bytes += $size;
            $last = $id;
        }

        return [$out, $last];
    }

    /**
     * One row as text: only the copied columns. In place of the stored election key the row
     * carries the key sealed to the receiving node. BallotKeyRewrapService makes that value; this
     * class never holds the raw key.
     */
    private function encode(string $table, array $conf, array $data, FederationPeer $peer): ?string
    {
        if ($table === 'elections' && ($data['ballot_key_wrapped'] ?? null) !== null && $peer->public_key !== null) {
            try {
                $data['_k_s'] = app(BallotKeyRewrapService::class)->sealedKeyFor((string) $data['ballot_key_wrapped'], (string) $peer->public_key);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $data = self::copied($conf, $data, ['_k_s']);
        foreach ($data as $k => $v) {
            if (is_resource($v)) {
                unset($data[$k]);
            }
        }
        $json = json_encode($data, self::JSON);

        return $json === false ? null : $json;
    }

    /** The columns of a row that the config lets through. Both sides use this. */
    public static function copied(array $conf, array $data, array $keep = []): array
    {
        if (! empty($conf['only'])) {
            $data = array_intersect_key($data, array_flip(array_merge((array) $conf['only'], $keep)));
        }
        foreach ((array) ($conf['except'] ?? []) as $column) {
            unset($data[$column]);
        }

        return $data;
    }

    /** Sends one chunk. Null when the other node took it, or the reason in plain words. */
    private function send(FederationPeer $peer, array $batch, bool $apply): ?string
    {
        try {
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, [
                'type' => 'rows', 'phase' => $batch['phase'], 'through_seq' => $batch['through'], 'baseline_done' => $batch['baseline_done'],
                'apply' => $apply, 'rows' => $batch['rows'], 'batch_keys' => $batch['keys'] ?? [],
            ]);
        } catch (\Throwable $e) {
            return __('The other node did not answer.');
        }
        if ($response->successful() && $response->json('state') === 'stored') {
            return null;
        }

        return match ((string) $response->json('state')) {
            'no_link' => __('The other node has no approved community link with this box.'),
            'not_ready' => __('The other node is not ready to keep a copy yet.'),
            default => __('The other node did not take the copy (answer :status).', ['status' => $response->status()]),
        };
    }

    private function chunkBytes(): int
    {
        $body = max(1024, (int) config('cga.federation_max_body_bytes', 33554432));
        $share = min(0.5, max(0.001, (float) config('cga.mesh_copy.chunk_body_share', 0.0625)));

        return max(65536, (int) ($body * $share));
    }

    private function head(): int
    {
        return (int) DB::table('mesh_copy_journal')->max('seq');
    }

    /** Removes the journal lines and the ballot lines that every receiving node has. One bounded delete per run. */
    private function prune(): void
    {
        $active = DB::table('mesh_copy_peers')->where('active', true)->get(['journal_seq']);
        if ($active->isEmpty()) {
            return;
        }
        DB::table('mesh_copy_journal')->where('seq', '<=', (int) $active->min('journal_seq'))->delete();
        if (MeshCopyBatches::ready()) {
            $this->batches->prune();
        }
    }

    // ── What the page and the command show ───────────────────────────────────────────────────

    /** The journal lines that wait for one node. */
    public function waiting(string $serverId): int
    {
        $seq = DB::table('mesh_copy_peers')->where('peer_server_id', $serverId)->value('journal_seq');

        return $seq === null ? 0 : (int) DB::table('mesh_copy_journal')->where('seq', '>', (int) $seq)->count();
    }

    /**
     * The state of the copy, per receiving node and per sending node. Small reads only.
     *
     * @return array{ready: bool, target_seconds: int, to: list<array>, from: list<array>}
     */
    public function view(): array
    {
        $out = ['ready' => self::ready(), 'target_seconds' => (int) config('cga.mesh_copy.target_seconds', 5), 'to' => [], 'from' => [],
            'ballot_batch' => ['size' => MeshCopyBatches::size(), 'minutes' => MeshCopyBatches::minutes()]];
        if (! $out['ready']) {
            return $out;
        }
        $names = DB::table('federation_peers')->whereNull('deleted_at')->limit(200)->get(['server_id', 'name', 'url'])
            ->mapWithKeys(fn ($p) => [(string) $p->server_id => (string) ($p->name ?: $p->url ?: $p->server_id)])->all();
        $head = $this->head();
        foreach (DB::table('mesh_copy_peers')->where('active', true)->orderBy('created_at')->limit(100)->get() as $r) {
            $server = (string) $r->peer_server_id;
            $out['to'][] = [
                'server_id' => $server, 'node' => $names[$server] ?? $server,
                'first_copy_done' => $r->baseline_done_at !== null, 'first_copy_table' => $r->baseline_table,
                'waiting' => max(0, $head - (int) $r->journal_seq), 'rows_sent' => (int) $r->rows_sent,
                'last_sent_at' => $r->last_sent_at, 'last_error' => $r->last_error, 'last_error_at' => $r->last_error_at,
            ];
        }
        if (Schema::hasTable('mesh_copy_sources')) {
            foreach (DB::table('mesh_copy_sources')->orderBy('created_at')->limit(100)->get() as $r) {
                $server = (string) $r->source_server_id;
                $out['from'][] = [
                    'server_id' => $server, 'node' => $names[$server] ?? $server, 'rows_received' => (int) $r->rows_received,
                    'first_copy_done' => (bool) $r->baseline_done, 'last_received_at' => $r->last_received_at, 'opened_at' => $r->opened_at,
                    // Work row W-1092: the ballot batches with no key here. The people are named only after this box opened the place.
                    'closed_batches' => MeshCopyBatches::ready() ? $this->batches->closed($server) : [],
                    'vote_again' => MeshCopyBatches::ready() && $r->opened_at !== null ? $this->batches->lost($server) : [],
                ];
            }
        }

        return $out;
    }
}
