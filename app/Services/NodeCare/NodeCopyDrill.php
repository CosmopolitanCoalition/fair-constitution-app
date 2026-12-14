<?php

namespace App\Services\NodeCare;

use App\Models\User;
use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;
use App\Services\Mesh\WaitingDeliveries;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-watch-copies (W-0668) - the restore drill, and the read-back of a whole copy.
 *
 * A drill brings ONE chosen item back from ONE chosen copy: one table, or one person's rows of one
 * table (for example a person's notes). Only the chunks that hold that table are read back from the
 * copy home. Each chunk is checked against the checksum this node kept, then opened with the key the
 * owner enters for the drill. The table file is written to a scratch folder, its rows are read, and
 * the item is compared with the same item in the live tables now. The page shows "matches" or the
 * difference. Nothing in the live data changes. The scratch folder is emptied after each drill.
 *
 * A full restore stays the operator's procedure: readBack() writes the whole backup folder back from
 * the copy home, and `backup:restore-people --from=<folder>` restores it.
 */
class NodeCopyDrill
{
    public const KINDS = ['table', 'person'];

    /** Example ids the result names for each kind of difference. */
    private const EXAMPLES = 10;

    public function __construct(
        private readonly NodeCopies $copies,
        private readonly NodeCopyPack $pack,
        private readonly BackupStore $box,
    ) {}

    public function ready(): bool
    {
        return $this->copies->ready() && Schema::hasTable('node_copy_drills');
    }

    /**
     * Runs one drill. $person is an email address or the id of a person on this node, for the kind "person".
     *
     * @return array{id: ?string, status: string, error: ?string, result: ?array}
     */
    public function drill(User $by, string $copyId, string $keyText, string $kind, string $table, ?string $person): array
    {
        if (! $this->ready()) {
            return $this->refuse(null, $by, $kind, $table, null, __('Copies are not ready on this node yet.'));
        }
        $copy = $this->copies->copy($copyId);
        if ($copy === null || $copy->status !== 'confirmed') {
            return $this->refuse(null, $by, $kind, $table, null, __('Choose a copy that the copy home confirmed.'));
        }
        $tables = json_decode((string) $copy->tables, true) ?: [];
        if (! in_array($kind, self::KINDS, true) || ! preg_match('/^[a-z0-9_]{1,64}$/', $table) || ! in_array($table, $tables, true)) {
            return $this->refuse($copy, $by, $kind, $table, null, __('Choose a table that is in this copy.'));
        }
        $userId = null;
        if ($kind === 'person') {
            $userId = $this->personId((string) $person);
            if ($userId === null) {
                return $this->refuse($copy, $by, $kind, $table, null, __('No person with that address was found on this node.'));
            }
            if ($table !== 'users' && ! (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id'))) {
                return $this->refuse($copy, $by, $kind, $table, $userId, __('This table has no rows by person. Choose the whole table.'));
            }
        }
        $backupKey = BackupSeal::keyFromText($keyText);
        if ($backupKey === null) {
            return $this->refuse($copy, $by, $kind, $table, $userId, __('This is not a backup key. Enter the key you kept for this node.'));
        }

        $scratch = rtrim((string) config('node_care.copies.drill_root'), '/').'/'.Str::uuid();
        try {
            $this->box->ensure($scratch);
            $why = $this->bringFiles($copy, $backupKey, ['manifest.json', "$table.jsonl.gz"], $scratch);
            if ($why !== null) {
                return $this->refuse($copy, $by, $kind, $table, $userId, $why);
            }
            $manifest = json_decode((string) file_get_contents("$scratch/manifest.json"), true);
            if (! is_array($manifest)) {
                return $this->refuse($copy, $by, $kind, $table, $userId, __('The list of files in this copy does not read.'));
            }
            $problem = BackupSeal::checkManifest($manifest, $backupKey);
            if ($problem !== null) {
                return $this->refuse($copy, $by, $kind, $table, $userId, $problem);
            }

            // The item from the copy, written to the scratch folder as plain lines, then read for the comparison.
            $max = max(1, (int) config('node_care.copies.drill_max_rows', 20000));
            $restored = [];
            $out = fopen("$scratch/restored.jsonl", 'wb');
            foreach (BackupSeal::tableLines($scratch, $table, $manifest, $backupKey) as $line) {
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    continue;
                }
                if ($userId !== null && (string) ($table === 'users' ? ($row['id'] ?? '') : ($row['user_id'] ?? '')) !== $userId) {
                    continue;
                }
                if (count($restored) >= $max) {
                    fclose($out);

                    return $this->refuse($copy, $by, $kind, $table, $userId, __('This item is too large for a drill. Choose one person.'));
                }
                fwrite($out, $line."\n");
                $restored[] = $row;
            }
            fclose($out);
            $live = $this->liveRows($table, $userId, $max);
            if ($live === null) {
                return $this->refuse($copy, $by, $kind, $table, $userId, __('This item is too large for a drill. Choose one person.'));
            }
            $result = $this->compare($restored, $live);
        } catch (\Throwable $e) {
            return $this->refuse($copy, $by, $kind, $table, $userId, mb_substr($e->getMessage(), 0, 300));
        } finally {
            $this->box->remove($scratch);
        }

        $status = $result['matches'] ? 'matches' : 'differs';
        $id = $this->record($copy, $by, $kind, $table, $userId, $status, $result, null);

        return ['id' => $id, 'status' => $status, 'error' => null, 'result' => $result];
    }

    /**
     * Writes the whole backup folder of a copy into $dir, from the copy home, for the operator's
     * full restore. Every file is checked against its checksum. Gives null, or one plain sentence.
     */
    public function readBack(string $copyId, string $keyText, string $dir): ?string
    {
        $copy = $this->copies->copy($copyId);
        if ($copy === null || $copy->status !== 'confirmed') {
            return __('Choose a copy that the copy home confirmed.');
        }
        $backupKey = BackupSeal::keyFromText($keyText);
        if ($backupKey === null) {
            return __('This is not a backup key. Enter the key you kept for this node.');
        }
        $this->box->ensure($dir);

        return $this->bringFiles($copy, $backupKey, null, $dir, false);
    }

    /** The drills of this node, newest first. */
    public function history(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('node_copy_drills')->orderByDesc('created_at')->limit(30)->get()->map(fn ($d) => [
            'id' => (string) $d->id, 'copy_id' => (string) $d->copy_id, 'kind' => (string) $d->item_kind, 'table' => (string) $d->table_name,
            'status' => (string) $d->status, 'error' => $d->error, 'result' => json_decode((string) $d->result, true),
            'at' => WaitingDeliveries::iso($d->created_at),
        ])->values()->all();
    }

    // ── Reading a copy back ──────────────────────────────────────────────────────────────────

    /**
     * Reads the chunks that hold the named files (all files when $only is null) from the copy home,
     * checks and opens each, and writes the files into $into. Gives null, or one plain sentence.
     */
    private function bringFiles(object $copy, string $backupKey, ?array $only, string $into, bool $bounded = true): ?string
    {
        $key = NodeCopyPack::copyKey($backupKey, (string) $copy->wire_id);
        $chunks = (int) $copy->chunks;
        $size = (int) $copy->chunk_bytes;
        $total = (int) $copy->plain_bytes;
        $budget = $bounded ? max(1, (int) config('node_care.copies.drill_max_chunks', 512)) : PHP_INT_MAX;
        $read = 0;
        $cache = [];
        $open = function (int $index) use ($copy, $key, $chunks, &$read, &$cache, $budget): ?string {
            if (isset($cache[$index])) {
                return $cache[$index];
            }
            if (++$read > $budget) {
                throw new \RuntimeException(__('This item is too large for a drill. Choose one person.'));
            }
            $sealed = $this->copies->fetchChunk($copy, $index);
            if ($sealed === null) {
                throw new \RuntimeException(__('The copy home did not give back a chunk, or it was changed there.'));
            }
            $plain = NodeCopyPack::open($key, (string) $copy->wire_id, $index, $index === $chunks - 1, $sealed);
            if ($plain === null) {
                throw new \RuntimeException(__('The copy does not open with this key. Enter the key you kept for this node.'));
            }
            // Only the last chunk read is kept, so memory stays at one chunk.
            $cache = [$index => $plain];

            return $plain;
        };
        $range = function (int $offset, int $length) use ($open, $size): string {
            $out = '';
            while ($length > 0) {
                $index = intdiv($offset, $size);
                $plain = (string) $open($index);
                $from = $offset - $index * $size;
                $piece = substr($plain, $from, $length);
                if ($piece === '') {
                    throw new \RuntimeException(__('The copy ends too soon.'));
                }
                $out .= $piece;
                $offset += strlen($piece);
                $length -= strlen($piece);
            }

            return $out;
        };

        try {
            $prefix = $range(0, min(8, $total));
            $headerBytes = $this->pack->headerBytes($prefix);
            if ($headerBytes === null || $headerBytes > $total) {
                return __('The copy does not read.');
            }
            $header = $this->pack->header($range(0, $headerBytes));
            if ($header === null) {
                return __('The copy does not read.');
            }
            $at = $header['start'];
            foreach ($header['files'] as $f) {
                $wanted = $only === null || in_array($f['path'], $only, true);
                if ($wanted) {
                    $file = "$into/".$f['path'];
                    $this->box->ensure(dirname($file));
                    $fh = fopen($file.'.part', 'wb');
                    $hash = hash_init('sha256');
                    $left = $f['bytes'];
                    $pos = $at;
                    while ($left > 0) {
                        $piece = $range($pos, (int) min($left, $size));
                        fwrite($fh, $piece);
                        hash_update($hash, $piece);
                        $pos += strlen($piece);
                        $left -= strlen($piece);
                    }
                    fclose($fh);
                    if ($f['sha256'] !== '' && ! hash_equals($f['sha256'], hash_final($hash))) {
                        @unlink($file.'.part');

                        return __('A file in the copy does not match its checksum: :file', ['file' => $f['path']]);
                    }
                    rename($file.'.part', $file);
                }
                $at += $f['bytes'];
            }
            foreach ((array) $only as $path) {
                if (! is_file("$into/$path")) {
                    return __('The copy does not hold this item.');
                }
            }
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    // ── The comparison ───────────────────────────────────────────────────────────────────────

    /**
     * The same item in the live tables now, or null when it holds more rows than a drill reads.
     *
     * @return list<array<string, mixed>>|null
     */
    private function liveRows(string $table, ?string $userId, int $max): ?array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }
        $rows = [];
        if ($userId !== null) {
            $q = $table === 'users' ? DB::table('users')->where('id', $userId) : DB::table($table)->where('user_id', $userId);
            foreach ($q->limit($max + 1)->get() as $r) {
                $rows[] = (array) $r;
            }

            return count($rows) > $max ? null : $rows;
        }
        if ($table !== 'users' && ! Schema::hasColumn($table, 'user_id')) {
            // A table read through another table (households, owner keys) is compared by person only.
            throw new \RuntimeException(__('This table has no rows by person. Choose another table.'));
        }
        $over = false;
        // The rows of real people, read by person in batches. No list of simulated people is read.
        RealPeople::chunks(200, function ($people) use ($table, $max, &$rows, &$over) {
            if ($over) {
                return;
            }
            $ids = $people->pluck('id')->all();
            $q = $table === 'users' ? DB::table('users')->whereIn('id', $ids) : DB::table($table)->whereIn('user_id', $ids);
            foreach ($q->limit($max + 1 - count($rows))->get() as $r) {
                $rows[] = (array) $r;
            }
            $over = count($rows) > $max;
        });

        return $over ? null : $rows;
    }

    /** Compares the rows from the copy with the live rows, by id when the rows have one. */
    private function compare(array $restored, array $live): array
    {
        $keyOf = fn (array $row) => array_key_exists('id', $row) ? (string) $row['id'] : hash('sha256', json_encode($this->normal($row)));
        $a = [];
        foreach ($restored as $row) {
            $a[$keyOf($row)] = $this->normal($row);
        }
        $b = [];
        foreach ($live as $row) {
            $b[$keyOf($row)] = $this->normal($row);
        }
        $onlyCopy = array_values(array_diff(array_keys($a), array_keys($b)));
        $onlyLive = array_values(array_diff(array_keys($b), array_keys($a)));
        $changed = [];
        $columns = [];
        foreach (array_intersect(array_keys($a), array_keys($b)) as $k) {
            $diff = [];
            foreach (array_unique([...array_keys($a[$k]), ...array_keys($b[$k])]) as $col) {
                if (($a[$k][$col] ?? null) !== ($b[$k][$col] ?? null)) {
                    $diff[] = $col;
                }
            }
            if ($diff !== []) {
                $changed[] = (string) $k;
                foreach ($diff as $col) {
                    $columns[$col] = true;
                }
            }
        }

        return [
            'matches' => $onlyCopy === [] && $onlyLive === [] && $changed === [],
            'copy_rows' => count($a), 'live_rows' => count($b),
            'only_in_copy' => count($onlyCopy), 'only_live' => count($onlyLive), 'changed' => count($changed),
            'changed_columns' => array_slice(array_keys($columns), 0, 20),
            'examples' => ['only_in_copy' => array_slice($onlyCopy, 0, self::EXAMPLES), 'only_live' => array_slice($onlyLive, 0, self::EXAMPLES),
                'changed' => array_slice($changed, 0, self::EXAMPLES)],
        ];
    }

    /** One row with every value as text, so a value read from the database and from JSON compare equal. */
    private function normal(array $row): array
    {
        $out = [];
        foreach ($row as $col => $value) {
            $out[(string) $col] = match (true) {
                $value === null => null,
                is_bool($value) => $value ? '1' : '0',
                is_array($value) || is_object($value) => (string) json_encode($value),
                default => (string) $value,
            };
        }
        ksort($out);

        return $out;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    private function personId(string $ref): ?string
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        // One lookup by the primary key or the unique address index. No list of people is read.
        $row = Str::isUuid($ref) ? DB::table('users')->where('id', $ref)->first(['id']) : DB::table('users')->where('email', mb_strtolower($ref))->first(['id']);

        return $row !== null ? (string) $row->id : null;
    }

    private function refuse(?object $copy, User $by, string $kind, string $table, ?string $userId, string $why): array
    {
        $id = $copy !== null ? $this->record($copy, $by, $kind, $table, $userId, 'failed', null, $why) : null;

        return ['id' => $id, 'status' => 'failed', 'error' => $why, 'result' => null];
    }

    private function record(object $copy, User $by, string $kind, string $table, ?string $userId, string $status, ?array $result, ?string $error): ?string
    {
        if (! Schema::hasTable('node_copy_drills')) {
            return null;
        }
        $id = (string) Str::uuid();
        DB::table('node_copy_drills')->insert([
            'id' => $id, 'copy_id' => (string) $copy->id, 'item_kind' => in_array($kind, self::KINDS, true) ? $kind : 'table',
            'table_name' => mb_substr($table, 0, 64), 'user_id' => $userId, 'status' => $status,
            'result' => $result !== null ? json_encode($result) : null, 'error' => $error !== null ? mb_substr($error, 0, 300) : null,
            'created_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
