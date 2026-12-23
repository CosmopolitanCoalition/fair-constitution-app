<?php

namespace App\Services\Backup;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * An empty database of its own on the Postgres server of this box, for a restore that is checked
 * and thrown away (W-0511, W-0513). Every database this class makes carries a mark with the name
 * of the backup it is filled from. A database without the mark is never written and never removed.
 */
class ScratchDatabase
{
    private const MARK = 'cga-restore:';

    /** Names that belong to the server. The databases of this box are refused too (guard). */
    private const RESERVED = ['postgres', 'template0', 'template1'];

    public function __construct(private readonly PgTools $pg) {}

    /**
     * Makes the empty database $name for one backup. A database that an earlier restore made is
     * emptied first only with $fresh.
     */
    public function make(string $name, string $source, bool $fresh = false): void
    {
        $this->guard($name);
        $conn = $this->server();
        if ($this->exists($name)) {
            if (! $this->ours($name)) {
                throw new \RuntimeException(__('The database :name was not made by a restore. It is left alone. Pick another name.', ['name' => $name]));
            }
            if (! $fresh) {
                throw new \RuntimeException(__('The database :name holds an earlier restore. Run again with --fresh to empty it.', ['name' => $name]));
            }
            $this->drop($name);
        }
        $conn->statement("CREATE DATABASE \"$name\" TEMPLATE template0 ENCODING 'UTF8' LC_COLLATE 'C' LC_CTYPE 'C'");
        $conn->statement("COMMENT ON DATABASE \"$name\" IS ".$conn->getPdo()->quote(self::MARK.$source));
    }

    /** Removes a database that a restore made. Any other database is refused. */
    public function drop(string $name): void
    {
        $this->guard($name);
        if (! $this->exists($name)) {
            return;
        }
        if (! $this->ours($name)) {
            throw new \RuntimeException(__('The database :name was not made by a restore. It is left alone.', ['name' => $name]));
        }
        DB::purge("scratch_$name");
        $this->server()->statement("DROP DATABASE \"$name\"");
    }

    public function connection(string $name): Connection
    {
        config(["database.connections.scratch_$name" => ['database' => $name, 'url' => null] + $this->settings()]);

        return DB::connection("scratch_$name");
    }

    /**
     * Loads a pg_dump archive (a folder or a file) with pg_restore.
     *
     * @param  list<string>  $options
     */
    public function load(string $name, string $archive, array $options = [], ?callable $tick = null): void
    {
        $this->pg->run([$this->program('pg_restore'), '--no-owner', '--no-privileges', '--exit-on-error', ...$options, $archive], $this->settings(), $name, $tick);
    }

    /**
     * Runs one SQL file with psql. With $strict the first error stops it. Without, every statement
     * is tried and the errors come back.
     *
     * @return list<string>
     */
    public function sql(string $name, string $file, bool $strict = true): array
    {
        $text = $this->pg->run([$this->program('psql'), '--no-psqlrc', '--quiet', '--output=/dev/null', '--set=ON_ERROR_STOP='.($strict ? '1' : '0'), '--file='.$file], $this->settings(), $name);
        preg_match_all('/^.*?ERROR:\s+(.*)$/m', $text, $m);

        return $m[1];
    }

    /**
     * Loads the gzip JSON lines of one table in bounded batches. A column the database works out by
     * itself is left out. Returns the rows read.
     */
    public function rows(string $name, string $table, string $file, int $batch): int
    {
        $conn = $this->connection($name);
        $columns = $conn->table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->where('is_generated', 'NEVER')->pluck('column_name')->flip()->all();
        // One statement of Postgres takes at most 65535 values.
        $batch = max(1, min($batch, intdiv(30000, max(1, count($columns)))));
        $gz = gzopen($file, 'rb');
        $rows = [];
        $read = 0;
        while ($gz !== false && ($line = gzgets($gz)) !== false) {
            $row = json_decode($line, true);
            if (! is_array($row)) {
                throw new \RuntimeException(__(':table: a line of the backup cannot be read.', ['table' => $table]));
            }
            // Binary values are written as {"$bytea": base64}. Postgres reads them as \\x and hex text.
            $rows[] = array_map(fn ($v) => is_array($v) && isset($v['$bytea']) ? '\\x'.bin2hex((string) base64_decode((string) $v['$bytea'])) : $v, array_intersect_key($row, $columns));
            $read++;
            if (count($rows) >= $batch) {
                $conn->table($table)->insert($rows);
                $rows = [];
            }
        }
        $gz !== false && gzclose($gz);
        $rows && $conn->table($table)->insert($rows);

        return $read;
    }

    /**
     * Sets each number sequence of the tables past the highest number loaded, so a new row does not
     * take a number that is in use.
     *
     * @param  list<string>  $tables
     */
    public function raiseSequences(string $name, array $tables): void
    {
        $conn = $this->connection($name);
        $owned = $conn->table('information_schema.columns')->where('table_schema', 'public')->whereIn('table_name', $tables)
            ->where(fn ($q) => $q->where('column_default', 'like', 'nextval(%')->orWhere('is_identity', 'YES'))->get(['table_name', 'column_name']);
        foreach ($owned as $c) {
            $conn->select("SELECT setval(s, greatest(m, 1), m IS NOT NULL) FROM (SELECT pg_get_serial_sequence(?, ?) AS s, (SELECT max(\"{$c->column_name}\") FROM public.\"{$c->table_name}\") AS m) x WHERE s IS NOT NULL",
                ['public."'.$c->table_name.'"', $c->column_name]);
        }
    }

    /** @return array<string, int> the row count of each table */
    public function counts(string $name, ?array $only = null): array
    {
        return $this->pg->counts($this->connection($name), $only);
    }

    /** Refuses a name that is not plain, belongs to the server or is a database of this box. */
    public function guard(string $name): void
    {
        $mine = [(string) ($this->settings()['database'] ?? ''), (string) config('database.connections.'.config('database.default').'.database'), ...(array) config('backup.matrix.databases', [])];
        if (! preg_match('/^[a-z][a-z0-9_]{0,50}$/', $name) || in_array($name, [...self::RESERVED, ...$mine], true)) {
            throw new \InvalidArgumentException(__('The scratch name must be small letters, digits and underscores, must start with a letter, and must not be a database this box uses.'));
        }
    }

    private function exists(string $name): bool
    {
        return $this->server()->table('pg_database')->where('datname', $name)->exists();
    }

    private function ours(string $name): bool
    {
        $mark = $this->server()->selectOne("SELECT shobj_description(oid, 'pg_database') AS mark FROM pg_database WHERE datname = ?", [$name])?->mark;

        return is_string($mark) && str_starts_with($mark, self::MARK);
    }

    private function server(): Connection
    {
        $conn = DB::connection((string) config('backup.matrix.connection', 'pgsql'));
        if ($conn->getDriverName() !== 'pgsql') {
            throw new \RuntimeException(__('This restore needs the Postgres server of the box.'));
        }

        return $conn;
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return (array) config('database.connections.'.config('backup.matrix.connection', 'pgsql'), []);
    }

    private function program(string $name): string
    {
        return $this->pg->find($name) ?? throw new \RuntimeException(__(':name is not in this container.', ['name' => $name]));
    }
}
