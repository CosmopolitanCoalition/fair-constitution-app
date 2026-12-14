<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stored page data for the districts map page (lane districts-read, W-0670).
 *
 * The page data of one district map at one scope costs many reads on a slow disk. This
 * class keeps the computed result in the district_page_store table, keyed by legislature,
 * map and scope, and gives it back on the next read.
 *
 * A stored row is used only when its stamp matches. The stamp is made of:
 *   - the legislature row (its updated stamp and both seat totals),
 *   - the map row's updated stamp,
 *   - the root's constitutional settings row's updated stamp,
 *   - the legislature's generation counter and the node-wide counter,
 *   - a print of the legislature's live districts (count, seat and population sums, newest
 *     created and updated stamps), for writers that change districts without a flush.
 * Every path that draws, edits, sweeps or imports districts already flushes the map caches
 * through GeojsonDurableCache. Those flushes call clearLegislature() or clearAll() here, which
 * delete the rows and raise the counter. The stamp is taken BEFORE the page data is computed,
 * so a page computed while a draw lands is stored under the old counter and is never used.
 *
 * Every failure (a missing table, a write error) falls back to computing the page as before.
 * A stored row never blocks a page.
 */
final class DistrictsPageStore
{
    /** The node-wide generation key. */
    public const ALL = 'all';

    /** The map key for a legislature that has no map yet. */
    public const NO_MAP = 'none';

    public static function mapKey(?string $mapId): string
    {
        return $mapId ?? self::NO_MAP;
    }

    /**
     * The stamp a stored row must carry to be used. Null when the store tables are not
     * there: the caller then computes the page and stores nothing.
     *
     * @param  object  $leg  the legislatures row (id, jurisdiction_id, updated_at, type_a_seats, type_b_seats)
     */
    public static function stamp(object $leg, ?string $mapId): ?string
    {
        if (! self::ready()) {
            return null;
        }
        try {
            $legId = (string) $leg->id;
            $mapStamp = $mapId !== null
                ? DB::table('legislature_district_maps')->where('id', $mapId)->value('updated_at')
                : null;
            $settingsStamp = DB::table('constitutional_settings')
                ->where('jurisdiction_id', (string) $leg->jurisdiction_id)
                ->value('updated_at');
            $generations = DB::table('district_page_generations')
                ->whereIn('gen_key', [self::ALL, $legId])
                ->pluck('generation', 'gen_key')
                ->all();
            // The live districts of the legislature, every map (the districts-at giant sums
            // read every map). Some writers (seed commands, reverts, batch processors) do not
            // flush the caches; this print changes when any of them inserts, deletes or
            // re-seats a district. The rows are narrow (no geometry).
            $print = DB::table('legislature_districts')
                ->where('legislature_id', $legId)
                ->whereNull('deleted_at')
                ->selectRaw('COUNT(*) AS n, COALESCE(SUM(seats), 0) AS s, COALESCE(SUM(actual_population), 0) AS p, MAX(updated_at) AS u, MAX(created_at) AS c')
                ->first();
        } catch (Throwable) {
            return null;
        }

        return sha1(json_encode([
            'leg'      => [(string) ($leg->updated_at ?? ''), (int) ($leg->type_a_seats ?? 0), (int) ($leg->type_b_seats ?? 0)],
            'map'      => [(string) self::mapKey($mapId), (string) ($mapStamp ?? '')],
            'settings' => (string) ($settingsStamp ?? ''),
            'gen'      => [(int) ($generations[self::ALL] ?? 0), (int) ($generations[$legId] ?? 0)],
            'districts' => $print !== null
                ? [(string) $print->n, (string) $print->s, (string) $print->p, (string) ($print->u ?? ''), (string) ($print->c ?? '')]
                : null,
        ]));
    }

    /**
     * The stored page data, or the result of $build stored for the next read.
     *
     * @param  Closure(): array<string,mixed>  $build
     * @return array<string,mixed>
     */
    public static function remember(string $legislatureId, ?string $mapId, string $scopeId, string $kind, ?string $stamp, Closure $build): array
    {
        if ($stamp === null) {
            return $build();
        }

        $stored = self::get($legislatureId, $mapId, $scopeId, $kind, $stamp);
        if ($stored !== null) {
            return $stored;
        }

        $data = $build();
        self::put($legislatureId, $mapId, $scopeId, $kind, $stamp, $data);

        return $data;
    }

    /**
     * One stored row, when its stamp matches and it is not past the age bound.
     *
     * @return array<string,mixed>|null
     */
    public static function get(string $legislatureId, ?string $mapId, string $scopeId, string $kind, string $stamp): ?array
    {
        if (! self::ready()) {
            return null;
        }
        try {
            $row = DB::table('district_page_store')
                ->where('legislature_id', $legislatureId)
                ->where('map_key', self::mapKey($mapId))
                ->where('scope_id', $scopeId)
                ->where('kind', $kind)
                ->first(['stamp', 'payload', 'created_at']);
        } catch (Throwable) {
            return null;
        }

        if ($row === null || (string) $row->stamp !== $stamp) {
            return null;
        }

        $maxAgeHours = (int) config('district_pages.max_age_hours', 168);
        if ($maxAgeHours > 0 && $row->created_at !== null) {
            try {
                if (\Illuminate\Support\Carbon::parse($row->created_at)->lt(now()->subHours($maxAgeHours))) {
                    return null;
                }
            } catch (Throwable) {
                return null;
            }
        }

        $decoded = is_string($row->payload) ? json_decode($row->payload, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /** @param  array<string,mixed>  $data */
    public static function put(string $legislatureId, ?string $mapId, string $scopeId, string $kind, string $stamp, array $data): void
    {
        // PRESERVE_ZERO_FRACTION keeps 5.0 a float on the way back, so the stored data reads
        // back with the same PHP types it was computed with.
        if (! self::ready()) {
            return;
        }
        $payload = json_encode($data, JSON_PRESERVE_ZERO_FRACTION);
        if ($payload === false) {
            return;   // not encodable (for example a NaN): the page computes it each time, as before
        }

        try {
            DB::table('district_page_store')->upsert(
                [[
                    'legislature_id' => $legislatureId,
                    'map_key'        => self::mapKey($mapId),
                    'scope_id'       => $scopeId,
                    'kind'           => $kind,
                    'stamp'          => $stamp,
                    'payload'        => $payload,
                    'created_at'     => now(),
                ]],
                ['legislature_id', 'map_key', 'scope_id', 'kind'],
                ['stamp', 'payload', 'created_at'],
            );
        } catch (Throwable) {
            // A failed write only means the next read computes the page again.
        }
    }

    /** Clear one legislature's stored rows and raise its counter (a draw, an edit, a sweep). */
    public static function clearLegislature(string $legislatureId): void
    {
        if (! self::ready()) {
            return;
        }
        try {
            DB::table('district_page_store')->where('legislature_id', $legislatureId)->delete();
        } catch (Throwable) {
            // No table yet: nothing stored to clear.
        }
        self::bump($legislatureId);
    }

    /** Clear every stored row and raise the node-wide counter (a map import or restore). */
    public static function clearAll(): void
    {
        if (! self::ready()) {
            return;
        }
        try {
            DB::table('district_page_store')->delete();
        } catch (Throwable) {
            // No table yet: nothing stored to clear.
        }
        self::bump(self::ALL);
    }

    /** The current counter of one key (0 when it has never been raised). */
    public static function generation(string $key): int
    {
        if (! self::ready()) {
            return 0;
        }
        try {
            return (int) (DB::table('district_page_generations')->where('gen_key', $key)->value('generation') ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Raise one counter in a single statement (insert, or add one on conflict). One statement
     * cannot fail half way, so a flush made inside a district edit's transaction never aborts it.
     */
    private static function bump(string $key): void
    {
        if (! self::ready()) {
            return;
        }
        try {
            DB::table('district_page_generations')->upsert(
                [['gen_key' => $key, 'generation' => 1, 'updated_at' => now()]],
                ['gen_key'],
                [
                    'generation' => DB::raw('district_page_generations.generation + 1'),
                    'updated_at' => now(),
                ],
            );
        } catch (Throwable) {
            // A failed raise is covered by the row delete done just before it.
        }
    }

    /**
     * Whether the store tables exist. Checked once per process, so a box that has not run the
     * migration yet never sends a failing statement (a failing statement would abort an open
     * transaction on Postgres).
     */
    private static function ready(): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        try {
            $ready = \Illuminate\Support\Facades\Schema::hasTable('district_page_store')
                && \Illuminate\Support\Facades\Schema::hasTable('district_page_generations');
        } catch (Throwable) {
            $ready = false;
        }

        return $ready;
    }
}
