<?php

namespace Tests\Feature\Flows\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF2b: sqlite tables made from the BASELINE (database/schema/pgsql-schema.sql) and the
 * migrations after it, with the rules that sqlite can hold. A practice world that passes here and
 * fails on PostgreSQL on one of these rules cannot be written any more:
 *
 *   columns         the same names; a column the baseline does not hold is refused by the insert.
 *   NOT NULL        carried, as a box holds it today: a column a later migration opened
 *                   (ALTER COLUMN ... DROP NOT NULL, or ->nullable()->change()) is open, one it closed
 *                   is closed. So an explicit null in a NOT NULL column fails here as it does on
 *                   PostgreSQL (lane R2). A uuid column with the default gen_random_uuid() is NOT NULL
 *                   too, with a sqlite default that makes a new uuid.
 *   defaults        the plain ones (a text, a number, true or false, the time now, a new uuid).
 *   length          a varchar(n) or char(n) column refuses a text of more than n characters (a CHECK
 *                   on length()), as PostgreSQL does. sqlite holds no length by itself (lane R2).
 *   CHECK           carried when the rule reads only columns, texts, numbers and the plain
 *                   operators (= <> < > IN, IS NULL, AND, OR, NOT). The lists of allowed values
 *                   (status, kind, class) and the either-or rules are of this kind.
 *   UNIQUE          every unique constraint, every primary key and every unique index, the
 *                   partial ones with their WHERE rule.
 *   append-only     a table whose baseline trigger refuses every UPDATE and DELETE refuses them
 *                   here too.
 *   foreign keys    carried on request (pgTables with $foreignKeys), between the tables of the
 *                   same call: a row that names a missing row, or is written before it, fails.
 *   later migrations  what the migrations after the baseline change on a baseline table, read
 *                   from their files in order (later()): a column added in a Schema::table block,
 *                   a check constraint dropped or set again, a unique index dropped or made, when
 *                   the statement is plain SQL with a plain name. So the bench holds the check and
 *                   index a box holds today, not the one of the baseline day.
 *
 * Not carried: a rule that needs a PostgreSQL function or type (a regular expression, jsonb, a
 * geometry), a deferred constraint, an exclusion constraint, the other triggers, a migration
 * statement built from PHP values, and a unique index a migration makes through the schema
 * builder. `flows:prove-practice` runs the sample worlds on the live PostgreSQL of a box for
 * those. What was left out of a table is listed in $leftOut.
 *
 * Lane R1: the same reading gives the rules as data, with no table made: closedLists() (a CHECK
 * that is a list of allowed values on one column) and partialUniques() (a unique index with a
 * WHERE rule). tests/Feature/Schema/SchemaRulesTest.php compares them with the constants of the
 * models and with scripts/audit/schema_rules.json (the reading of scripts/audit/schema_rules.py).
 */
trait BaselineTables
{
    private static ?string $baselineSql = null;

    /** @var array<string, array{checks: list<string>, unique: list<string>, triggers: list<string>, foreign: list<string>, lengths: array<string, int>}> */
    public static array $carried = [];

    /**
     * A new uuid as sqlite makes it, for a column whose baseline default is gen_random_uuid(): the
     * column is NOT NULL here as on a box, and a row written with no id still gets one.
     */
    private const SQLITE_UUID = "(lower(hex(randomblob(4)) || '-' || hex(randomblob(2)) || '-4' || substr(hex(randomblob(2)), 2) || '-' || substr('89ab', 1 + (abs(random()) % 4), 1) || substr(hex(randomblob(2)), 2) || '-' || hex(randomblob(6))))";

    /** @var array<string, array<string, string>> table => rule name => why it was left out */
    public static array $leftOut = [];

    private const KEYWORDS = ['AND', 'OR', 'NOT', 'IS', 'NULL', 'IN', 'TRUE', 'FALSE'];

    private const FUNCTIONS = ['length', 'lower', 'upper', 'coalesce', 'abs'];

    /** @var list<array>|null what the migrations after the baseline change, in order */
    private static ?array $laterOps = null;

    /**
     * What the migrations after the baseline change on tables, in file order and in the order of
     * each file's up(): ['column', table, name, type, chain], ['check', table, name, ?expr],
     * ['drop_check', table, name], ['unique', table, name, ?list, ?where], ['drop_index', name],
     * ['null', table, column, open?] (NOT NULL dropped or set), ['length', table, column, n].
     *
     * @return list<array>
     */
    private static function later(): array
    {
        if (self::$laterOps !== null) {
            return self::$laterOps;
        }
        $ops = [];
        $files = glob(base_path('database/migrations/*.php')) ?: [];
        sort($files);
        foreach ($files as $file) {
            $up = explode('public function down', (string) file_get_contents($file))[0];
            $found = [];
            preg_match_all('/Schema::table\(\s*\'([a-z_0-9]+)\'\s*,.*?\}\s*\)\s*;/s', $up, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($blocks as $b) {
                preg_match_all('/\$\w+->(uuid|foreignUuid|string|char|text|longText|integer|unsignedInteger|smallInteger|unsignedSmallInteger|tinyInteger|unsignedTinyInteger|bigInteger|unsignedBigInteger|boolean|timestampTz|timestamp|dateTimeTz|date|json|jsonb|decimal|float|double)\(\'([a-z_0-9]+)\'([^;]*);/', $b[0][0], $cols, PREG_SET_ORDER);
                foreach ($cols as $c) {
                    if (str_contains($c[3], '->change(')) {
                        // A change of a column that exists: what the call says of null, and of the length of a text.
                        $found[] = [$b[0][1], ['null', $b[1][0], $c[2], str_contains($c[3], '->nullable(')]];
                        if (in_array($c[1], ['string', 'char'], true)) {
                            $found[] = [$b[0][1], ['length', $b[1][0], $c[2], preg_match('/^\s*,\s*(\d+)/', $c[3], $n) ? (int) $n[1] : 255]];
                        }

                        continue;
                    }
                    $found[] = [$b[0][1], ['column', $b[1][0], $c[2], $c[1], $c[3]]];
                }
            }
            preg_match_all('/ALTER TABLE\s+"?([a-z_0-9]+)"?\s+ALTER COLUMN\s+"?([a-z_0-9]+)"?\s+(DROP|SET)\s+NOT NULL/i', $up, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                $found[] = [$x[0][1], ['null', $x[1][0], $x[2][0], strtoupper($x[3][0]) === 'DROP']];
            }
            preg_match_all('/ALTER TABLE\s+"?([a-z_0-9]+)"?\s+ALTER COLUMN\s+"?([a-z_0-9]+)"?\s+TYPE\s+(?:character varying|varchar|character|char)\s*\((\d+)\)/i', $up, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                $found[] = [$x[0][1], ['length', $x[1][0], $x[2][0], (int) $x[3][0]]];
            }
            preg_match_all('/ALTER TABLE\s+"?([a-z_0-9]+)"?\s+DROP CONSTRAINT\s+(?:IF EXISTS\s+)?"?([a-z_0-9]+)"?/', $up, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                $found[] = [$x[0][1], ['drop_check', $x[1][0], $x[2][0]]];
            }
            preg_match_all('/ALTER TABLE\s+"?([a-z_0-9]+)"?\s+ADD CONSTRAINT\s+"?([a-z_0-9]+)"?\s+CHECK\s*(?=\()/', $up, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                [$expr] = self::balanced(substr($up, $x[0][1] + strlen($x[0][0]), 4000));
                $found[] = [$x[0][1], ['check', $x[1][0], $x[2][0], $expr === null || str_contains($expr, '$') ? null : str_replace("\\'", "'", $expr)]];
            }
            preg_match_all('/DROP INDEX\s+(?:CONCURRENTLY\s+)?(?:IF EXISTS\s+)?"?([a-z_0-9]+)"?/', $up, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                $found[] = [$x[0][1], ['drop_index', $x[1][0]]];
            }
            preg_match_all('/CREATE UNIQUE INDEX\s+(?:CONCURRENTLY\s+)?(?:IF NOT EXISTS\s+)?"?([a-z_0-9]+)"?\s+ON\s+"?([a-z_0-9]+)"?\s*(?=\()/', $up, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                [$list, $tail] = self::balanced(substr($up, $x[0][1] + strlen($x[0][0]), 4000));
                $where = null;
                $plain = $list !== null && ! str_contains($list, '$');
                if ($plain && preg_match('/^\s*WHERE\s+(.*?)(?:\n\s*SQL\b|[\'"]\s*\)\s*;)/s', (string) $tail, $w)) {
                    $where = str_replace("\\'", "'", trim($w[1]));
                    $plain = ! str_contains($where, '$');
                }
                $found[] = [$x[0][1], ['unique', $x[2][0], $x[1][0], $plain ? $list : null, $where]];
            }
            usort($found, fn ($a, $b) => $a[0] <=> $b[0]);
            array_push($ops, ...array_column($found, 1));
        }

        return self::$laterOps = $ops;
    }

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
        // W-0757: a cast goes into the waiting room, a table that a later migration makes.
        if (in_array('ballots', $names, true)) {
            Schema::dropIfExists('ballot_pool');
            (require base_path('database/migrations/2027_01_30_132000_ballot_pool.php'))->up();
        }
        // W-0760: a finished count publishes its grouped rankings.
        if (in_array('tabulations', $names, true)) {
            Schema::dropIfExists('published_rankings');
            (require base_path('database/migrations/2027_01_30_131000_published_rankings.php'))->up();
        }
        Schema::enableForeignKeyConstraints();
    }

    /** @var array<string, array> the reading of a baseline table, kept for the run */
    private static array $read = [];

    /** The names of the tables the baseline holds. @return list<string> */
    public static function baselineTableNames(): array
    {
        preg_match_all('/^CREATE TABLE public\.([a-z_0-9]+) \(/m', self::baseline(), $m);

        return $m[1];
    }

    /**
     * The CHECK rules of a baseline table that are a closed list of values on one column, as a box
     * holds them today (the baseline, then the later migrations): rule name => [column, values, nullable].
     *
     * @return array<string, array{column: string, values: list<string>, nullable: bool}>
     */
    public static function closedLists(string $name): array
    {
        $read = self::readTable($name);
        $out = [];
        foreach ($read['checks'] as $rule => $expr) {
            $list = self::closedList($expr, $read['columns']);
            if ($list !== null) {
                $out[$rule] = $list;
            }
        }

        return $out;
    }

    /**
     * The unique indexes of a baseline table that have a WHERE rule, as a box holds them today:
     * index name => [columns, where].
     *
     * @return array<string, array{columns: string, where: string}>
     */
    public static function partialUniques(string $name): array
    {
        $out = [];
        foreach (self::readTable($name)['uniques'] as $index => [$list, $where]) {
            if ($where !== null) {
                $out[$index] = ['columns' => $list, 'where' => $where];
            }
        }

        return $out;
    }

    /**
     * A CHECK as a closed list on one column, or null: `col IN (...)`, `col = ANY (ARRAY[...])`,
     * `col = 'x'`, each with or without `col IS NULL OR`.
     *
     * @param  list<string>  $columns
     * @return array{column: string, values: list<string>, nullable: bool}|null
     */
    public static function closedList(string $expr, array $columns): ?array
    {
        $lite = self::lite($expr, $columns);
        if ($lite === null) {
            return null;
        }
        $lists = [];
        $e = (string) preg_replace_callback('/\s+IN\s*\(((?:\'(?:[^\']|\'\')*\'|[^()\'])*)\)/', function (array $m) use (&$lists) {
            $lists[] = $m[1];

            return ' IN #'.(count($lists) - 1).'#';
        }, $lite);
        $e = trim((string) preg_replace('/\s+/', ' ', str_replace(['(', ')', '"'], [' ', ' ', ''], $e)));
        $values = null;
        $column = null;
        $nullable = false;
        if (preg_match('/^(?:(\w+) IS NULL OR )?(\w+) IN #(\d+)#(?: OR (\w+) IS NULL)?$/', $e, $m)
            && in_array($m[1], ['', $m[2]], true) && in_array($m[4] ?? '', ['', $m[2]], true)) {
            preg_match_all('/\'((?:[^\']|\'\')*)\'/', $lists[(int) $m[3]], $v);
            if (count($v[1]) !== count(explode(',', (string) preg_replace('/\'(?:[^\']|\'\')*\'/', 'x', $lists[(int) $m[3]])))) {
                return null;
            }
            [$column, $values, $nullable] = [$m[2], $v[1], $m[1] !== '' || ($m[4] ?? '') !== ''];
        } elseif (preg_match('/^(?:(\w+) IS NULL OR )?(\w+) = \'((?:[^\']|\'\')*)\'$/', $e, $m) && in_array($m[1], ['', $m[2]], true)) {
            [$column, $values, $nullable] = [$m[2], [$m[3]], $m[1] !== ''];
        }
        if ($column === null || $values === [] || ! in_array($column, $columns, true)) {
            return null;
        }

        return ['column' => $column, 'values' => array_map(fn (string $x) => str_replace("''", "'", $x), $values), 'nullable' => $nullable];
    }

    /**
     * Reads one baseline table with no database: its sqlite column definitions, its column names,
     * and its checks and unique rules after the later migrations.
     *
     * @return array{cols: list<string>, columns: list<string>, checks: array<string, string>, uniques: array<string, array{0: string, 1: ?string}>, leftOut: array<string, string>, required: list<string>, notNull: list<string>, lengths: array<string, int>}
     */
    private static function readTable(string $name): array
    {
        if (isset(self::$read[$name])) {
            return self::$read[$name];
        }
        $sql = self::baseline();
        if (! preg_match('/^CREATE TABLE public\.'.preg_quote($name, '/').' \((.*?)^\);/ms', $sql, $m)) {
            throw new \RuntimeException("The baseline holds no table {$name}.");
        }
        $leftOut = [];
        $cols = [];      // column name => the sqlite definition without NOT NULL
        $notNull = [];   // column name => true when the column refuses a null
        $lengths = [];   // column name => the most characters a varchar(n) or char(n) column holds
        $required = [];  // column name => true when NOT NULL with no default (as PostgreSQL holds it)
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
                $cols[$col] = '"seq" INTEGER PRIMARY KEY AUTOINCREMENT';

                continue;
            }
            if (preg_match('/^(?:character varying|character)\((\d+)\)/', $rest, $len)) {
                $lengths[$col] = (int) $len[1];
            }
            $default = preg_match('/ DEFAULT (.+?)(?: NOT NULL)?$/', $rest, $d) ? $d[1] : null;
            // A number the database gives (a sequence or an identity, set by an ALTER after the table): the column stays open.
            if ($default === null && preg_match('/^ALTER TABLE (?:ONLY )?public\.'.preg_quote($name, '/').' ALTER COLUMN '.$col.' (?:SET DEFAULT nextval|ADD GENERATED)/m', $sql)) {
                $default = 'nextval';
            }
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
                } elseif ($default === 'gen_random_uuid()') {
                    $lit = self::SQLITE_UUID;
                }
            }
            // A number column keeps number affinity, so a CHECK that compares it compares numbers.
            $type = $int ? 'INTEGER' : (str_starts_with($rest, 'boolean') ? 'BOOLEAN'
                : (preg_match('/^(numeric|double precision|real)\b/', $rest) ? 'NUMERIC' : 'TEXT'));
            $def = '"'.$col.'" '.$type;
            if ($lit !== null) {
                $def .= ' DEFAULT '.$lit;
            }
            // A default only PostgreSQL computes (a sequence) has no sqlite twin: the column stays open.
            if (str_ends_with($rest, 'NOT NULL') && ($default === null || $lit !== null)) {
                $notNull[$col] = true;
            }
            if (str_ends_with($rest, 'NOT NULL') && $default === null) {
                $required[$col] = true;
            }
            $cols[$col] = $def;
        }
        // Unique constraints, primary keys and unique indexes of the baseline, by name.
        $uniques = [];
        preg_match_all('/^ALTER TABLE ONLY public\.'.preg_quote($name, '/').'\n\s+ADD CONSTRAINT (\S+) (UNIQUE|PRIMARY KEY) \(([^)]*)\)([^;]*);/m', $sql, $us, PREG_SET_ORDER);
        foreach ($us as $u) {
            if (str_contains($u[4], 'DEFERRABLE')) {
                $leftOut[$u[1]] = 'a deferred constraint';
            } else {
                $uniques[$u[1]] = [$u[3], null];
            }
        }
        preg_match_all('/^CREATE UNIQUE INDEX (\S+) ON public\.'.preg_quote($name, '/').' USING btree (.*);$/m', $sql, $ix, PREG_SET_ORDER);
        foreach ($ix as $i) {
            [$list, $tail] = self::balanced($i[2]);
            if ($list === null || ($tail !== '' && ! preg_match('/^ WHERE (.*)$/', $tail, $w))) {
                $leftOut[$i[1]] = 'the index needs PostgreSQL';
            } else {
                $uniques[$i[1]] = [$list, $tail !== '' ? $w[1] : null];
            }
        }
        // What the migrations after the baseline change on this table.
        foreach (self::later() as $op) {
            if ($op[0] === 'drop_index') {
                unset($uniques[$op[1]]);
            } elseif ($op[1] !== $name) {
                continue;
            } elseif ($op[0] === 'column') {
                if (! in_array($op[2], $columns, true)) {
                    $columns[] = $op[2];
                    [$cols[$op[2]], $closed, $length] = self::laterColumn($op[2], $op[3], $op[4]);
                    if ($closed) {
                        $notNull[$op[2]] = true;
                    }
                    if ($closed && ! str_contains($op[4], '->default(') && ! str_contains($op[4], '->useCurrent(')) {
                        $required[$op[2]] = true;
                    }
                    if ($length !== null) {
                        $lengths[$op[2]] = $length;
                    }
                }
            } elseif ($op[0] === 'null') {
                if (in_array($op[2], $columns, true) && $op[2] !== 'seq') {
                    if ($op[3]) {
                        unset($notNull[$op[2]], $required[$op[2]]);
                    } else {
                        $notNull[$op[2]] = true;
                        if (! str_contains($cols[$op[2]], ' DEFAULT ')) {
                            $required[$op[2]] = true;
                        }
                    }
                }
            } elseif ($op[0] === 'length') {
                if (in_array($op[2], $columns, true)) {
                    $lengths[$op[2]] = $op[3];
                }
            } elseif ($op[0] === 'drop_check') {
                unset($checks[$op[2]]);
            } elseif ($op[0] === 'check') {
                unset($checks[$op[2]]);
                if ($op[3] === null) {
                    $leftOut[$op[2]] = 'set by a later migration from PHP values';
                } else {
                    $checks[$op[2]] = $op[3];
                }
            } elseif ($op[0] === 'unique') {
                unset($uniques[$op[2]]);
                if ($op[3] === null) {
                    $leftOut[$op[2]] = 'made by a later migration from PHP values';
                } else {
                    $uniques[$op[2]] = [$op[3], $op[4]];
                }
            }
        }
        $defs = [];
        foreach ($cols as $col => $def) {
            $defs[] = $def.(isset($notNull[$col]) ? ' NOT NULL' : '');
        }

        return self::$read[$name] = ['cols' => $defs, 'columns' => $columns, 'checks' => $checks, 'uniques' => $uniques, 'leftOut' => $leftOut,
            'required' => array_keys($required), 'notNull' => array_keys($notNull), 'lengths' => $lengths];
    }

    /**
     * The columns of a baseline table that PostgreSQL holds NOT NULL with no default, as a box holds
     * them today. An insert must give each one a value that is not null.
     *
     * @return list<string>
     */
    public static function requiredColumns(string $name): array
    {
        return self::readTable($name)['required'];
    }

    /**
     * The columns of a baseline table that refuse a null on the bench (NOT NULL as a box holds it
     * today, with or without a default).
     *
     * @return list<string>
     */
    public static function notNullColumns(string $name): array
    {
        return self::readTable($name)['notNull'];
    }

    /**
     * The most characters each varchar(n) or char(n) column of a baseline table holds, as a box
     * holds it today.
     *
     * @return array<string, int>
     */
    public static function columnLengths(string $name): array
    {
        return self::readTable($name)['lengths'];
    }

    private function makeBaselineTable(string $name, array $fkTables): void
    {
        $sql = self::baseline();
        ['cols' => $cols, 'columns' => $columns, 'checks' => $checks, 'uniques' => $uniques, 'leftOut' => $leftOut, 'lengths' => $lengths] = self::readTable($name);
        self::$carried[$name] = ['checks' => [], 'unique' => [], 'triggers' => [], 'foreign' => [], 'lengths' => $lengths];
        self::$leftOut[$name] = $leftOut;
        // A varchar(n) column refuses a longer text, as PostgreSQL does (it counts characters, and so does length()).
        foreach ($lengths as $col => $n) {
            $cols[] = 'CONSTRAINT "'.$name.'_'.$col.'_length" CHECK (length("'.$col.'") <= '.$n.')';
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

        foreach ($uniques as $index => [$list, $where]) {
            $this->uniqueIndex($name, $index, $list, $where, $columns);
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

    /**
     * A column a later migration adds in a Schema::table block: its builder type and the rest of the call chain.
     *
     * @return array{0: string, 1: bool, 2: ?int} the sqlite definition without NOT NULL, whether it refuses a null, the length of a text
     */
    private static function laterColumn(string $col, string $type, string $chain): array
    {
        $sql = '"'.$col.'" '.(str_contains(strtolower($type), 'integer') ? 'INTEGER' : ($type === 'boolean' ? 'BOOLEAN'
            : (in_array($type, ['decimal', 'float', 'double'], true) ? 'NUMERIC' : 'TEXT')));
        $lit = null;
        if (preg_match('/->default\(\s*(true|false|-?\d+(?:\.\d+)?|\'(?:[^\'\\\\])*\')\s*\)/', $chain, $d)) {
            $lit = $d[1] === 'true' ? '1' : ($d[1] === 'false' ? '0' : $d[1]);
            $sql .= ' DEFAULT '.$lit;
        }
        // Not nullable with a default the bench cannot read (a call, a constant): the column stays open.
        $closed = ! str_contains($chain, '->nullable(') && ($lit !== null || ! str_contains($chain, '->default('));
        $length = in_array($type, ['string', 'char'], true) ? (preg_match('/^\s*,\s*(\d+)/', $chain, $n) ? (int) $n[1] : 255) : null;

        return [$sql, $closed, $length];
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

        $token = '\'(?:[^\']|\'\')*\'|\d+(?:\.\d+)?|"[a-z_0-9]+"|[A-Za-z_][A-Za-z_0-9]*|<>|<=|>=|=|<|>|\(|\)|,|\+|-|\*';
        if (! preg_match_all('/\G\s*('.$token.')/', $e, $tokens, PREG_SET_ORDER)) {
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
        // A column name is quoted: some are words of sqlite (trigger, order).
        $e = (string) preg_replace_callback('/'.$token.'/', fn (array $m) => in_array($m[0], $columns, true) ? '"'.$m[0].'"' : $m[0], $e);

        return trim($e);
    }
}
