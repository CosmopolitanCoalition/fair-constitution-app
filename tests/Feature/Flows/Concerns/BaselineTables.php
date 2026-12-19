<?php

namespace Tests\Feature\Flows\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF2b: sqlite tables made from the BASELINE (database/schema/pgsql-schema.sql), with the
 * rules of the baseline that sqlite can hold. A practice world that passes here and fails on
 * PostgreSQL on one of these rules cannot be written any more:
 *
 *   columns         the same names; a column the baseline does not hold is refused by the insert.
 *   NOT NULL        carried, unless the default is one only PostgreSQL computes (a new uuid).
 *   defaults        the plain ones (a text, a number, true or false, the time now).
 *   CHECK           carried when the rule reads only columns, texts, numbers and the plain
 *                   operators (= <> < > IN, IS NULL, AND, OR, NOT). The lists of allowed values
 *                   (status, kind, class) and the either-or rules are of this kind.
 *   UNIQUE          every unique constraint, every primary key and every unique index, the
 *                   partial ones with their WHERE rule.
 *   append-only     a table whose baseline trigger refuses every UPDATE and DELETE refuses them
 *                   here too.
 *   foreign keys    carried on request (pgTables with $foreignKeys), between the tables of the
 *                   same call: a row that names a missing row, or is written before it, fails.
 *
 * Not carried: a rule that needs a PostgreSQL function or type (a regular expression, jsonb, a
 * geometry), a deferred constraint, an exclusion constraint, the other triggers, and anything a
 * later migration adds on top of the baseline. `flows:prove-practice` runs the sample worlds on
 * the live PostgreSQL of a box for those. What was left out of a table is listed in $leftOut.
 */
trait BaselineTables
{
    private static ?string $baselineSql = null;

    /** @var array<string, array{checks: list<string>, unique: list<string>, triggers: list<string>, foreign: list<string>}> */
    public static array $carried = [];

    /** @var array<string, array<string, string>> table => rule name => why it was left out */
    public static array $leftOut = [];

    private const KEYWORDS = ['AND', 'OR', 'NOT', 'IS', 'NULL', 'IN', 'TRUE', 'FALSE'];

    private const FUNCTIONS = ['length', 'lower', 'upper', 'coalesce', 'abs'];

    private static function baseline(): string
    {
        return self::$baselineSql ??= (string) file_get_contents(base_path('database/schema/pgsql-schema.sql'));
    }

    /** Makes one sqlite table with the columns and rules of the baseline table of the same name. */
    protected function pgTable(string $name): void
    {
        $this->pgTables([$name]);
    }

    /**
     * Makes the tables. With $foreignKeys, a foreign key between two tables of this call is carried.
     *
     * @param  list<string>  $names
     */
    protected function pgTables(array $names, bool $foreignKeys = false): void
    {
        $names = array_values(array_unique($names));
        Schema::disableForeignKeyConstraints();
        foreach ($names as $name) {
            Schema::dropIfExists($name);
        }
        foreach ($names as $name) {
            $this->makeBaselineTable($name, $foreignKeys ? $names : []);
        }
        Schema::enableForeignKeyConstraints();
    }

    private function makeBaselineTable(string $name, array $fkTables): void
    {
        $sql = self::baseline();
        if (! preg_match('/^CREATE TABLE public\.'.preg_quote($name, '/').' \((.*?)^\);/ms', $sql, $m)) {
            throw new \RuntimeException("The baseline holds no table {$name}.");
        }
        self::$carried[$name] = ['checks' => [], 'unique' => [], 'triggers' => [], 'foreign' => []];
        self::$leftOut[$name] = [];
        $cols = [];
        $columns = [];
        $checks = [];
        foreach (preg_split('/\R/', trim($m[1])) as $line) {
            $line = rtrim(trim($line), ',');
            if (preg_match('/^CONSTRAINT (\S+) CHECK \((.*)\)$/', $line, $c)) {
                $checks[$c[1]] = $c[2];

                continue;
            }
            if ($line === '' || str_starts_with($line, 'CONSTRAINT') || ! preg_match('/^"?([a-z_0-9]+)"?\s+(.*)$/', $line, $c)) {
                continue;
            }
            [$col, $rest] = [$c[1], $c[2]];
            $columns[] = $col;
            $int = preg_match('/^(bigint|integer|smallint)\b/', $rest) === 1;
            if ($col === 'seq' && $int) {
                $cols[] = '"seq" INTEGER PRIMARY KEY AUTOINCREMENT';

                continue;
            }
            $default = preg_match('/ DEFAULT (.+?)(?: NOT NULL)?$/', $rest, $d) ? $d[1] : null;
            $lit = null;
            if ($default !== null) {
                if (preg_match("/^'((?:[^']|'')*)'::/", $default, $q)) {
                    $lit = $int && is_numeric($q[1]) ? $q[1] : "'".$q[1]."'";
                } elseif (preg_match('/^-?\d+(\.\d+)?$/', $default)) {
                    $lit = $default;
                } elseif ($default === 'true' || $default === 'false') {
                    $lit = $default === 'true' ? '1' : '0';
                } elseif (in_array($default, ['CURRENT_TIMESTAMP', 'now()'], true)) {
                    $lit = 'CURRENT_TIMESTAMP';
                }
            }
            // A number column keeps number affinity, so a CHECK that compares it compares numbers.
            $type = $int ? 'INTEGER' : (str_starts_with($rest, 'boolean') ? 'BOOLEAN'
                : (preg_match('/^(numeric|double precision|real)\b/', $rest) ? 'NUMERIC' : 'TEXT'));
            $def = '"'.$col.'" '.$type;
            if ($lit !== null) {
                $def .= ' DEFAULT '.$lit;
            }
            // A default the database computes (a new uuid) has no sqlite twin: the column stays open.
            if (str_ends_with($rest, 'NOT NULL') && ($default === null || $lit !== null)) {
                $def .= ' NOT NULL';
            }
            $cols[] = $def;
        }
        foreach ($checks as $rule => $expr) {
            $lite = self::lite($expr, $columns);
            if ($lite === null) {
                self::$leftOut[$name][$rule] = 'the rule needs PostgreSQL';

                continue;
            }
            $cols[] = 'CONSTRAINT "'.$rule.'" CHECK ('.$lite.')';
            self::$carried[$name]['checks'][] = $rule;
        }
        if ($fkTables !== []) {
            preg_match_all('/^ALTER TABLE ONLY public\.'.preg_quote($name, '/').'\n\s+ADD CONSTRAINT (\S+) FOREIGN KEY \(([a-z_0-9, "]+)\) REFERENCES public\.([a-z_0-9]+)\(([a-z_0-9, "]+)\)([^;]*);/m', $sql, $fks, PREG_SET_ORDER);
            foreach ($fks as $fk) {
                if (! in_array($fk[3], $fkTables, true)) {
                    continue;
                }
                if (str_contains($fk[5], 'DEFERRABLE')) {
                    self::$leftOut[$name][$fk[1]] = 'a deferred constraint';

                    continue;
                }
                $cols[] = 'CONSTRAINT "'.$fk[1].'" FOREIGN KEY ('.$fk[2].') REFERENCES "'.$fk[3].'" ('.$fk[4].')';
                self::$carried[$name]['foreign'][] = $fk[1];
            }
        }
        DB::statement('CREATE TABLE "'.$name.'" ('.implode(', ', $cols).')');

        // Unique constraints and primary keys.
        preg_match_all('/^ALTER TABLE ONLY public\.'.preg_quote($name, '/').'\n\s+ADD CONSTRAINT (\S+) (UNIQUE|PRIMARY KEY) \(([^)]*)\)([^;]*);/m', $sql, $us, PREG_SET_ORDER);
        foreach ($us as $u) {
            if (str_contains($u[4], 'DEFERRABLE')) {
                self::$leftOut[$name][$u[1]] = 'a deferred constraint';

                continue;
            }
            $this->uniqueIndex($name, $u[1], $u[3], null, $columns);
        }
        // Unique indexes, the partial ones with their WHERE rule.
        preg_match_all('/^CREATE UNIQUE INDEX (\S+) ON public\.'.preg_quote($name, '/').' USING btree (.*);$/m', $sql, $ix, PREG_SET_ORDER);
        foreach ($ix as $i) {
            [$list, $tail] = self::balanced($i[2]);
            $where = null;
            if ($list === null || ($tail !== '' && ! preg_match('/^ WHERE (.*)$/', $tail, $w))) {
                self::$leftOut[$name][$i[1]] = 'the index needs PostgreSQL';

                continue;
            }
            if ($tail !== '') {
                $where = $w[1];
            }
            $this->uniqueIndex($name, $i[1], $list, $where, $columns);
        }
        // Append-only tables: the baseline trigger refuses every UPDATE and DELETE.
        if (preg_match('/^CREATE TRIGGER (\S+) BEFORE DELETE OR UPDATE ON public\.'.preg_quote($name, '/').' FOR EACH ROW EXECUTE FUNCTION public\.([a-z_0-9]+)\(\);/m', $sql, $t)
            && preg_match('/^CREATE FUNCTION public\.'.preg_quote($t[2], '/').'\(\) RETURNS trigger\s+LANGUAGE plpgsql\s+AS \$\$\s*BEGIN\s*RAISE EXCEPTION [^;]*;\s*END;\s*\$\$;/m', $sql)) {
            foreach (['UPDATE', 'DELETE'] as $op) {
                DB::statement('CREATE TRIGGER "'.$t[1].'_'.strtolower($op).'" BEFORE '.$op.' ON "'.$name.'" BEGIN SELECT RAISE(ABORT, \''.$name.' is append-only: '.$op.' is not permitted\'); END');
            }
            self::$carried[$name]['triggers'][] = $t[1];
        }
    }

    private function uniqueIndex(string $table, string $name, string $list, ?string $where, array $columns): void
    {
        $cols = self::lite($list, $columns);
        $rule = $where === null ? '' : self::lite($where, $columns);
        if ($cols === null || $rule === null) {
            self::$leftOut[$table][$name] = 'the index needs PostgreSQL';

            return;
        }
        // The seq of the audit chain is the sqlite row id already.
        if ($cols === 'seq') {
            return;
        }
        DB::statement('CREATE UNIQUE INDEX "'.$table.'__'.$name.'" ON "'.$table.'" ('.$cols.')'.($rule === '' ? '' : ' WHERE '.$rule));
        self::$carried[$table]['unique'][] = $name;
    }

    /**
     * Splits "(a, b) WHERE ..." into the text inside the first balanced brackets and the rest.
     *
     * @return array{0: ?string, 1: string}
     */
    private static function balanced(string $s): array
    {
        if (($s[0] ?? '') !== '(') {
            return [null, $s];
        }
        $depth = 0;
        $quote = false;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $ch = $s[$i];
            if ($ch === "'") {
                $quote = ! $quote;
            } elseif (! $quote && $ch === '(') {
                $depth++;
            } elseif (! $quote && $ch === ')' && --$depth === 0) {
                return [substr($s, 1, $i - 1), substr($s, $i + 1)];
            }
        }

        return [null, $s];
    }

    /**
     * A PostgreSQL rule as sqlite reads it, or null when it needs PostgreSQL. The casts go; a list
     * test (= ANY (ARRAY[...])) becomes IN (...). What is left may hold only columns of the table,
     * texts, numbers, the plain operators and a few plain functions.
     *
     * @param  list<string>  $columns
     */
    public static function lite(string $expr, array $columns): ?string
    {
        $cast = '::(?:character varying|timestamp(?:\(\d\))? with(?:out)? time zone|double precision|[a-z_0-9]+)(?:\(\d+(?:,\s*\d+)?\))?(?:\[\])?';
        $e = preg_replace_callback('/(=|<>) (ANY|ALL) \(\(?ARRAY\[((?:\'(?:[^\']|\'\')*\'|[^\]\'])*)\]\)?(?:'.$cast.')?\)/', function (array $m) use ($cast) {
            if (! (($m[1] === '=' && $m[2] === 'ANY') || ($m[1] === '<>' && $m[2] === 'ALL'))) {
                return $m[0];
            }

            return ($m[1] === '=' ? 'IN' : 'NOT IN').' ('.preg_replace('/'.$cast.'/', '', $m[3]).')';
        }, $expr);
        if ($e === null) {
            return null;
        }
        // The casts outside the texts go.
        $parts = preg_split('/(\'(?:[^\']|\'\')*\')/', $e, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = preg_replace('/'.$cast.'/', '', $part);
            }
        }
        $e = str_replace('char_length(', 'length(', implode('', $parts));

        if (! preg_match_all('/\G\s*(\'(?:[^\']|\'\')*\'|\d+(?:\.\d+)?|"[a-z_0-9]+"|[A-Za-z_][A-Za-z_0-9]*|<>|<=|>=|=|<|>|\(|\)|,|\+|-|\*)/', $e, $tokens, PREG_SET_ORDER)) {
            return null;
        }
        $read = 0;
        foreach ($tokens as $t) {
            $read += strlen($t[0]);
        }
        if (trim(substr($e, $read)) !== '') {
            return null;
        }
        foreach ($tokens as $t) {
            $tok = $t[1];
            if (preg_match('/^[A-Za-z_]/', $tok) && ! in_array($tok, $columns, true) && ! in_array(strtoupper($tok), self::KEYWORDS, true)
                && ! in_array(strtolower($tok), self::FUNCTIONS, true)) {
                return null;
            }
            if ($tok[0] === '"' && ! in_array(trim($tok, '"'), $columns, true)) {
                return null;
            }
        }

        return trim($e);
    }
}
