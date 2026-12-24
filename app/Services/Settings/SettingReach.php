<?php

namespace App\Services\Settings;

use App\Services\ConstitutionalValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Lane settings-reach (W-0709): a parent's setting reaches the children that have
 * no setting of their own.
 *
 * THE RULE. A jurisdiction that never amended a setting resolves the value of its
 * nearest ancestor that did. When no place in the chain amended it, the value of
 * the top of the chain applies (the root row the setup wizard writes). When that
 * is empty too, the caller's default applies.
 *
 * WHY A TABLE. Every jurisdiction has a constitutional_settings row filled with
 * the column defaults by the map import, so a row value cannot say whether the
 * place chose it. The table jurisdiction_own_settings records the settings a
 * jurisdiction amended itself. A row value counts only when that table names it,
 * or when the row is the top of the chain. No child row is ever rewritten.
 *
 * WHICH SETTINGS. Only the amendable settings, the keys of
 * ConstitutionalValidator::SETTING_BOUNDS. A hard constraint of the constitution
 * is a constant in code, not a settings column, so this class never inherits or
 * overrides one. It returns stored values only. It never clamps or replaces a
 * value, and the readers keep their own bounds checks.
 *
 * THE WALK. It reads parent_id one row at a time, up to MAX_STEPS steps, and stops
 * on a cycle. Then one read of the own-settings table for the chain, and one read
 * of the settings rows of the places that can supply a value. No query scans a
 * large table.
 *
 * THE CACHE. A result is kept per instance, and in the shared cache per
 * jurisdiction and setting. Each cached result carries the version stamp of every
 * place in its chain at the time it was computed. An amendment writes a new stamp
 * on the amending jurisdiction only. Every cached result below it then no longer
 * matches and is computed again on its next read. No child is touched. Cached
 * results also expire after TTL_SECONDS, which bounds the life of a result whose
 * chain changed by a boundary edit.
 */
class SettingReach
{
    public const TABLE = 'jurisdiction_own_settings';

    /** The longest walk up parent_id. The same depth the settings walk has always used. */
    public const MAX_STEPS = 32;

    /** How long a cached result lives in the shared cache. */
    private const TTL_SECONDS = 600;

    private const PREFIX = 'setting-reach:';

    /** The container key that holds whether the own-settings table exists. */
    private const ACTIVE_BINDING = 'settings.reach.active';

    /** Per instance: "<jurisdiction>:<key>" => ['value' => mixed, 'source' => ?string, 'depth' => ?int]. */
    private array $memo = [];

    /** Per instance: jurisdiction id => parent id, or false when the row is missing. */
    private array $parents = [];

    /** Whether a key is an amendable setting that reaches children. */
    public static function reaches(string $key): bool
    {
        return array_key_exists($key, ConstitutionalValidator::SETTING_BOUNDS);
    }

    /**
     * Whether the own-settings table exists on the current connection. A yes is kept
     * on the application container for the life of the application. A no is never
     * kept: the next call asks again. The check is one catalog read through PDO. It reads no data row, so it is not
     * written to the query log. The answer is kept per database connection name.
     */
    public static function active(): bool
    {
        $app = app();
        $binding = self::ACTIVE_BINDING.'.'.DB::getDefaultConnection();
        if ($app->bound($binding)) {
            return (bool) $app->make($binding);
        }

        // Only a yes is kept. A no is asked again on the next call, so a worker that
        // started before the database update sees the table without a restart.
        $on = self::probe();
        if ($on) {
            $app->instance($binding, true);
        }

        return $on;
    }

    /** Ask the table question again on the next call, for example after a migration. */
    public static function forgetActive(): void
    {
        app()->forgetInstance(self::ACTIVE_BINDING.'.'.DB::getDefaultConnection());
    }

    private static function probe(): bool
    {
        try {
            $connection = DB::connection();
            $table = $connection->getTablePrefix().self::TABLE;
            $driver = $connection->getDriverName();

            if ($driver === 'pgsql') {
                $statement = $connection->getPdo()->prepare('SELECT CASE WHEN to_regclass(?) IS NULL THEN 0 ELSE 1 END');
                $statement->execute([$table]);

                return (int) $statement->fetchColumn() === 1;
            }

            if ($driver === 'sqlite') {
                $statement = $connection->getPdo()->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
                $statement->execute([$table]);

                return (int) $statement->fetchColumn() > 0;
            }

            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The value of one setting for one jurisdiction, or null when the caller's default applies. */
    public function resolve(string $jurisdictionId, string $key): mixed
    {
        return $this->sources($jurisdictionId, [$key])[$key]['value'];
    }

    /** Resolve many settings of one jurisdiction in one walk, so later reads are memo hits. */
    public function warm(string $jurisdictionId, array $keys): void
    {
        $this->sources($jurisdictionId, $keys);
    }

    /**
     * Per key: the value, the jurisdiction that supplies it, and how many steps up the
     * chain that jurisdiction is (0 = the jurisdiction itself). Source and depth are
     * null when no place supplies a value and the default applies.
     *
     * @param  list<string>  $keys
     * @return array<string, array{value: mixed, source: ?string, depth: ?int}>
     */
    public function sources(string $jurisdictionId, array $keys): array
    {
        $out = [];
        $missing = [];

        foreach (array_values(array_unique($keys)) as $key) {
            self::assertKey($key);
            $memoKey = $jurisdictionId.':'.$key;
            if (array_key_exists($memoKey, $this->memo)) {
                $out[$key] = $this->memo[$memoKey];
            } else {
                $missing[] = $key;
            }
        }

        if ($missing === []) {
            return $out;
        }

        // The shared cache: take every result whose chain stamps still match.
        $entryKeys = [];
        foreach ($missing as $key) {
            $entryKeys[$key] = self::entryKey($jurisdictionId, $key);
        }
        $entries = Cache::many(array_values($entryKeys));

        $chainIds = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && is_array($entry['stamps'] ?? null)) {
                foreach (array_keys($entry['stamps']) as $id) {
                    $chainIds[(string) $id] = true;
                }
            }
        }
        $current = $chainIds === [] ? [] : self::stampsFor(array_keys($chainIds));

        $compute = [];
        foreach ($missing as $key) {
            $entry = $entries[$entryKeys[$key]] ?? null;
            if (is_array($entry) && self::fresh($entry, $current)) {
                $this->memo[$jurisdictionId.':'.$key] = $out[$key] = $entry['result'];
            } else {
                $compute[] = $key;
            }
        }

        if ($compute === []) {
            return $out;
        }

        $chain = $this->chain($jurisdictionId);
        // The stamps are read before the values. An amendment that lands in between
        // writes a newer stamp, so the result stored here is computed again later.
        $stamps = self::stampsFor($chain);
        $computed = $this->compute($chain, $compute);

        $store = [];
        foreach ($compute as $key) {
            $this->memo[$jurisdictionId.':'.$key] = $out[$key] = $computed[$key];
            $store[self::entryKey($jurisdictionId, $key)] = ['result' => $computed[$key], 'stamps' => $stamps];
        }
        Cache::putMany($store, self::TTL_SECONDS);

        return $out;
    }

    /**
     * The jurisdiction and its ancestors, the jurisdiction first. One single-row read
     * per step, at most MAX_STEPS + 1 rows. A missing or deleted row ends the chain.
     * A cycle ends the chain at the first repeat.
     *
     * @return list<string>
     */
    public function chain(string $jurisdictionId): array
    {
        $ids = [];
        $seen = [];
        $current = $jurisdictionId;

        while ($current !== null && count($ids) <= self::MAX_STEPS && ! isset($seen[$current])) {
            if (! array_key_exists($current, $this->parents)) {
                $row = DB::table('jurisdictions')
                    ->where('id', $current)
                    ->whereNull('deleted_at')
                    ->first(['id', 'parent_id']);
                $this->parents[$current] = $row === null
                    ? false
                    : ($row->parent_id !== null ? (string) $row->parent_id : null);
            }

            $parent = $this->parents[$current];
            if ($parent === false) {
                break;
            }

            $seen[$current] = true;
            $ids[] = $current;
            $current = $parent;
        }

        return $ids;
    }

    /**
     * Record that a jurisdiction amended a setting itself, and write a new version
     * stamp on it. Called by the amendment path inside the enacting transaction. The
     * stamp is written again after commit, so a result cached from the old committed
     * value during the transaction is not kept.
     */
    public function recordOwn(
        string $jurisdictionId,
        string $key,
        ?string $lawId,
        ?string $settingChangeId,
        mixed $amendedAt = null,
        string $source = 'act',
    ): void {
        if (! self::active()) {
            return;
        }

        $now = now();
        DB::table(self::TABLE)->upsert([[
            'id' => (string) Str::uuid(),
            'jurisdiction_id' => $jurisdictionId,
            'setting_key' => $key,
            'law_id' => $lawId,
            'setting_change_id' => $settingChangeId,
            'amended_at' => $amendedAt ?? $now,
            'source' => $source,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['jurisdiction_id', 'setting_key'], ['law_id', 'setting_change_id', 'amended_at', 'source', 'updated_at']);

        $this->flush();
        self::bump($jurisdictionId);
        DB::afterCommit(fn () => self::bump($jurisdictionId));
    }

    /**
     * Write a new version stamp on one jurisdiction. Every cached result of a place
     * below it carries the old stamp and is computed again on its next read.
     */
    public static function bump(string $jurisdictionId): void
    {
        Cache::forever(self::stampKey($jurisdictionId), (string) Str::uuid());
    }

    /** Clear the per-instance memo and the walked parents. */
    public function flush(): void
    {
        $this->memo = [];
        $this->parents = [];
    }

    // -------------------------------------------------------------------------

    /**
     * @param  list<string>  $chain
     * @param  list<string>  $keys
     * @return array<string, array{value: mixed, source: ?string, depth: ?int}>
     */
    private function compute(array $chain, array $keys): array
    {
        $empty = ['value' => null, 'source' => null, 'depth' => null];
        if ($chain === []) {
            return array_fill_keys($keys, $empty);
        }

        $top = $chain[count($chain) - 1];

        // Which places in the chain amended which of these settings themselves.
        $own = [];
        foreach (DB::table(self::TABLE)
            ->whereIn('jurisdiction_id', $chain)
            ->whereIn('setting_key', $keys)
            ->get(['jurisdiction_id', 'setting_key']) as $row) {
            $own[(string) $row->setting_key][(string) $row->jurisdiction_id] = true;
        }

        // The places that can supply a value: those that amended it, and the top.
        $candidates = [$top => true];
        foreach ($own as $places) {
            $candidates += $places;
        }

        $rows = DB::table('constitutional_settings')
            ->whereIn('jurisdiction_id', array_keys($candidates))
            ->get(array_merge(['jurisdiction_id'], $keys))
            ->keyBy(fn ($row) => (string) $row->jurisdiction_id);

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $empty;
            foreach ($chain as $depth => $id) {
                if ($id !== $top && ! isset($own[$key][$id])) {
                    continue;
                }
                $row = $rows->get($id);
                if ($row !== null && $row->{$key} !== null) {
                    $result[$key] = ['value' => $row->{$key}, 'source' => $id, 'depth' => $depth];
                    break;
                }
            }
        }

        return $result;
    }

    /** @param array<string,string> $current */
    private static function fresh(array $entry, array $current): bool
    {
        if (! array_key_exists('result', $entry) || ! is_array($entry['stamps'] ?? null)) {
            return false;
        }

        foreach ($entry['stamps'] as $id => $stamp) {
            if (($current[(string) $id] ?? '0') !== (string) $stamp) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private static function stampsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $keys = [];
        foreach ($ids as $id) {
            $keys[$id] = self::stampKey($id);
        }
        $values = Cache::many(array_values($keys));

        $out = [];
        foreach ($keys as $id => $cacheKey) {
            $out[(string) $id] = (string) ($values[$cacheKey] ?? '0');
        }

        return $out;
    }

    private static function entryKey(string $jurisdictionId, string $key): string
    {
        return self::PREFIX.'entry:'.$jurisdictionId.':'.$key;
    }

    private static function stampKey(string $jurisdictionId): string
    {
        return self::PREFIX.'stamp:'.$jurisdictionId;
    }

    private static function assertKey(string $key): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]*$/', $key)) {
            throw new InvalidArgumentException(__('Illegal settings column name [:key].', ['key' => $key]));
        }
        if (! self::reaches($key)) {
            throw new InvalidArgumentException(__('[:key] is not an amendable setting.', ['key' => $key]));
        }
    }
}
