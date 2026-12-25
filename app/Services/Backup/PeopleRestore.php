<?php

namespace App\Services\Backup;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restore of a people backup (the tier 1 backup that `backup:people` writes).
 *
 * Every restore first checks each file against the hash in the manifest. A backup that fails the
 * check is not read further and nothing is written.
 *
 * Two places can receive the rows:
 *
 *   A scratch place. On Postgres it is a schema of its own. On other databases it is a set of
 *   tables named `<scratch>__<table>`. Each table is made in the shape of the live table and
 *   filled in bounded batches. The place holds a small progress table. A batch and its progress
 *   line are saved together, so a stopped run continues at the next batch and loads no row twice.
 *   The live tables are only read for their shape.
 *
 *   The live tables. The restore counts first how many rows of the backup are in the live tables
 *   already. With the mode `new` it refuses when any row is there, and writes nothing. The mode
 *   `missing` adds only the rows that are absent. The mode `overwrite` replaces the rows that are
 *   there. A table whose rows need another table first is tried again after the others.
 *
 * Rows are read from the files one batch at a time. The live tables are read by primary key or by
 * the `user_id` index, one batch of keys at a time. No query reads a whole table.
 */
class PeopleRestore
{
    public const PROGRESS = 'restore_progress';

    public const MODES = ['new', 'missing', 'overwrite'];

    /** Names that belong to the database or to its extensions. A scratch place never takes one. */
    private const RESERVED = ['public', 'information_schema', 'topology', 'tiger', 'tiger_data', 'main', 'temp'];

    private float $started = 0.0;

    private int $rowsDone = 0;

    private int $rowsTotal = 1;

    /** The backup key given for this restore. Null: the backup key of this box (BackupSeal::configuredKey). */
    private ?string $key = null;

    /** True when an old backup without a seal may be restored. */
    private bool $allowUnsealed = false;

    public function __construct(private readonly BackupStore $store) {}

    /**
     * Sets the backup key for this restore, and whether an old unsealed backup is accepted. The key
     * comes from the operator or from the box's settings, never from the backup folder.
     */
    public function useKey(?string $key, bool $allowUnsealed = false): static
    {
        $this->key = $key;
        $this->allowUnsealed = $allowUnsealed;

        return $this;
    }

    /**
     * Checks that the folder holds a people backup and that every file matches its hash.
     *
     * @param  callable(string, int, int): void|null  $progress  path, files checked, files in all
     * @return list<string> problems found; empty when the backup is good
     */
    public function verify(string $dir, ?callable $progress = null): array
    {
        $m = $this->store->manifest($dir);
        if ($m === null || ! is_array($m['tables'] ?? null) || $m['tables'] === []) {
            return [__('No people backup in this folder.')];
        }
        $problems = $this->store->check($dir, $progress);
        if ($problems) {
            return $problems;
        }
        if (! BackupSeal::isSealed($m)) {
            return $this->allowUnsealed ? [] : [__('This backup has no seal, so a change to it cannot be found. Restore it only when you know where it came from, with --unsealed.')];
        }
        $key = $this->key();
        if ($key === null) {
            return [__('No backup key. Give the key of the box that made the backup.')];
        }
        $problem = BackupSeal::checkManifest($m, $key);
        if ($problem !== null) {
            return [$problem];
        }
        // Every frame of every file is opened once before any row is written.
        foreach ($m['tables'] as $table => $info) {
            $table = (string) $table;
            if (! preg_match('/^[a-z0-9_]+$/', $table)) {
                $problems[] = __(':table: the table name is not allowed.', ['table' => $table]);

                continue;
            }
            $lines = 0;
            try {
                foreach (BackupSeal::tableLines($dir, $table, $m, $key) as $line) {
                    $lines++;
                }
            } catch (\RuntimeException $e) {
                $problems[] = $e->getMessage();

                continue;
            }
            if ($lines !== (int) ($info['rows'] ?? -1)) {
                $problems[] = trans_choice('{1} :table: the backup names :rows row, the sealed file holds :lines.|[2,*] :table: the backup names :rows rows, the sealed file holds :lines.', (int) $info['rows'], ['table' => $table, 'rows' => $info['rows'], 'lines' => $lines]);
            }
        }

        return $problems;
    }

    private function key(): ?string
    {
        return $this->key ?? BackupSeal::configuredKey();
    }

    /**
     * Loads a backup into a scratch place and counts each table there.
     *
     * @param  bool  $fresh  empty a scratch place that an earlier restore made, then load again
     * @param  callable(string): void|null  $progress  one line of text after each batch
     * @return array{problems: list<string>, tables: array<string, array{want: int, read: int, loaded: int}>, skipped: list<string>}
     */
    public function toScratch(string $dir, string $scratch, bool $fresh = false, ?callable $progress = null): array
    {
        $this->nameOk($scratch);
        $out = ['problems' => $this->verify($dir), 'tables' => [], 'skipped' => []];
        if ($out['problems']) {
            return $out;
        }
        [$load, $out['skipped']] = $this->plan($dir);
        $this->openScratch($scratch, $fresh, basename($dir).' '.(string) ($this->store->manifest($dir)['made_at'] ?? ''));
        $this->begin($load);
        $tracker = $this->target($scratch, self::PROGRESS);
        foreach ($load as $table => $want) {
            $state = DB::table($tracker)->where('table_name', $table)->first();
            $name = $this->target($scratch, $table);
            if (! $state) {
                DB::statement($this->pg()
                    ? "CREATE TABLE IF NOT EXISTS \"$scratch\".\"$table\" (LIKE public.\"$table\" INCLUDING DEFAULTS)"
                    : "CREATE TABLE IF NOT EXISTS \"{$scratch}__$table\" AS SELECT * FROM \"$table\" WHERE 0");
                DB::table($tracker)->insert(['table_name' => $table, 'lines_done' => 0, 'done' => 0]);
            }
            $lines = (int) ($state?->lines_done ?? 0);
            $this->rowsDone += $lines;
            if (! (int) ($state?->done ?? 0)) {
                $columns = array_flip(Schema::getColumnListing($table));
                foreach ($this->batches($dir, $table, $lines, $this->batchSize(count($columns)), $columns) as [$rows, $line]) {
                    // The rows and the progress line are saved together.
                    DB::transaction(function () use ($name, $tracker, $table, $rows, $line) {
                        $rows && DB::table($name)->insert($rows);
                        DB::table($tracker)->where('table_name', $table)->update(['lines_done' => $line]);
                    });
                    $this->tell($progress, $table, $line, $want, $line - $lines);
                    $lines = $line;
                }
                DB::table($tracker)->where('table_name', $table)->update(['done' => 1]);
            }
            // The scratch table holds rows of real people only, so this count is small.
            $loaded = (int) DB::table($name)->count();
            $out['tables'][$table] = ['want' => $want, 'read' => $lines, 'loaded' => $loaded];
            if ($lines !== $want || $loaded !== $want) {
                $out['problems'][] = trans_choice('{1} :table: the backup names :want row, the file has :lines lines, the scratch table has :loaded rows.|[2,*] :table: the backup names :want rows, the file has :lines lines, the scratch table has :loaded rows.', (int) $want, ['table' => $table, 'want' => $want, 'lines' => $lines, 'loaded' => $loaded]);
            }
        }

        return $out;
    }

    /**
     * Loads a backup into the live tables.
     *
     * @param  string  $mode  new (refuse when a row is there already), missing (add absent rows only) or overwrite
     * @param  callable(string): void|null  $progress  one line of text after each batch
     * @return array{problems: list<string>, refused: bool, present: array<string, int>, tables: array<string, array{want: int, read: int, written: int, kept: int}>, skipped: list<string>}
     */
    public function toLive(string $dir, string $mode = 'new', ?callable $progress = null): array
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException(__('Unknown restore mode: :mode', ['mode' => $mode]));
        }
        $out = ['problems' => $this->verify($dir), 'refused' => false, 'present' => [], 'tables' => [], 'skipped' => []];
        if ($out['problems']) {
            return $out;
        }
        [$load, $out['skipped']] = $this->plan($dir);
        // The mode is part of the name: a stopped run is continued only by a run of the same mode.
        $stateDir = $this->store->root('restore-state').'/'.sha1($dir.'|'.(string) ($this->store->manifest($dir)['made_at'] ?? '').'|'.$mode);
        $state = $this->store->readProgress($stateDir);

        // First the count: how many rows of the backup are in the live tables now. Nothing is written.
        // Lines that an earlier, stopped run of this restore wrote are not counted.
        $keys = [];
        $shapes = [];
        foreach ($load as $table => $want) {
            $keys[$table] = $this->primaryKey($table);
            $shapes[$table] = array_flip(Schema::getColumnListing($table));
            $present = 0;
            foreach ($this->batches($dir, $table, (int) ($state[$table]['lines'] ?? 0), $this->batchSize(count($shapes[$table])), $shapes[$table]) as [$rows]) {
                $present += $rows ? $this->present($table, $keys[$table], $rows) : 0;
            }
            if ($present > 0) {
                $out['present'][$table] = $present;
            }
        }
        if ($mode === 'new' && $out['present']) {
            $out['refused'] = true;

            return $out;
        }

        $this->store->ensure($stateDir);
        $this->begin($load);
        $pending = array_keys($load);
        $errors = [];
        do {
            $moved = false;
            $again = [];
            foreach ($pending as $table) {
                try {
                    $this->loadLive($dir, $table, $load[$table], $keys[$table], $shapes[$table], $mode, $state, $stateDir, $progress);
                    $moved = true;
                    unset($errors[$table]);
                } catch (QueryException $e) {
                    // Often a row that needs a row of another table first. The table is tried again after the others.
                    $again[] = $table;
                    $errors[$table] = mb_substr((string) ($e->getPrevious()?->getMessage() ?? $e->getMessage()), 0, 300);
                }
            }
            $pending = $again;
        } while ($pending && $moved);

        foreach ($load as $table => $want) {
            $at = $state[$table] ?? ['lines' => 0, 'written' => 0, 'kept' => 0, 'bad' => 0, 'done' => false];
            $out['tables'][$table] = ['want' => $want, 'read' => (int) $at['lines'], 'written' => (int) $at['written'], 'kept' => (int) $at['kept']];
            if (isset($errors[$table])) {
                $out['problems'][] = __(':table: the rows could not be written.', ['table' => $table]).' '.$errors[$table];
            } elseif ((int) $at['lines'] !== $want || (int) $at['bad'] > 0) {
                $out['problems'][] = trans_choice('{1} :table: the backup names :want row, the file has :lines lines, :bad of them cannot be read.|[2,*] :table: the backup names :want rows, the file has :lines lines, :bad of them cannot be read.', (int) $want, ['table' => $table, 'want' => $want, 'lines' => $at['lines'], 'bad' => $at['bad']]);
            }
        }
        if (! $pending) {
            $this->store->remove($stateDir);
        }

        return $out;
    }

    /** The names of the tables in a scratch place, without the scratch name. */
    public function scratchTables(string $scratch): array
    {
        $this->nameOk($scratch);
        if ($this->pg()) {
            return DB::table('information_schema.tables')->where('table_schema', $scratch)->orderBy('table_name')->pluck('table_name')->all();
        }
        $names = array_map(fn ($t) => (string) ($t['name'] ?? ''), Schema::getTables());
        $mine = array_filter($names, fn ($n) => str_starts_with($n, $scratch.'__'));
        sort($mine);

        return array_values(array_map(fn ($n) => substr($n, strlen($scratch) + 2), $mine));
    }

    /** Removes a scratch place that a restore made. A place that holds other tables is refused. */
    public function dropScratch(string $scratch): void
    {
        $tables = $this->scratchTables($scratch);
        if (! in_array(self::PROGRESS, $tables, true)) {
            if ($tables !== []) {
                throw new \RuntimeException(__('The name :scratch holds tables that no restore made. It is left alone.', ['scratch' => $scratch]));
            }

            return;
        }
        if ($this->pg()) {
            DB::statement("DROP SCHEMA IF EXISTS \"$scratch\" CASCADE");

            return;
        }
        foreach ($tables as $table) {
            DB::statement("DROP TABLE IF EXISTS \"{$scratch}__$table\"");
        }
    }

    /** The name the query builder uses for a table in the scratch place. */
    public function target(string $scratch, string $table): string
    {
        return $this->pg() ? "$scratch.$table" : "{$scratch}__$table";
    }

    // ── Parts ───────────────────────────────────────────────────────────────

    /** Makes the scratch place and its progress table, or opens the one an earlier run of this restore made. */
    private function openScratch(string $scratch, bool $fresh, string $source): void
    {
        $tables = $this->scratchTables($scratch);
        $ours = in_array(self::PROGRESS, $tables, true);
        if ($tables !== [] && ! $ours) {
            throw new \RuntimeException(__('The name :scratch holds tables that no restore made. Pick another name.', ['scratch' => $scratch]));
        }
        if ($ours && $fresh) {
            $this->dropScratch($scratch);
            $ours = false;
        }
        $tracker = $this->target($scratch, self::PROGRESS);
        if (! $ours) {
            $this->pg() && DB::statement("CREATE SCHEMA IF NOT EXISTS \"$scratch\"");
            DB::statement('CREATE TABLE '.($this->pg() ? "\"$scratch\".\"".self::PROGRESS.'"' : "\"{$scratch}__".self::PROGRESS.'"')
                .' (table_name varchar(200) PRIMARY KEY, lines_done bigint NOT NULL DEFAULT 0, done smallint NOT NULL DEFAULT 0)');
            // One line names the backup this place is filled from. The mark keeps it apart from table names.
            DB::table($tracker)->insert(['table_name' => '#'.$source, 'lines_done' => 0, 'done' => 1]);

            return;
        }
        if (! DB::table($tracker)->where('table_name', '#'.$source)->exists()) {
            throw new \RuntimeException(__('The scratch place :scratch holds a restore of another backup. Run again with --fresh to empty it.', ['scratch' => $scratch]));
        }
    }

    /** One table into the live tables, from the line where an earlier run stopped. */
    private function loadLive(string $dir, string $table, int $want, array $key, array $columns, string $mode, array &$state, string $stateDir, ?callable $progress): void
    {
        $at = $state[$table] ?? ['lines' => 0, 'written' => 0, 'kept' => 0, 'bad' => 0, 'done' => false];
        if ($at['done']) {
            return;
        }
        foreach ($this->batches($dir, $table, (int) $at['lines'], $this->batchSize(count($columns)), $columns) as [$rows, $line, $bad]) {
            $kept = 0;
            if ($rows) {
                DB::transaction(function () use ($table, $key, $mode, $rows, &$kept) {
                    if ($key === []) {
                        // No primary key: the rows cannot be matched one by one. When these people have rows
                        // in the table, the batch is kept out. Otherwise it is added.
                        if ($this->present($table, $key, $rows) > 0) {
                            $kept = count($rows);

                            return;
                        }
                        DB::table($table)->insert($rows);
                    } elseif ($mode === 'overwrite') {
                        $update = array_values(array_diff(array_keys($rows[0]), $key));
                        $update ? DB::table($table)->upsert($rows, $key, $update) : DB::table($table)->insertOrIgnore($rows);
                    } elseif ($mode === 'missing') {
                        $kept = count($rows) - (int) DB::table($table)->insertOrIgnore($rows);
                    } else {
                        DB::table($table)->insert($rows);
                    }
                });
            }
            $this->tell($progress, $table, $line, $want, $line - (int) $at['lines']);
            $at = ['lines' => $line, 'written' => $at['written'] + count($rows) - $kept, 'kept' => $at['kept'] + $kept, 'bad' => $at['bad'] + $bad, 'done' => false];
            $state[$table] = $at;
            $this->store->writeProgress($stateDir, $state);
        }
        $at['done'] = true;
        $state[$table] = $at;
        $this->store->writeProgress($stateDir, $state);
    }

    /**
     * The tables of a backup that this database has, each with the row count the manifest names.
     * The second value lists the tables this database does not have.
     *
     * @return array{0: array<string, int>, 1: list<string>}
     */
    private function plan(string $dir): array
    {
        $load = [];
        $skipped = [];
        foreach ((array) ($this->store->manifest($dir)['tables'] ?? []) as $table => $info) {
            $table = (string) $table;
            if (preg_match('/^[a-z0-9_]+$/', $table) && Schema::hasTable($table)) {
                $load[$table] = (int) ($info['rows'] ?? 0);
            } else {
                $skipped[] = $table;
            }
        }

        return [$load, $skipped];
    }

    /**
     * Reads a table file from line $skip on. Each step gives one batch: the rows, the line number
     * after the batch, and how many lines of the batch could not be read. Only columns the live
     * table has are kept. A sealed file is opened with the restore's key (BackupSeal).
     *
     * @param  array<string, int>  $columns  the live table's columns as keys
     * @return \Generator<int, array{0: list<array<string, mixed>>, 1: int, 2: int}>
     */
    private function batches(string $dir, string $table, int $skip, int $size, array $columns): \Generator
    {
        $line = 0;
        $rows = [];
        $bad = 0;
        foreach (BackupSeal::tableLines($dir, $table, $this->store->manifest($dir), $this->key()) as $text) {
            $line++;
            if ($line <= $skip) {
                continue;
            }
            $row = json_decode($text, true);
            $row = is_array($row) ? array_intersect_key($row, $columns) : [];
            if ($row === []) {
                $bad++;
            } else {
                $rows[] = array_map(fn ($v) => is_array($v) ? (isset($v['$bytea']) ? base64_decode((string) $v['$bytea']) : json_encode($v)) : $v, $row);
            }
            if (count($rows) >= $size) {
                yield [$rows, $line, $bad];
                $rows = [];
                $bad = 0;
            }
        }
        $line = max($line, $skip);
        if ($rows !== [] || $bad > 0) {
            yield [$rows, $line, $bad];
        }
    }

    /** How many rows of a batch are in the live table now. Read by primary key, or by the people's ids. */
    private function present(string $table, array $key, array $rows): int
    {
        if ($key === []) {
            $people = array_values(array_unique(array_filter(array_column($rows, 'user_id'))));

            return $people && DB::table($table)->whereIn('user_id', $people)->limit(1)->exists() ? count($rows) : 0;
        }
        if (count($key) === 1) {
            return (int) DB::table($table)->whereIn($key[0], array_column($rows, $key[0]))->count();
        }

        return (int) DB::table($table)->where(function ($q) use ($rows, $key) {
            foreach ($rows as $row) {
                $q->orWhere(function ($one) use ($row, $key) {
                    foreach ($key as $column) {
                        $one->where($column, $row[$column] ?? null);
                    }
                });
            }
        })->count();
    }

    /** The columns of the table's primary key, or none. */
    private function primaryKey(string $table): array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (! empty($index['primary'])) {
                return array_values((array) ($index['columns'] ?? []));
            }
        }

        return [];
    }

    /** Rows per batch: the box's batch size, and never more values in one statement than the database takes. */
    private function batchSize(int $columns): int
    {
        $values = $this->pg() ? 30000 : 900;

        return max(1, min($this->store->batchRows(), intdiv($values, max(1, $columns))));
    }

    private function begin(array $load): void
    {
        $this->started = microtime(true);
        $this->rowsDone = 0;
        $this->rowsTotal = max(1, array_sum($load));
    }

    private function tell(?callable $progress, string $table, int $line, int $want, int $step): void
    {
        $this->rowsDone += $step;
        $progress && $progress(sprintf('%s: %d of %d rows, %s', $table, $line, $want, BackupStore::pace($this->started, $this->rowsDone, $this->rowsTotal)));
    }

    private function nameOk(string $scratch): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $scratch) || in_array($scratch, self::RESERVED, true) || str_starts_with($scratch, 'pg_') || str_contains($scratch, '__')) {
            throw new \InvalidArgumentException(__('The scratch name must be small letters, digits and single underscores, must start with a letter, and must not be a name the database uses.'));
        }
    }

    private function pg(): bool
    {
        return DB::getDriverName() === 'pgsql';
    }
}
