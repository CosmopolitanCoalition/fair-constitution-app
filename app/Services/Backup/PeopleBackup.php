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
 * Each file is sealed with the backup key and the manifest is signed with it (BackupSeal).
 * Households, which have no `user_id`, are read through the memberships of real people.
 */
class PeopleBackup
{
    private const PEOPLE = 200;

    /**
     * Tables without a user_id column that real people's rows need (see parentTables). A "through"
     * table is read through the rows of a child table that names it. An "owner" table is read by
     * an owner type and an owner id that is a real person. An "all" table is small, holds no person's
     * column and is read whole.
     */
    private const PARENTS = [
        'households' => ['through', 'household_members', 'household_id'],
        'credential_owner_keys' => ['owner', 'owner_type', 'user', 'owner_id'],
        // W-0837: each person's half of the box setup (scope 'person', subject the user id). A restore
        // brings it back, so the setup shows done for every step the backup holds.
        'setup_progress' => ['owner', 'scope', 'person', 'subject'],
        // W-1113: a conversation of a shared assistant names no person, and the messages of the people in it need
        // it. The assistants, their sealed memories and the people of a sensitive matter are written by hand only.
        'assistant_conversations' => ['through', 'assistant_messages', 'conversation_id'],
        'assistants' => ['all'],
        'assistant_session_memories' => ['all'],
        'assistant_conversation_people' => ['all'],
        // W-1113: whether a room asks every member about its assistants. The seats and the answers name a person, so they are in by themselves.
        'room_assistant_rules' => ['all'],
        // W-1115: the request a person signed holds the SHA-256 of the signed PDF. The PDF itself is in the files backup.
        'signature_requests' => ['through', 'signature_request_signers', 'request_id'],
    ];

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
     * so a stopped run continues where it ended. Every table file is sealed with the backup key of
     * this box (BackupSeal) and the manifest is signed with it. The key is not written into $dir.
     *
     * @param  callable(string, int): void|null  $progress  called after each table with its name and row count
     */
    public function dump(string $dir, ?callable $progress = null): array
    {
        $key = BackupSeal::configuredKey();
        if ($key === null) {
            throw new \RuntimeException(__('Set APP_KEY or BACKUP_SEAL_KEY first. The backup is sealed with it.'));
        }
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('Cannot make the backup folder: :dir', ['dir' => $dir]));
        }
        $tables = $this->tables();
        // A stopped run of this backup left its backup id and its finished tables. A run of the older,
        // unsealed form left no backup id: it starts again.
        $state = is_file("$dir/progress.json") ? (json_decode((string) file_get_contents("$dir/progress.json"), true) ?: []) : [];
        $backupId = is_string($state['#backup_id'] ?? null) && ($state['#key_id'] ?? null) === BackupSeal::keyId($key) ? $state['#backup_id'] : null;
        $done = $backupId !== null && is_array($state['tables'] ?? null) ? $state['tables'] : [];
        $backupId ??= BackupSeal::newBackupId();
        $parents = $this->parentTables();
        foreach (['users', ...array_keys($parents), ...array_values(array_diff($tables['included'], array_keys($parents)))] as $table) {
            if (isset($done[$table])) {
                continue;
            }
            $done[$table] = $this->dumpSealed($table, "$dir/$table.jsonl.gz", $key, BackupSeal::label($backupId, $table), $parents[$table] ?? null);
            file_put_contents("$dir/progress.json", json_encode(['#backup_id' => $backupId, '#key_id' => BackupSeal::keyId($key), 'tables' => $done]));
            $progress && $progress($table, $done[$table]['rows']);
        }
        $manifest = ['made_at' => now()->toIso8601String(), 'rule' => RealPeople::PREDICATE, 'people' => $done['users']['rows'] ?? 0,
            'tables' => $done, 'left_out' => $tables['left_out'], 'seal' => BackupSeal::facts($key, $backupId)];
        $manifest = BackupSeal::signManifest($manifest, $key);
        file_put_contents("$dir/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT));
        @unlink("$dir/progress.json");
        app(BackupStore::class)->handOver($dir);

        return $manifest;
    }

    /**
     * Tables without a user_id column that real people's rows need: each is read through a child
     * table that has one. A household is read through the memberships of real people, so a restore
     * brings back each household with its members.
     *
     * The owner keys of real people are read too: without them a restored credential does not open.
     *
     * @return array<string, list<string>>  table => its rule from PARENTS
     */
    public function parentTables(): array
    {
        $out = [];
        foreach (self::PARENTS as $table => $rule) {
            $ok = Schema::hasTable($table) && ($rule[0] === 'all' || ($rule[0] === 'through'
                ? Schema::hasTable($rule[1]) && Schema::hasColumn($rule[1], $rule[2]) && Schema::hasColumn($rule[1], 'user_id')
                : Schema::hasColumn($table, $rule[1]) && Schema::hasColumn($table, $rule[3])));
            if ($ok) {
                $out[$table] = $rule;
            }
        }

        return $out;
    }

    /**
     * Writes the rows of real people of one table into a sealed file. With a "through" rule the rows
     * are those the people's rows in the child table name, each written once. With an "owner" rule
     * the rows are those owned by the people, read by the owner index.
     *
     * @param  list<string>|null  $parent  the table's rule from PARENTS
     * @return array{rows: int, sha256: string, bytes: int}
     */
    private function dumpSealed(string $table, string $file, string $key, string $label, ?array $parent): array
    {
        $writer = BackupSeal::writer($file, $key, $label);
        $encode = fn ($row) => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($parent !== null && $parent[0] === 'all') {
            foreach (DB::table($table)->orderBy('id')->cursor() as $row) {
                $writer->line($encode($row));
            }
        } elseif ($parent !== null && $parent[0] === 'owner') {
            [, $typeColumn, $type, $idColumn] = $parent;
            RealPeople::chunks(self::PEOPLE, function ($people) use ($table, $typeColumn, $type, $idColumn, $writer, $encode) {
                foreach (DB::table($table)->where($typeColumn, $type)->whereIn($idColumn, $people->pluck('id')->all())->cursor() as $row) {
                    $writer->line($encode($row));
                }
            });
        } elseif ($parent !== null) {
            [, $child, $column] = $parent;
            $ids = [];
            RealPeople::chunks(self::PEOPLE, function ($people) use ($child, $column, &$ids) {
                foreach (DB::table($child)->whereIn('user_id', $people->pluck('id')->all())->whereNotNull($column)->pluck($column) as $id) {
                    $ids[(string) $id] = true;
                }
            });
            foreach (array_chunk(array_keys($ids), self::PEOPLE) as $chunk) {
                foreach (DB::table($table)->whereIn('id', $chunk)->orderBy('id')->cursor() as $row) {
                    $writer->line($encode($row));
                }
            }
        } else {
            RealPeople::chunks(self::PEOPLE, function ($people) use ($table, $writer, $encode) {
                $ids = $people->pluck('id')->all();
                $q = $table === 'users' ? DB::table('users')->whereIn('id', $ids) : DB::table($table)->whereIn('user_id', $ids);
                foreach ($q->cursor() as $row) {
                    $writer->line($encode($row));
                }
            });
        }
        $rows = $writer->close();

        return ['rows' => $rows, 'sha256' => hash_file('sha256', $file), 'bytes' => (int) filesize($file)];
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
            return [__('No manifest in this folder.')];
        }
        $bad = [];
        // A sealed backup is checked with the backup key of this box: the signed list of files first,
        // then every frame of every file as it is read below.
        $key = null;
        if (BackupSeal::isSealed($m)) {
            $key = BackupSeal::configuredKey();
            $problem = $key === null ? __('No backup key is set on this box. Set APP_KEY or BACKUP_SEAL_KEY.') : BackupSeal::checkManifest($m, $key);
            if ($problem !== null) {
                return [$problem];
            }
        }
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
                    $bad[] = __(':table: file is missing.', ['table' => $table]);

                    continue;
                }
                if (hash_file('sha256', $file) !== $want['sha256']) {
                    $bad[] = __(':table: file does not match its hash.', ['table' => $table]);

                    continue;
                }
                if ($pg) {
                    DB::statement("CREATE TABLE $scratch.\"$table\" (LIKE public.\"$table\" INCLUDING DEFAULTS)");
                }
                $rows = 0;
                $batch = [];
                try {
                    foreach (BackupSeal::tableLines($dir, (string) $table, $m, $key) as $line) {
                        $rows++;
                        if ($pg) {
                            $batch[] = json_decode($line, true);
                            if (count($batch) === 200) {
                                DB::table("$scratch.$table")->insert($batch);
                                $batch = [];
                            }
                        }
                    }
                } catch (\RuntimeException $e) {
                    $bad[] = "$table: ".$e->getMessage();

                    continue;
                }
                if ($pg && $batch) {
                    DB::table("$scratch.$table")->insert($batch);
                }
                $loaded = $pg ? DB::table("$scratch.$table")->count() : $rows;
                if ($rows !== (int) $want['rows'] || $loaded !== (int) $want['rows']) {
                    $bad[] = $pg
                        ? trans_choice('{1} :table: expected :rows row, file has :in_file, restore has :loaded.|[2,*] :table: expected :rows rows, file has :in_file, restore has :loaded.', (int) $want['rows'], ['table' => $table, 'rows' => $want['rows'], 'in_file' => $rows, 'loaded' => $loaded])
                        : trans_choice('{1} :table: expected :rows row, file has :in_file.|[2,*] :table: expected :rows rows, file has :in_file.', (int) $want['rows'], ['table' => $table, 'rows' => $want['rows'], 'in_file' => $rows]);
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
