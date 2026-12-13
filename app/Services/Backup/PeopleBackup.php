<?php

namespace App\Services\Backup;

use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tier 1 backup: the rows that belong to real people.
 *
 * A table is included when it has a `user_id` column and an index that starts with it, so a dump
 * reads by index and never scans a table that holds simulated people. Tables with a `user_id` and
 * no such index are named in the manifest as left out. Each table is written as gzip JSON lines,
 * one batch of people at a time, with a row count and a SHA-256 in `manifest.json`.
 */
class PeopleBackup
{
    private const PEOPLE = 200;

    /** @return array{included: list<string>, left_out: list<string>} */
    public function tables(): array
    {
        if (DB::getDriverName() !== 'pgsql') {
            $all = array_values(array_filter(array_map(fn ($t) => (string) ($t['name'] ?? ''), Schema::getTables()), fn ($t) => $t !== 'users' && Schema::hasColumn($t, 'user_id')));
            sort($all);

            return ['included' => $all, 'left_out' => []];
        }
        $has = DB::table('information_schema.columns')->where('table_schema', 'public')->where('column_name', 'user_id')->orderBy('table_name')->pluck('table_name')->all();
        $indexed = DB::table('pg_indexes')->where('schemaname', 'public')->whereIn('tablename', $has)
            ->whereRaw("indexdef ~ '\\((\")?user_id(\")?[,)]'")->distinct()->pluck('tablename')->all();
        $views = DB::table('information_schema.views')->where('table_schema', 'public')->pluck('table_name')->all();
        $has = array_values(array_diff($has, $views));

        return ['included' => array_values(array_intersect($has, $indexed)), 'left_out' => array_values(array_diff($has, $indexed))];
    }

    /**
     * Writes one backup into $dir and returns its manifest. A table already finished in $dir is kept,
     * so a stopped run continues where it ended.
     *
     * @param  callable(string, int): void|null  $progress  called after each table with its name and row count
     */
    public function dump(string $dir, ?callable $progress = null): array
    {
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot make the backup folder: $dir");
        }
        $tables = $this->tables();
        $done = is_file("$dir/progress.json") ? (json_decode((string) file_get_contents("$dir/progress.json"), true) ?: []) : [];
        foreach (['users', ...$tables['included']] as $table) {
            if (isset($done[$table])) {
                continue;
            }
            $done[$table] = $this->dumpTable($table, "$dir/$table.jsonl.gz");
            file_put_contents("$dir/progress.json", json_encode($done));
            $progress && $progress($table, $done[$table]['rows']);
        }
        $manifest = ['made_at' => now()->toIso8601String(), 'rule' => RealPeople::PREDICATE, 'people' => $done['users']['rows'] ?? 0,
            'tables' => $done, 'left_out' => $tables['left_out']];
        file_put_contents("$dir/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT));
        @unlink("$dir/progress.json");
        app(BackupStore::class)->handOver($dir);

        return $manifest;
    }

    /**
     * Writes the rows of real people of one table as gzip JSON lines. The whole-database backup
     * uses it too, for a table too large to write whole.
     *
     * @return array{rows: int, sha256: string, bytes: int}
     */
    public function dumpTable(string $table, string $file): array
    {
        $gz = gzopen("$file.part", 'wb6');
        $rows = 0;
        RealPeople::chunks(self::PEOPLE, function ($people) use ($table, $gz, &$rows) {
            $ids = $people->pluck('id')->all();
            $q = $table === 'users' ? DB::table('users')->whereIn('id', $ids) : DB::table($table)->whereIn('user_id', $ids);
            foreach ($q->cursor() as $row) {
                gzwrite($gz, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
                $rows++;
            }
        });
        gzclose($gz);
        rename("$file.part", $file);

        return ['rows' => $rows, 'sha256' => hash_file('sha256', $file), 'bytes' => (int) filesize($file)];
    }

    /**
     * Checks a backup: each file matches its hash and row count. With $restore, each table is also
     * loaded into a scratch schema and counted there, then the schema is dropped.
     *
     * @return list<string> problems found; empty when the backup is good
     */
    public function verify(string $dir, bool $restore = false): array
    {
        $m = json_decode((string) @file_get_contents("$dir/manifest.json"), true);
        if (! is_array($m) || ! is_array($m['tables'] ?? null)) {
            return ['No manifest in this folder.'];
        }
        $bad = [];
        $scratch = 'backup_check';
        $pg = $restore && DB::getDriverName() === 'pgsql';
        if ($pg) {
            DB::statement("DROP SCHEMA IF EXISTS $scratch CASCADE");
            DB::statement("CREATE SCHEMA $scratch");
        }
        try {
            foreach ($m['tables'] as $table => $want) {
                $file = "$dir/$table.jsonl.gz";
                if (! preg_match('/^[a-z0-9_]+$/', (string) $table) || ! is_file($file)) {
                    $bad[] = "$table: file is missing.";

                    continue;
                }
                if (hash_file('sha256', $file) !== $want['sha256']) {
                    $bad[] = "$table: file does not match its hash.";

                    continue;
                }
                if ($pg) {
                    DB::statement("CREATE TABLE $scratch.\"$table\" (LIKE public.\"$table\" INCLUDING DEFAULTS)");
                }
                $gz = gzopen($file, 'rb');
                $rows = 0;
                $batch = [];
                while (($line = gzgets($gz)) !== false) {
                    $rows++;
                    if ($pg) {
                        $batch[] = json_decode($line, true);
                        if (count($batch) === 200) {
                            DB::table("$scratch.$table")->insert($batch);
                            $batch = [];
                        }
                    }
                }
                gzclose($gz);
                if ($pg && $batch) {
                    DB::table("$scratch.$table")->insert($batch);
                }
                $loaded = $pg ? DB::table("$scratch.$table")->count() : $rows;
                if ($rows !== (int) $want['rows'] || $loaded !== (int) $want['rows']) {
                    $bad[] = "$table: expected {$want['rows']} rows, file has $rows".($pg ? ", restore has $loaded" : '').'.';
                }
            }
        } finally {
            if ($pg) {
                DB::statement("DROP SCHEMA IF EXISTS $scratch CASCADE");
            }
        }

        return $bad;
    }

    /** Removes backup folders beyond the newest $keep. Returns how many it removed. */
    public function prune(string $root, int $keep): int
    {
        $dirs = array_values(array_filter(glob(rtrim($root, '/').'/*', GLOB_ONLYDIR) ?: [], fn ($d) => is_file("$d/manifest.json")));
        sort($dirs);
        $gone = 0;
        foreach (array_slice($dirs, 0, max(0, count($dirs) - max(1, $keep))) as $d) {
            array_map('unlink', glob("$d/*") ?: []);
            $gone += (int) @rmdir($d);
        }

        return $gone;
    }
}
