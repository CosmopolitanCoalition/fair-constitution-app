<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Builds an index on a live Postgres table in a way that can resume (W-0670).
 *
 * CREATE INDEX CONCURRENTLY takes no long lock, so the box keeps serving while a large table
 * is indexed. When such a build is stopped part way (a restart, a cancelled statement, a full
 * disk) Postgres leaves the index behind marked INVALID. It is never used for a read, it
 * still costs every write, and "IF NOT EXISTS" then skips it for ever. ensure() looks at the
 * index first:
 *
 *   - valid and ready: nothing to do;
 *   - left behind invalid: dropped (concurrently), then built again;
 *   - not there: built.
 *
 * So a migration that calls ensure() can run again after any stop and ends with a usable
 * index. It must run outside a transaction ($withinTransaction = false on the migration).
 * Other databases (the sqlite test fixture) are left alone.
 */
final class ConcurrentIndex
{
    public const KEPT = 'kept';

    public const BUILT = 'built';

    public const REBUILT = 'rebuilt';

    public const SKIPPED = 'skipped';

    /**
     * @param  string  $name        the index name: letters, digits and underscores only
     * @param  string  $definition  everything after "ON": table, columns, INCLUDE and WHERE
     * @return string  one of KEPT, BUILT, REBUILT, SKIPPED
     */
    public static function ensure(string $name, string $definition, ?Connection $db = null): string
    {
        self::checkName($name);
        $db ??= DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            return self::SKIPPED;
        }

        $state = self::state($name, $db);
        if ($state === true) {
            return self::KEPT;
        }
        if ($state === false) {
            $db->statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
        $db->statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$name} ON {$definition}");

        return $state === false ? self::REBUILT : self::BUILT;
    }

    /** Drop an index without a long lock. Other databases are left alone. */
    public static function drop(string $name, ?Connection $db = null): void
    {
        self::checkName($name);
        $db ??= DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }
        $db->statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
    }

    /** True: usable. False: left behind by a stopped build. Null: not there. */
    public static function state(string $name, Connection $db): ?bool
    {
        $row = $db->selectOne(
            'SELECT (i.indisvalid AND i.indisready) AS usable FROM pg_index i WHERE i.indexrelid = to_regclass(?)',
            [$name]
        );

        return $row === null ? null : (bool) $row->usable;
    }

    private static function checkName(string $name): void
    {
        if (! preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name)) {
            // Lower-case letters, digits and underscores only. The name goes into the statement
            // as it is, so anything else is refused. The message is the name: a developer reads it.
            throw new InvalidArgumentException($name);
        }
    }
}
