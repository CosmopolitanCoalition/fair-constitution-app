<?php

namespace App\Services\Backup;

use App\Services\Matrix\Bridges\BridgeCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backup of the chat server's databases (the Matrix homeserver and its sign-in service).
 *
 * Two methods, chosen per database:
 *
 *   pg_dump  Used when the program is in the app container. One dump per database in directory
 *            format: one consistent snapshot, one compressed file per table, schema included.
 *            pg_dump streams rows, so memory use does not grow with the database. A stopped run
 *            loses the database it was on. The rows of each table are counted in the same snapshot,
 *            so a restore can compare them (`backup:restore-matrix`).
 *
 *   php      The fallback when pg_dump is absent or older than the server. Each table is read
 *            through a server-side cursor in bounded batches and written as gzip JSON lines.
 *            A stopped run loses the table it was on. Each table is one consistent snapshot, the
 *            tables together are not, and the schema is not included. Stop the chat server first
 *            when the fallback is the only method. Binary values are written as {"$bytea": base64}.
 *
 * Every file is sealed with the backup key of this box (SealedFolder) and named in the signed
 * manifest with its size and SHA-256.
 */
class MatrixBackup
{
    public function __construct(private readonly BackupStore $store, private readonly PgTools $pg) {}

    /** The pg_dump program, or null when the container has none. */
    public function pgDump(): ?string
    {
        return $this->pg->find('pg_dump');
    }

    /**
     * The databases to back up, by name, each with the connection that reaches it. A database that
     * is not on the server is listed under `absent`.
     *
     * W-1118: the database of each bridge to outside chats comes along. A box has a bridge only when its owner
     * started one, so a bridge with no database is left out and is not absent.
     *
     * @return array{present: array<string, string>, absent: list<string>}
     */
    public function sources(): array
    {
        $base = (string) config('backup.matrix.connection', 'pgsql');
        $cfg = (array) config("database.connections.$base", []);
        $present = [];
        $absent = [];
        $chat = (array) config('backup.matrix.databases', []);
        $bridges = array_diff(array_column(BridgeCatalog::SERVICES, 'database'), $chat);
        foreach ([...$chat, ...$bridges] as $db) {
            if (! preg_match('/^[A-Za-z0-9_]+$/', (string) $db)) {
                $absent[] = (string) $db;

                continue;
            }
            try {
                $there = ($cfg['driver'] ?? '') === 'pgsql' && DB::connection($base)->table('pg_database')->where('datname', $db)->exists();
            } catch (\Throwable) {
                $there = false;
            }
            if (! $there) {
                in_array($db, $bridges, true) || $absent[] = $db;

                continue;
            }
            config(["database.connections.backup_$db" => ['database' => $db, 'url' => null] + $cfg]);
            $present[$db] = "backup_$db";
        }

        return ['present' => $present, 'absent' => $absent];
    }

    /**
     * Writes one backup into $dir and returns its manifest. Work already finished in $dir is kept.
     *
     * @param  array<string, string>  $sources  database name => connection name
     * @param  callable(string, float, float): void|null  $progress  a line of text, units done, units in all
     * @param  string|null  $method  pg_dump, php, or null for the setting
     */
    public function dump(string $dir, array $sources, ?callable $progress = null, ?string $method = null, array $absent = []): array
    {
        $this->store->ensure($dir);
        $method ??= (string) config('backup.matrix.method', 'auto');
        $bin = $method === 'php' ? null : $this->pgDump();
        if ($method === 'pg_dump' && $bin === null) {
            throw new \RuntimeException('pg_dump is not in this container.');
        }
        $state = $this->store->readProgress($dir);
        $seal = SealedFolder::begin($state);
        $state += ['databases' => [], 'files' => []];
        foreach ($sources as $db => $connection) {
            if (isset($state['databases'][$db])) {
                continue;
            }
            $done = null;
            if ($bin !== null && DB::connection($connection)->getDriverName() === 'pgsql') {
                try {
                    $done = $this->dumpWithPgDump($bin, $db, $connection, $dir, $state, $progress, $seal);
                } catch (\RuntimeException $e) {
                    // A pg_dump older than the server refuses to run. With the automatic setting the PHP stream takes over.
                    if ($method !== 'auto' || ! str_contains($e->getMessage(), 'version mismatch')) {
                        throw $e;
                    }
                    $progress && $progress("$db: pg_dump is older than the server, reading rows through PHP", 0, 0);
                }
            }
            $done ??= $this->dumpWithPhp($db, $connection, $dir, $state, $progress, $seal);
            $state['databases'][$db] = $done;
            $this->store->writeProgress($dir, $state);
        }
        $manifest = [
            'kind' => 'matrix', 'made_at' => now()->toIso8601String(),
            'databases' => $state['databases'], 'absent' => array_values($absent), 'files' => $state['files'],
            'restore' => 'backup:restore-matrix opens this backup with its key. pg_dump folders hold the schema and the rows. php folders hold the rows only, one gzip JSON-lines file per table.',
        ];
        $manifest = $seal->sign($manifest);
        $this->store->writeManifest($dir, $manifest);

        return $manifest;
    }

    /** One database through pg_dump, into $dir/$db. Returns the facts for the manifest. */
    private function dumpWithPgDump(string $bin, string $db, string $connection, string $dir, array &$state, ?callable $progress, SealedFolder $seal): array
    {
        $cfg = (array) config("database.connections.$connection");
        $out = "$dir/$db";
        $this->store->remove("$out.part");
        $this->store->remove($out);
        // Files of an earlier, unfinished try at this database are gone now. The manifest must not name them.
        $state['files'] = array_filter($state['files'], fn ($k) => ! str_starts_with((string) $k, "$db/"), ARRAY_FILTER_USE_KEY);
        $tables = (int) DB::connection($connection)->table('information_schema.tables')->where('table_schema', 'public')->where('table_type', 'BASE TABLE')->count();
        $started = microtime(true);
        try {
            // The dump and the counts read one snapshot, so the counts are those of the dumped rows.
            $rows = $this->pg->inSnapshot(DB::connection($connection), function (string $snapshot) use ($bin, $cfg, $db, $connection, $out, $progress, $started, $tables) {
                $this->pg->run([$bin, '--format=directory', '--jobs='.$this->store->jobs(), '--compress=6', '--snapshot='.$snapshot, '--file='.$out.'.part'], $cfg, $db,
                    function () use ($progress, $out, $db, $started, $tables) {
                        $written = count(glob("$out.part/*.dat*") ?: []);
                        $progress && $progress(trans_choice('{1} :db: pg_dump has written :written of about :tables table file, :started|[2,*] :db: pg_dump has written :written of about :tables table files, :started', (int) $tables, ['db' => $db, 'written' => $written, 'tables' => $tables, 'started' => BackupStore::pace($started, min($written, $tables), max(1, $tables))]), min($written, $tables), max(1, $tables));
                    });

                return $this->pg->counts(DB::connection($connection));
            });
        } catch (\RuntimeException $e) {
            $this->store->remove("$out.part");
            throw $e;
        }
        rename("$out.part", $out);
        $bytes = 0;
        $count = 0;
        foreach (scandir($out) ?: [] as $name) {
            if (is_file("$out/$name")) {
                $bytes += (int) filesize("$out/$name");
                $state['files'] += $seal->put($dir, "$db/$name");
                $count++;
            }
        }
        $progress && $progress(sprintf('%s: pg_dump done, %d files, %d bytes, %.1fs', $db, $count, $bytes, microtime(true) - $started), 1, 1);

        return ['method' => 'pg_dump', 'format' => 'directory', 'tables' => $tables, 'files' => $count, 'bytes' => $bytes, 'rows' => array_sum($rows), 'table_rows' => $rows];
    }

    /** One database through PHP, one file per table under $dir/$db. A table finished earlier is kept. */
    private function dumpWithPhp(string $db, string $connection, string $dir, array &$state, ?callable $progress, SealedFolder $seal): array
    {
        $this->store->ensure("$dir/$db");
        $conn = DB::connection($connection);
        $names = $conn->getDriverName() === 'pgsql'
            ? $conn->table('information_schema.tables')->where('table_schema', 'public')->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all()
            : array_map(fn ($t) => (string) ($t['name'] ?? ''), Schema::connection($connection)->getTables());
        sort($names);
        $leftOut = array_values(array_filter($names, fn ($n) => ! preg_match('/^[A-Za-z0-9_]+$/', $n)));
        $names = array_values(array_diff($names, $leftOut));
        $batch = $this->store->batchRows();
        $started = microtime(true);
        foreach ($names as $i => $table) {
            $clear = "$db/$table.jsonl.gz";
            $path = $seal->stored($clear);
            if (! isset($state['files'][$path])) {
                $rows = $this->streamTable($conn, $table, "$dir/$clear", $batch);
                $state['files'][$path] = $seal->put($dir, $clear)[$path] + ['rows' => $rows];
                $this->store->writeProgress($dir, $state);
            }
            $progress && $progress(sprintf('%s.%s: %d rows, table %d of %d, %s', $db, $table, $state['files'][$path]['rows'], $i + 1, count($names), BackupStore::pace($started, $i + 1, count($names))), $i + 1, count($names));
        }
        $mine = array_filter($state['files'], fn ($k) => str_starts_with($k, "$db/"), ARRAY_FILTER_USE_KEY);

        return ['method' => 'php', 'format' => 'jsonl.gz', 'tables' => count($names), 'files' => count($mine),
            'bytes' => array_sum(array_column($mine, 'bytes')), 'rows' => array_sum(array_column($mine, 'rows')), 'left_out' => $leftOut, 'schema' => 'not included'];
    }

    /**
     * Writes every row of one table as gzip JSON lines and returns the row count. On Postgres the
     * rows come through a server-side cursor inside a read-only snapshot, $batch rows at a time,
     * so neither the server nor PHP holds the table in memory. The whole-database backup uses it too.
     */
    public function streamTable(\Illuminate\Database\Connection $conn, string $table, string $file, int $batch): int
    {
        $gz = gzopen("$file.part", 'wb6');
        $rows = 0;
        $write = function ($row) use ($gz, &$rows) {
            $line = [];
            foreach ((array) $row as $column => $value) {
                $line[$column] = is_resource($value) ? ['$bytea' => base64_encode((string) stream_get_contents($value))] : $value;
            }
            gzwrite($gz, json_encode($line, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
            $rows++;
        };
        try {
            if ($conn->getDriverName() === 'pgsql') {
                $conn->beginTransaction();
                try {
                    $conn->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    $conn->statement("DECLARE backup_rows NO SCROLL CURSOR FOR SELECT * FROM public.\"$table\"");
                    do {
                        $got = $conn->select('FETCH FORWARD '.$batch.' FROM backup_rows');
                        array_map($write, $got);
                    } while (count($got) === $batch);
                } finally {
                    $conn->rollBack();
                }
            } else {
                foreach ($conn->table($table)->cursor() as $row) {
                    $write($row);
                }
            }
        } finally {
            gzclose($gz);
        }
        rename("$file.part", $file);

        return $rows;
    }
}
