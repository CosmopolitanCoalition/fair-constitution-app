<?php

namespace App\Services\Backup;

use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tier 2 backup: the whole app database, without the simulated mass.
 *
 * The plan is read from the database catalog in one small query: every table with its estimated
 * row count and its size. No table is counted or scanned to make the plan. Each table then gets
 * one of three modes:
 *
 *   full      The table is written whole. This is every table under the size rule.
 *   people    The table is simulation scale and links to a person (it is `users`, or it has an
 *             indexed `user_id`). Only the rows of real people are written, read by that index.
 *   left_out  The table is simulation scale and has no link to a person, or the app fills it
 *             again by itself. It is named in the manifest with its size and the reason.
 *
 * The size rule: a table is simulation scale when the catalog estimates `mass_rows` rows or more,
 * or when it is larger than `mass_bytes`. The second number comes from the free space of the
 * backup disk when it is not set. The operator can name a large table to write it whole.
 *
 * The unit of work is one table. A finished table is recorded, so a stopped run loses the table
 * it was on. Tables are taken from both ends of the size order in turn: the largest, the smallest,
 * the next largest. A fault in a large table and a fault in a small one both show early.
 *
 * Two methods write a full table. pg_dump writes one custom-format file per table, and the schema
 * as two SQL files. Without pg_dump, rows go through a server-side cursor in bounded batches as
 * gzip JSON lines, and the schema is not included. Each table is one consistent snapshot. The
 * tables together are not one snapshot. The rows of a table are counted in the snapshot of its
 * dump, so `backup:restore-database` can compare them.
 *
 * Every file is sealed with the backup key of this box and the manifest is signed (SealedFolder).
 */
class DatabaseBackup
{
    public function __construct(
        private readonly BackupStore $store,
        private readonly PeopleBackup $people,
        private readonly MatrixBackup $streams,
        private readonly PgTools $pg,
    ) {}

    /** Estimated rows from which a table is simulation scale. */
    public function massRows(): int
    {
        return max(1, (int) (config('backup.database.mass_rows') ?: 1000000));
    }

    /** Bytes from which a table is simulation scale: the setting, else one eighth of the free backup disk, never under 256 MB. */
    public function massBytes(string $dir): int
    {
        if ((int) config('backup.database.mass_bytes') > 0) {
            return (int) config('backup.database.mass_bytes');
        }
        while (! is_dir($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }
        $free = (float) (@disk_free_space($dir) ?: 0);

        return (int) max(256 * 1048576, $free / 8);
    }

    /**
     * Every table of the app database with its estimated rows and its bytes. On Postgres both come
     * from the catalog, which the server keeps up to date, so no table is read. Tables that belong
     * to an extension are not listed. Other databases are development fixtures: there the rows are
     * counted.
     *
     * @return array<string, array{rows: int, bytes: int}>
     */
    public function catalog(): array
    {
        $out = [];
        if (DB::getDriverName() === 'pgsql') {
            $rows = DB::select(
                "SELECT c.relname AS name, GREATEST(c.reltuples, 0)::bigint AS est_rows, pg_table_size(c.oid) AS bytes
                 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'public' AND c.relkind = 'r'
                   AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
                 ORDER BY c.relname"
            );
            foreach ($rows as $row) {
                $out[(string) $row->name] = ['rows' => (int) $row->est_rows, 'bytes' => (int) $row->bytes];
            }

            return $out;
        }
        foreach (Schema::getTables() as $table) {
            $name = (string) ($table['name'] ?? '');
            if (preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                $out[$name] = ['rows' => (int) DB::table($name)->count(), 'bytes' => (int) ($table['size'] ?? 0)];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The mode of every table for a backup written under $dir.
     *
     * @param  list<string>  $include  large tables to write whole
     * @param  list<string>  $exclude  tables to leave out
     * @return array{mass_rows: int, mass_bytes: int, tables: array<string, array{rows: int, bytes: int, mode: string, why: string}>}
     */
    public function plan(string $dir, array $include = [], array $exclude = []): array
    {
        $linked = array_flip(['users', ...$this->people->tables()['included']]);
        $skip = array_flip((array) config('backup.database.skip', []));
        $massRows = $this->massRows();
        $massBytes = $this->massBytes($dir);
        $tables = [];
        foreach ($this->catalog() as $name => $size) {
            $mass = $size['rows'] >= $massRows || $size['bytes'] >= $massBytes;
            if (! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                [$mode, $why] = ['left_out', __('The name has characters a file name cannot take.')];
            } elseif (in_array($name, $exclude, true)) {
                [$mode, $why] = ['left_out', __('Left out on request.')];
            } elseif (in_array($name, $include, true)) {
                [$mode, $why] = ['full', __('Written whole on request.')];
            } elseif (isset($skip[$name])) {
                [$mode, $why] = ['left_out', __('The app fills this table again by itself.')];
            } elseif (! $mass) {
                [$mode, $why] = ['full', __('Under the size rule.')];
            } elseif (isset($linked[$name])) {
                [$mode, $why] = ['people', __('Simulation scale. Only the rows of real people are written.')];
            } else {
                [$mode, $why] = ['left_out', __('Simulation scale, with no link to a person.')];
            }
            $tables[$name] = $size + ['mode' => $mode, 'why' => $why];
        }

        return ['mass_rows' => $massRows, 'mass_bytes' => $massBytes, 'tables' => $tables];
    }

    /**
     * Writes one backup into $dir and returns its manifest. Tables already finished in $dir are
     * kept. A continued run uses the plan of the run that began the folder, so the set of tables
     * stays the same.
     *
     * @param  array{mass_rows: int, mass_bytes: int, tables: array<string, array<string, mixed>>}  $plan
     * @param  callable(string): void|null  $progress  one line of text
     * @param  string|null  $method  pg_dump, php, or null for the setting
     */
    public function dump(string $dir, array $plan, ?callable $progress = null, ?string $method = null): array
    {
        $this->store->ensure("$dir/tables");
        $this->store->ensure("$dir/people");
        $state = $this->store->readProgress($dir);
        $seal = SealedFolder::begin($state);
        $state += ['plan' => null, 'schema' => null, 'tables' => [], 'files' => []];
        if ($state['plan'] === null) {
            $state['plan'] = $plan;
            $this->store->writeProgress($dir, $state);
        }
        $plan = $state['plan'];
        $method ??= (string) config('backup.database.method', 'auto');
        $bin = $method === 'php' || DB::getDriverName() !== 'pgsql' ? null : $this->streams->pgDump();
        if ($method === 'pg_dump' && $bin === null) {
            throw new \RuntimeException('pg_dump is not in this container, or this database is not Postgres.');
        }

        // The schema, as the part to load before the rows and the part to load after them.
        if ($bin !== null && $state['schema'] === null) {
            try {
                foreach (['pre-data' => 'schema-pre.sql', 'post-data' => 'schema-post.sql'] as $section => $file) {
                    $this->pgDump($bin, ['--section='.$section], "$dir/$file", null);
                    $state['files'] = $seal->put($dir, $file) + $state['files'];
                }
                $state['schema'] = ['schema-pre.sql', 'schema-post.sql'];
                $this->store->writeProgress($dir, $state);
                $progress && $progress('schema: written');
            } catch (\RuntimeException $e) {
                $bin = $this->fallBack($e, $method, $progress);
            }
        }

        // The work, weighed by bytes. A table written for real people only is small whatever its size.
        $weights = [];
        foreach ($plan['tables'] as $name => $info) {
            if ($info['mode'] !== 'left_out') {
                $weights[(string) $name] = $info['mode'] === 'people' ? 1 : max(1, (int) $info['bytes']);
            }
        }
        $total = max(1, array_sum($weights));
        $doneWeight = 0;
        $startWeight = array_sum(array_intersect_key($weights, $state['tables']));
        $started = microtime(true);
        $n = 0;
        foreach ($this->fromBothEnds($weights) as $name) {
            $n++;
            if (isset($state['tables'][$name])) {
                continue;
            }
            $info = $plan['tables'][$name];
            $fact = null;
            $tick = fn (int $bytes) => $progress && $progress(sprintf('  %s: %d bytes written, %.0fs', $name, $bytes, microtime(true) - $started));
            if ($info['mode'] === 'people') {
                $path = "people/$name.jsonl.gz";
                $fact = ['method' => 'php', 'rows' => $this->people->dumpTable($name, "$dir/$path")['rows']];
            } elseif ($bin !== null) {
                $path = "tables/$name.dump";
                try {
                    $rows = $this->pg->inSnapshot(DB::connection(), function (string $snapshot) use ($bin, $name, $dir, $path, $tick) {
                        $this->pgDump($bin, ['--format=custom', '--compress=6', '--data-only', '--snapshot='.$snapshot, '--table=public."'.$name.'"'], "$dir/$path", $tick);

                        return $this->pg->counts(DB::connection(), [$name])[$name];
                    });
                    $fact = ['method' => 'pg_dump', 'rows' => $rows];
                } catch (\RuntimeException $e) {
                    $bin = $this->fallBack($e, $method, $progress);
                }
            }
            if ($fact === null) {
                $path = "tables/$name.jsonl.gz";
                $fact = ['method' => 'php', 'rows' => $this->streams->streamTable(DB::connection(), $name, "$dir/$path", $this->store->batchRows())];
            }
            $sealed = $seal->put($dir, $path);
            $state['files'] = $sealed + $state['files'];
            $path = (string) array_key_first($sealed);
            $state['tables'][$name] = $fact + ['mode' => $info['mode'], 'file' => $path, 'estimated_rows' => (int) $info['rows'], 'table_bytes' => (int) $info['bytes']];
            $this->store->writeProgress($dir, $state);
            $doneWeight += $weights[$name];
            $progress && $progress(trans_choice('{1} :name: :value, :value_2, :bytes byte in the file, table :count of :count_2, :started|[2,*] :name: :value, :value_2, :bytes bytes in the file, table :count of :count_2, :started', (int) $state['files'][$path]['bytes'], ['name' => $name, 'value' => $info['mode'] === 'people' ? __('real people only') : __('whole'), 'value_2' => trans_choice('{1} :count row|[2,*] :count rows', (int) $fact['rows'], ['count' => $fact['rows']]), 'bytes' => $state['files'][$path]['bytes'], 'count' => $n, 'count_2' => count($weights), 'started' => BackupStore::pace($started, $doneWeight, $total - $startWeight)]));
        }

        $leftOut = [];
        foreach ($plan['tables'] as $name => $info) {
            if ($info['mode'] === 'left_out') {
                $leftOut[$name] = ['estimated_rows' => (int) $info['rows'], 'table_bytes' => (int) $info['bytes'], 'why' => $info['why']];
            }
        }
        $manifest = [
            'kind' => 'database', 'made_at' => now()->toIso8601String(),
            'rule' => ['mass_rows' => $plan['mass_rows'], 'mass_bytes' => $plan['mass_bytes'], 'real_people' => RealPeople::PREDICATE],
            'schema' => $state['schema'] ?? 'not included',
            'written' => $state['tables'], 'left_out' => $leftOut, 'files' => $state['files'],
            'restore' => 'backup:restore-database opens this backup with its key and does these steps. Into an empty database: load schema-pre.sql, then each tables/*.dump with pg_restore --data-only, then the gzip JSON-lines files '
                .'(one row per line), then schema-post.sql. Tables under people/ hold the rows of real people only. Rows in other tables that point at a '
                .'simulated person have no match after a restore, so a rule in schema-post.sql that needs the match can fail for that table.',
        ];
        $manifest = $seal->sign($manifest);
        $this->store->writeManifest($dir, $manifest);

        return $manifest;
    }

    /**
     * The order of work: the largest table, the smallest, the next largest, and so on.
     *
     * @param  array<string, int>  $weights
     * @return list<string>
     */
    public function fromBothEnds(array $weights): array
    {
        $names = array_keys($weights);
        usort($names, fn ($a, $b) => [$weights[$b], $a] <=> [$weights[$a], $b]);
        $order = [];
        while ($names) {
            $order[] = array_shift($names);
            if ($names) {
                $order[] = array_pop($names);
            }
        }

        return $order;
    }

    /**
     * Runs pg_dump against the app database into $file. While it runs, $tick gets the bytes
     * written so far, about every five seconds.
     *
     * @param  list<string>  $args
     * @param  callable(int): mixed|null  $tick
     */
    private function pgDump(string $bin, array $args, string $file, ?callable $tick): void
    {
        $cfg = (array) config('database.connections.'.DB::getDefaultConnection());
        @unlink("$file.part");
        try {
            $this->pg->run([$bin, ...$args, '--file='.$file.'.part'], $cfg, (string) ($cfg['database'] ?? ''), $tick === null ? null : function () use ($tick, $file) {
                clearstatcache();
                $tick((int) @filesize("$file.part"));
            });
        } catch (\RuntimeException $e) {
            @unlink("$file.part");
            throw $e;
        }
        rename("$file.part", $file);
    }

    /**
     * A pg_dump older than the server refuses to run. With the automatic setting the PHP stream
     * takes over for the rest of the run. Any other failure stops the run.
     */
    private function fallBack(\RuntimeException $e, string $method, ?callable $progress): ?string
    {
        if ($method !== 'auto' || ! str_contains($e->getMessage(), 'version mismatch')) {
            throw $e;
        }
        $progress && $progress('pg_dump is older than the server. Rows are read through PHP, and the schema is not included.');

        return null;
    }
}
