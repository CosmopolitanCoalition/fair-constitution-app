<?php

namespace App\Services\Federation\Copy;

use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-1092 (operator ruling 2026-12-20, rubric mesh-ballot-copy-hour): the batches of the
 * ballot copy.
 *
 * ON THE BOX THAT HOLDS THE ELECTION. Each new row of a ballot table joins the open batch. A
 * ballot row travels at once, sealed under the key of its batch, so the box that keeps it cannot
 * read it. The record that a person voted travels at once too, in its own row, sealed to the
 * receiving box as before. The key of a batch is made here, is kept wrapped under the application
 * key of this box, and goes out when the batch holds the set number of ballots
 * (cga.mesh_copy.ballot_batch_size) or when the batch is one hour old
 * (cga.mesh_copy.ballot_batch_minutes), whichever is first. A handover or a return sends the key
 * at once, because the place moves then. A key goes to a box only after every row of its batch.
 *
 * A row of the list of this box (mesh_copy_held, mesh_copy_held_out) carries its batch and nothing
 * finer: no time and no sequence. The rows of one cast join their batch in the same step, so the
 * people of a batch are exactly the people whose ballots are in it.
 *
 * ON THE BOX THAT KEEPS THE COPY. A ballot copy with no key waits in mesh_copy_sealed, which has
 * no time and no sequence. When the key arrives, the copies of the batch are opened together, in
 * the order of their random ids, and are kept sealed to this box like every other private row.
 * When the sending box is lost before the key, the ballots of that batch cannot be opened by
 * anybody. The records that those people voted are then not opened either, so each of them can
 * vote again, and lost() lists them.
 *
 * This class holds no ballot content in the clear: it passes the row text of BallotBox through.
 */
class MeshCopyBatches
{
    public const KEY_ROW = '_key';

    /** The seal of a row: 2 = under the key of its batch. */
    public const BATCH_SEAL = 2;

    public function __construct(private readonly InstanceIdentityService $identity) {}

    /** True when this box has the batch tables. Only a found table is remembered. */
    public static function ready(): bool
    {
        $binding = 'mesh-copy.batches.'.DB::getDefaultConnection();
        if (app()->bound($binding)) {
            return true;
        }
        try {
            $found = Schema::hasTable('mesh_copy_batches_out') && Schema::hasTable('mesh_copy_held_out') && Schema::hasTable('mesh_copy_sealed')
                && Schema::hasTable('mesh_copy_batches') && Schema::hasColumn('mesh_copy_held', 'batch_id') && Schema::hasColumn('mesh_copy_rows', 'batch_id');
        } catch (\Throwable) {
            return false;
        }
        if ($found) {
            app()->instance($binding, true);
        }

        return $found;
    }

    public static function size(): int
    {
        return max(1, (int) config('cga.mesh_copy.ballot_batch_size', 20));
    }

    public static function minutes(): int
    {
        return max(1, (int) config('cga.mesh_copy.ballot_batch_minutes', 60));
    }

    // ── The box that holds the election ──────────────────────────────────────────────────────

    /**
     * Puts the new ballot rows into the open batch and lines them up for each receiving box. Then
     * closes the batch when it is full or one hour old, or at once with $release.
     *
     * @param  list<string>  $servers  the boxes that receive the copy now
     */
    public function assign(array $servers, bool $release = false): void
    {
        $step = 500;
        do {
            $count = DB::transaction(function () use ($servers, $step) {
                // One read sees both rows of a cast or neither: they were written in one committed step.
                $rows = DB::table('mesh_copy_held')->whereNull('batch_id')->orderBy('row_pk')->limit($step)->get();
                if ($rows->isEmpty()) {
                    return 0;
                }
                $batch = DB::table('mesh_copy_batches_out')->whereNull('released_at')->orderBy('opened_at')->lockForUpdate()->first();
                if ($batch === null) {
                    $id = (string) Str::uuid();
                    DB::table('mesh_copy_batches_out')->insert(['id' => $id, 'ballots' => 0, 'opened_at' => now(),
                        'key_wrapped' => Crypt::encryptString(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)))]);
                } else {
                    $id = (string) $batch->id;
                }
                $out = [];
                foreach ($rows as $r) {
                    DB::table('mesh_copy_held')->where('bucket', $r->bucket)->where('table_name', $r->table_name)->where('row_pk', $r->row_pk)->update(['batch_id' => $id]);
                    foreach ($servers as $server) {
                        $out[] = ['peer_server_id' => $server, 'table_name' => $r->table_name, 'row_pk' => $r->row_pk, 'batch_id' => $id];
                    }
                }
                foreach (array_chunk($out, 200) as $chunk) {
                    DB::table('mesh_copy_held_out')->insertOrIgnore($chunk);
                }
                // The people who voted are counted: a ballot the mixer moves (W-0757) is written a second time and is no new vote.
                DB::table('mesh_copy_batches_out')->where('id', $id)->increment('ballots', $rows->where('table_name', 'ballot_envelopes')->count());

                return $rows->count();
            });
        } while ($count === $step);

        // The batch closes between two steps, never inside one: its people and its ballots stay the same set.
        $open = DB::table('mesh_copy_batches_out')->whereNull('released_at')->orderBy('opened_at')->limit(20)->get();
        foreach ($open as $batch) {
            if ($release || (int) $batch->ballots >= self::size() || Carbon::parse($batch->opened_at)->lte(now()->subMinutes(self::minutes()))) {
                DB::transaction(function () use ($batch, $servers) {
                    DB::table('mesh_copy_batches_out')->where('id', $batch->id)->update(['released_at' => now()]);
                    foreach ($servers as $server) {
                        DB::table('mesh_copy_held_out')->insertOrIgnore(['peer_server_id' => $server, 'table_name' => self::KEY_ROW, 'row_pk' => (string) $batch->id, 'batch_id' => (string) $batch->id]);
                    }
                });
            }
        }
    }

    /** A box that starts again with the first copy: the rows of the batches with no key out yet, and the keys that went out, wait for it. */
    public function enqueueFor(string $server): void
    {
        DB::table('mesh_copy_held_out')->where('peer_server_id', $server)->delete();
        $batches = DB::table('mesh_copy_batches_out')->whereNotNull('key_wrapped')->limit(200)->get(['id', 'released_at']);
        foreach ($batches as $batch) {
            $after = null;
            do {
                $rows = DB::table('mesh_copy_held')->where('batch_id', $batch->id)->when($after !== null, fn ($q) => $q->where('row_pk', '>', $after))
                    ->orderBy('row_pk')->limit(500)->get(['table_name', 'row_pk']);
                DB::table('mesh_copy_held_out')->insertOrIgnore($rows->map(fn ($r) => ['peer_server_id' => $server, 'table_name' => $r->table_name,
                    'row_pk' => $r->row_pk, 'batch_id' => (string) $batch->id])->all());
                $after = $rows->last()->row_pk ?? null;
            } while ($rows->count() === 500);
            if ($batch->released_at !== null) {
                DB::table('mesh_copy_held_out')->insertOrIgnore(['peer_server_id' => $server, 'table_name' => self::KEY_ROW, 'row_pk' => (string) $batch->id, 'batch_id' => (string) $batch->id]);
            }
        }
    }

    /** A box that receives no copy now: nothing waits for it. */
    public function forget(string $server): void
    {
        DB::table('mesh_copy_held_out')->where('peer_server_id', $server)->delete();
    }

    /** The next rows that wait for one box, in the order of their random ids. The keys come after every row. */
    public function next(string $server, int $limit): array
    {
        $rows = DB::table('mesh_copy_held_out')->where('peer_server_id', $server)->where('table_name', '<>', self::KEY_ROW)
            ->orderBy('row_pk')->limit($limit)->get()->all();
        if ($rows !== []) {
            return $rows;
        }

        return DB::table('mesh_copy_held_out')->where('peer_server_id', $server)->where('table_name', self::KEY_ROW)->orderBy('row_pk')->limit(min($limit, 50))->get()->all();
    }

    /** The other box took these lines. */
    public function sent(string $server, array $lines): void
    {
        foreach ($lines as $l) {
            DB::table('mesh_copy_held_out')->where('peer_server_id', $server)->where('table_name', $l->table_name)->where('row_pk', $l->row_pk)->delete();
        }
    }

    /** The ids of a ballot table that belong to a batch whose key is still on this box only. The first copy leaves them out. */
    public function waitingIds(string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('mesh_copy_held as h')->leftJoin('mesh_copy_batches_out as b', 'b.id', '=', 'h.batch_id')
            ->where('h.table_name', $table)->whereIn('h.row_pk', $ids)->whereNull('b.released_at')->pluck('h.row_pk')->map(fn ($k) => (string) $k)->all();
    }

    /** One row text under the key of its batch. */
    public function seal(string $batchId, string $json): ?string
    {
        $key = $this->keyOf($batchId);
        if ($key === null) {
            return null;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($json, $nonce, $key));
    }

    /** The key of a batch, sealed to one box. Null when this box does not hold the key any more. */
    public function keyFor(string $batchId, string $publicKey): ?string
    {
        $key = $this->keyOf($batchId);

        return $key === null ? null : InstanceIdentityService::sealTo($publicKey, base64_encode($key));
    }

    private function keyOf(string $batchId): ?string
    {
        $wrapped = DB::table('mesh_copy_batches_out')->where('id', $batchId)->value('key_wrapped');
        if ($wrapped === null) {
            return null;
        }
        $key = base64_decode(Crypt::decryptString((string) $wrapped), true);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $key : null;
    }

    /** Removes the batches every receiving box has in full: the key, the batch line and its lines of the list. One bounded step. */
    public function prune(): void
    {
        $done = DB::table('mesh_copy_batches_out as b')->whereNotNull('b.released_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mesh_copy_held_out as o')->whereColumn('o.batch_id', 'b.id'))
            ->limit(50)->pluck('b.id')->all();
        foreach ($done as $id) {
            DB::transaction(function () use ($id) {
                DB::table('mesh_copy_held')->where('batch_id', $id)->delete();
                DB::table('mesh_copy_batches_out')->where('id', $id)->delete();
            });
        }
    }

    // ── The box that keeps the copy ──────────────────────────────────────────────────────────

    /** Keeps the ballot copies of batches with no key yet. Rows: [table, row id, batch id, payload]. */
    public function keep(string $server, array $rows): void
    {
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('mesh_copy_sealed')->upsert(array_map(fn ($r) => ['source_server_id' => $server, 'table_name' => $r[0], 'row_pk' => $r[1],
                'batch_id' => $r[2], 'payload' => $r[3]], $chunk), ['source_server_id', 'table_name', 'row_pk'], ['batch_id', 'payload']);
        }
    }

    /** Notes the batches a message named. */
    public function seen(string $server, array $batchIds): void
    {
        foreach (array_unique($batchIds) as $id) {
            DB::table('mesh_copy_batches')->insertOrIgnore(['source_server_id' => $server, 'batch_id' => $id, 'first_hour' => now()->startOfHour()]);
        }
    }

    /** Takes the key of a batch, sealed to this box, and opens the copies of the batch. */
    public function takeKey(string $server, string $batchId, string $keySealed): void
    {
        $this->seen($server, [$batchId]);
        DB::table('mesh_copy_batches')->where('source_server_id', $server)->where('batch_id', $batchId)->whereNull('opened_at')
            ->update(['key_sealed' => $keySealed, 'opened_at' => now()]);
        $this->open($server, $batchId);
    }

    /**
     * Opens the kept copies of one batch whose key is here: each becomes a kept row sealed to this
     * box, written together in the order of the random ids. Returns how many were opened.
     */
    public function open(string $server, string $batchId): int
    {
        $batch = DB::table('mesh_copy_batches')->where('source_server_id', $server)->where('batch_id', $batchId)->first();
        if ($batch === null || $batch->key_sealed === null) {
            return 0;
        }
        try {
            $key = base64_decode($this->identity->openSealed((string) $batch->key_sealed), true);
        } catch (\Throwable) {
            $key = false;
        }
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return 0;
        }
        $mine = $this->identity->publicKey();
        $opened = 0;
        $after = null;
        do {
            $rows = DB::table('mesh_copy_sealed')->where('source_server_id', $server)->where('batch_id', $batchId)
                ->when($after !== null, fn ($q) => $q->where('row_pk', '>', $after))->orderBy('row_pk')->limit(200)->get();
            if ($rows->isEmpty()) {
                break;
            }
            DB::transaction(function () use ($rows, $key, $mine, $server, $batchId, &$opened) {
                $write = [];
                foreach ($rows as $r) {
                    $raw = base64_decode((string) $r->payload, true);
                    $json = is_string($raw) && strlen($raw) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
                        ? sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key) : false;
                    if ($json === false) {
                        continue; // the copy stays closed
                    }
                    $write[] = ['source_server_id' => $server, 'table_name' => $r->table_name, 'row_pk' => $r->row_pk, 'op' => 'U', 'sealed' => true,
                        'payload' => InstanceIdentityService::sealTo($mine, $json), 'row_time' => null, 'received_at' => now(), 'applied_at' => null, 'error' => null,
                        'batch_id' => $batchId];
                    DB::table('mesh_copy_sealed')->where('source_server_id', $server)->where('table_name', $r->table_name)->where('row_pk', $r->row_pk)->delete();
                }
                foreach (array_chunk($write, 100) as $chunk) {
                    DB::table('mesh_copy_rows')->upsert($chunk, ['source_server_id', 'table_name', 'row_pk'], ['op', 'sealed', 'payload', 'row_time', 'received_at', 'applied_at', 'error', 'batch_id']);
                }
                $opened += count($write);
            });
            $after = $rows->last()->row_pk;
        } while ($rows->count() === 200);

        return $opened;
    }

    /** True when a kept row of a batch can be opened: its batch has its key, or it has no batch. */
    public function hasKey(string $server, ?string $batchId): bool
    {
        if ($batchId === null || $batchId === '') {
            return true;
        }

        return DB::table('mesh_copy_batches')->where('source_server_id', $server)->where('batch_id', $batchId)->whereNotNull('opened_at')->exists();
    }

    /** The batches of one sending box with no key here: how many ballot copies stay closed and how many people voted in them. */
    public function closed(string $server): array
    {
        $out = [];
        foreach (DB::table('mesh_copy_batches')->where('source_server_id', $server)->whereNull('opened_at')->orderBy('first_hour')->limit(50)->get() as $b) {
            $out[] = ['batch_id' => (string) $b->batch_id, 'hour' => (string) $b->first_hour,
                'ballots' => (int) DB::table('mesh_copy_sealed')->where('source_server_id', $server)->where('batch_id', $b->batch_id)->count(),
                'people' => (int) DB::table('mesh_copy_rows')->where('source_server_id', $server)->where('batch_id', $b->batch_id)->count()];
        }

        return $out;
    }

    /**
     * The sending box is lost and this box opened its places: the people who voted in the batches
     * whose key never arrived. Their ballots cannot be opened, so each is asked to vote again.
     * The record that they voted was not opened here, so the vote is open to them.
     *
     * @return list<array{batch_id: string, hour: string, people: list<array{user_id: string, name: string, race_id: ?string, question_id: ?string}>}>
     */
    public function lost(string $server, int $people = 500): array
    {
        $out = [];
        foreach ($this->closed($server) as $batch) {
            $list = [];
            $rows = DB::table('mesh_copy_rows')->where('source_server_id', $server)->where('batch_id', $batch['batch_id'])->whereNull('applied_at')
                ->orderBy('row_pk')->limit($people)->get(['payload', 'sealed']);
            foreach ($rows as $r) {
                try {
                    $data = json_decode($r->sealed ? $this->identity->openSealed((string) $r->payload) : (string) $r->payload, true);
                } catch (\Throwable) {
                    continue;
                }
                if (is_array($data) && Str::isUuid((string) ($data['user_id'] ?? ''))) {
                    $list[(string) $data['user_id']] = ['user_id' => (string) $data['user_id'], 'name' => '', 'race_id' => $data['race_id'] ?? null,
                        'question_id' => $data['referendum_question_id'] ?? null];
                }
            }
            foreach (DB::table('users')->whereIn('id', array_keys($list))->get(['id', 'name']) as $u) {
                $list[(string) $u->id]['name'] = (string) $u->name;
            }
            $out[] = ['batch_id' => $batch['batch_id'], 'hour' => $batch['hour'], 'people' => array_values($list)];
        }

        return $out;
    }
}
