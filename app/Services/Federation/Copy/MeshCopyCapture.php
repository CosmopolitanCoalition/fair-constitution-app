<?php

namespace App\Services\Federation\Copy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0996: the capture of changed community rows.
 *
 * A database trigger on each copied table (config cga.mesh_copy.tables) writes one line into
 * mesh_copy_journal for each row that is written or deleted. The two ballot tables write into
 * mesh_copy_held instead: that table keeps only the hour of the write and no sequence, so it
 * does not pair a voter with a ballot, and only new rows are captured there. MeshCopyBatches puts
 * those rows into a batch (work row W-1092).
 *
 * The triggers exist only while this box has a node to copy to (MeshCopy::partners). A box with
 * no such node has none, so its writes cost nothing more. Making and dropping a trigger is a
 * change of the table definition. It reads and rewrites no row.
 *
 * PostgreSQL has one function and one trigger per table. SQLite (the test connection) has three
 * small triggers per table that do the same.
 */
class MeshCopyCapture
{
    public const FUNCTION = 'cga_mesh_copy_capture';

    public const TRIGGER = 'cga_mesh_copy';

    /** The copied tables that exist on this box with an id column: name => its config. */
    public function tables(): array
    {
        $out = [];
        foreach ((array) config('cga.mesh_copy.tables', []) as $table => $conf) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', (string) $table) && Schema::hasTable($table) && Schema::hasColumn($table, 'id')) {
                $out[$table] = (array) $conf;
            }
        }

        return $out;
    }

    /** True when every copied table has its trigger. */
    public function installed(): bool
    {
        $have = $this->present();
        foreach (array_keys($this->tables()) as $table) {
            if (! isset($have[$table])) {
                return false;
            }
        }

        return true;
    }

    /** Makes the missing triggers. Returns how many tables got one. */
    public function install(): int
    {
        $have = $this->present();
        $made = 0;
        $pg = DB::getDriverName() === 'pgsql';
        if ($pg) {
            DB::unprepared($this->pgFunction());
        }
        foreach ($this->tables() as $table => $conf) {
            if (isset($have[$table])) {
                continue;
            }
            $held = ! empty($conf['held']);
            if ($pg) {
                $events = $held ? 'INSERT' : 'INSERT OR UPDATE OR DELETE';
                DB::unprepared('CREATE TRIGGER '.self::TRIGGER." AFTER {$events} ON \"{$table}\" FOR EACH ROW EXECUTE FUNCTION ".self::FUNCTION."('".($held ? 'held' : 'journal')."')");
            } else {
                foreach ($this->sqliteTriggers($table, $held) as $sql) {
                    DB::unprepared($sql);
                }
            }
            $made++;
        }

        return $made;
    }

    /** Drops every trigger of the capture. Returns how many tables had one. */
    public function remove(): int
    {
        $have = array_keys($this->present());
        $pg = DB::getDriverName() === 'pgsql';
        foreach ($have as $table) {
            if ($pg) {
                DB::unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER." ON \"{$table}\"");
            } else {
                foreach (['i', 'u', 'd'] as $suffix) {
                    DB::unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER."_{$table}_{$suffix}");
                }
            }
        }

        return count($have);
    }

    /** The tables that have the trigger now: name => true. One catalog read. */
    private function present(): array
    {
        $out = [];
        if (DB::getDriverName() === 'pgsql') {
            $rows = DB::select('SELECT c.relname AS name FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid WHERE t.tgname = ? AND NOT t.tgisinternal', [self::TRIGGER]);
        } else {
            $rows = DB::select("SELECT tbl_name AS name FROM sqlite_master WHERE type = 'trigger' AND substr(name, 1, ?) = ?", [strlen(self::TRIGGER) + 1, self::TRIGGER.'_']);
        }
        foreach ($rows as $r) {
            $out[(string) $r->name] = true;
        }

        return $out;
    }

    private function pgFunction(): string
    {
        $fn = self::FUNCTION;

        return <<<SQL
CREATE OR REPLACE FUNCTION {$fn}() RETURNS trigger
LANGUAGE plpgsql AS \$fn\$
DECLARE
    pk text;
BEGIN
    IF TG_OP = 'DELETE' THEN
        pk := OLD.id::text;
    ELSE
        pk := NEW.id::text;
    END IF;
    IF TG_ARGV[0] = 'held' THEN
        INSERT INTO mesh_copy_held (bucket, table_name, row_pk)
        VALUES (date_trunc('hour', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC', TG_TABLE_NAME, pk)
        ON CONFLICT DO NOTHING;
    ELSE
        INSERT INTO mesh_copy_journal (table_name, row_pk, op, created_at)
        VALUES (TG_TABLE_NAME, pk, CASE WHEN TG_OP = 'DELETE' THEN 'D' ELSE 'U' END, now());
    END IF;
    RETURN NULL;
END
\$fn\$;
SQL;
    }

    /** @return list<string> */
    private function sqliteTriggers(string $table, bool $held): array
    {
        $name = self::TRIGGER.'_'.$table;
        if ($held) {
            return ["CREATE TRIGGER {$name}_i AFTER INSERT ON \"{$table}\" BEGIN INSERT OR IGNORE INTO mesh_copy_held (bucket, table_name, row_pk) VALUES (strftime('%Y-%m-%d %H:00:00', 'now'), '{$table}', NEW.id); END"];
        }
        $line = fn (string $row, string $op) => "INSERT INTO mesh_copy_journal (table_name, row_pk, op, created_at) VALUES ('{$table}', {$row}.id, '{$op}', strftime('%Y-%m-%d %H:%M:%S', 'now'));";

        return [
            "CREATE TRIGGER {$name}_i AFTER INSERT ON \"{$table}\" BEGIN ".$line('NEW', 'U').' END',
            "CREATE TRIGGER {$name}_u AFTER UPDATE ON \"{$table}\" BEGIN ".$line('NEW', 'U').' END',
            "CREATE TRIGGER {$name}_d AFTER DELETE ON \"{$table}\" BEGIN ".$line('OLD', 'D').' END',
        ];
    }
}
