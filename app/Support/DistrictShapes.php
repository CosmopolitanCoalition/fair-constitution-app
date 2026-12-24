<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Browser shapes for the districts map page, in pages (lane districts-read, W-0670).
 *
 * The page used to ask for all children of a scope in one answer, simplified from the full
 * geometry on every cold cache. This class answers one page of a parent's children at a
 * time. Each shape is simplified ONCE per jurisdiction and zoom band and kept in the
 * jurisdiction_shapes side table. The jurisdictions table is never written.
 *
 * A page reads: one index-covered list of the parent's children (ids, names, levels,
 * populations), one grouped child count, and the stored shapes of that page. Shapes not
 * stored yet are simplified in one statement bounded by the page size, so no request reads
 * more than one page of geometry. The tolerance comes from each shape's own extent.
 */
final class DistrictShapes
{
    /** Zoom bands. A zoom maps to the smallest band at or above it; 7 covers every overview zoom. */
    public const BANDS = [7, 9, 11, 13, 15];

    public static function bandForZoom(int $zoom): int
    {
        foreach (self::BANDS as $band) {
            if ($zoom <= $band) {
                return $band;
            }
        }

        return self::BANDS[count(self::BANDS) - 1];
    }

    /**
     * The tolerance range of a band: [floor, cap]. The tolerance of one shape is its extent
     * diagonal over 1000, held inside this range. Band 7 keeps the overview range of the old
     * children layer (110 m to 5.5 km). A closer band caps at one pixel at its own zoom.
     *
     * @return array{0: float, 1: float}
     */
    public static function toleranceRange(int $band): array
    {
        if ($band <= 7) {
            return [0.001, 0.05];
        }
        $pixel = 360.0 / (256.0 * (2 ** $band));

        return [0.00005, max(0.00005, min($pixel, 0.01))];
    }

    /** The tolerance one shape gets from its own extent (the same rule the fill statement runs). */
    public static function toleranceFor(int $band, float $minX, float $minY, float $maxX, float $maxY): float
    {
        [$floor, $cap] = self::toleranceRange($band);
        $diagonal = hypot($maxX - $minX, $maxY - $minY);

        return max($floor, min($cap, $diagonal / 1000));
    }

    /**
     * One page of a parent's children as GeoJSON text, never decoded.
     *
     * 'failed' is true when the side table is missing or the simplification statement failed:
     * the answer would then leave places out, so the caller answers an error and the browser
     * falls back to the one-answer children layer.
     *
     * @param  array{0:float,1:float,2:float,3:float}|null  $bbox  west, south, east, north: keep only shapes that overlap it
     * @return array{json: string, count: int, next_page: ?int, band: int, failed: bool}
     */
    public static function page(string $parentId, int $zoom, int $page, int $size, ?array $bbox = null): array
    {
        $band = self::bandForZoom($zoom);
        if (! self::ready()) {
            return ['json' => self::collection([], max(0, $page), null, $band), 'count' => 0, 'next_page' => null, 'band' => $band, 'failed' => true];
        }
        $page = max(0, $page);
        $size = max(1, $size);

        // 1. The page's children. Index-covered on Postgres (jurisdictions_live_parent_page_idx).
        $children = DB::table('jurisdictions')
            ->where('parent_id', $parentId)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->orderBy('id')
            ->offset($page * $size)
            ->limit($size)
            ->get(['id', 'name', 'slug', 'adm_level', 'population', 'iso_code'])
            ->all();

        $ids = array_map(fn ($c) => (string) $c->id, $children);
        $nextPage = count($children) === $size ? $page + 1 : null;

        if ($ids === []) {
            return ['json' => self::collection([], $page, null, $band), 'count' => 0, 'next_page' => null, 'band' => $band, 'failed' => false];
        }

        // 2. Stored shapes; simplify the missing ones once, then read them back.
        //    The first read asks by parent: the shapes of one parent lie together in the
        //    parent index, so a cold slow disk reads a few index pages for the whole page of
        //    shapes. A shape that read does not give (stored under another parent) is asked
        //    for by its own key, as before.
        $shapes = self::stored($ids, $band, $parentId);
        $notByParent = array_values(array_filter($ids, fn ($id) => ! isset($shapes[$id])));
        if ($notByParent !== []) {
            $shapes += self::stored($notByParent, $band);
        }
        $missing = array_values(array_filter($ids, fn ($id) => ! isset($shapes[$id])));
        $failed = false;
        if ($missing !== []) {
            $failed = self::fill($missing, $band) < 0;
            $shapes += self::stored($missing, $band);
        }

        // 3. Child counts for the page, one grouped query.
        $childCounts = DistrictsAtReader::liveChildCounts($ids);

        $features = [];
        foreach ($children as $c) {
            $id = (string) $c->id;
            $shape = $shapes[$id] ?? null;
            if ($shape === null || (string) $shape->geojson === '') {
                continue;   // no geometry: the old layer skipped it too
            }
            if ($bbox !== null && ! self::overlaps($shape, $bbox)) {
                continue;
            }
            $properties = json_encode([
                'id'           => $c->id,
                'name'         => $c->name,
                'slug'         => $c->slug,
                'adm_level'    => $c->adm_level,
                'population'   => (int) $c->population,
                'iso_code'     => $c->iso_code,
                'child_count'  => (int) ($childCounts[$id] ?? 0),
                'centroid_lat' => (float) $shape->centroid_lat,
                'centroid_lng' => (float) $shape->centroid_lng,
            ]);
            $features[] = '{"type":"Feature","id":'.json_encode($c->id)
                .',"geometry":'.$shape->geojson.',"properties":'.$properties.'}';
        }

        return [
            'json'      => self::collection($features, $page, $nextPage, $band),
            'count'     => count($features),
            'next_page' => $nextPage,
            'band'      => $band,
            'failed'    => $failed,
        ];
    }

    /**
     * Simplify and store the shapes of $ids at one band. One statement for at most one page
     * of ids. Postgres only (the simplification is PostGIS). A jurisdiction without geometry
     * gets an empty row, so it is not simplified again on every request.
     *
     * @param  list<string>  $ids
     * @return int  rows stored, or -1 when the simplification statement failed
     */
    public static function fill(array $ids, int $band): int
    {
        if ($ids === [] || DB::connection()->getDriverName() !== 'pgsql' || ! self::ready()) {
            return 0;
        }
        [$floor, $cap] = self::toleranceRange($band);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        try {
            $rows = DB::select("
                SELECT j.id, j.parent_id, t.tol,
                       CASE WHEN j.geom IS NULL THEN ''
                            ELSE ST_AsGeoJSON(ST_Simplify(j.geom, t.tol),
                                 CASE WHEN t.tol >= 0.01 THEN 3 WHEN t.tol >= 0.001 THEN 4 WHEN t.tol >= 0.0001 THEN 5 ELSE 6 END)
                       END AS geojson,
                       ST_XMin(j.geom) AS min_x, ST_YMin(j.geom) AS min_y,
                       ST_XMax(j.geom) AS max_x, ST_YMax(j.geom) AS max_y,
                       ST_Y(COALESCE(j.centroid, ST_PointOnSurface(j.geom))) AS centroid_lat,
                       ST_X(COALESCE(j.centroid, ST_PointOnSurface(j.geom))) AS centroid_lng
                  FROM jurisdictions j
                  CROSS JOIN LATERAL (
                      SELECT GREATEST(?::float8, LEAST(?::float8,
                             COALESCE(sqrt(power(ST_XMax(j.geom) - ST_XMin(j.geom), 2)
                                         + power(ST_YMax(j.geom) - ST_YMin(j.geom), 2)) / 1000.0, ?::float8))) AS tol
                  ) t
                 WHERE j.id IN ({$placeholders})
                   AND j.deleted_at IS NULL
            ", array_merge([$floor, $cap, $floor], $ids));
        } catch (Throwable) {
            return -1;   // the caller answers an error; the next request tries again
        }

        $insert = [];
        $now = now();
        foreach ($rows as $r) {
            $insert[] = [
                'jurisdiction_id' => (string) $r->id,
                'band'            => $band,
                'parent_id'       => $r->parent_id,
                'tolerance'       => (float) $r->tol,
                'geojson'         => (string) ($r->geojson ?? ''),
                'min_x'           => $r->min_x,
                'min_y'           => $r->min_y,
                'max_x'           => $r->max_x,
                'max_y'           => $r->max_y,
                'centroid_lat'    => $r->centroid_lat,
                'centroid_lng'    => $r->centroid_lng,
                'created_at'      => $now,
            ];
        }
        if ($insert === []) {
            return 0;
        }

        try {
            return DB::table('jurisdiction_shapes')->insertOrIgnore($insert);
        } catch (Throwable) {
            return 0;
        }
    }

    /** Empty the side table (a map import or restore changed the geometry). TRUNCATE costs the same at any size. */
    public static function clear(): void
    {
        if (! self::ready()) {
            return;
        }
        try {
            DB::table('jurisdiction_shapes')->truncate();
        } catch (Throwable) {
            // Nothing stored to clear.
        }
    }

    /**
     * @param  list<string>  $ids
     * @param  string|null   $parentId  when given, only the shapes stored under this parent
     * @return array<string,object>
     */
    private static function stored(array $ids, int $band, ?string $parentId = null): array
    {
        if (! self::ready() || $ids === []) {
            return [];
        }
        $out = [];
        try {
            $rows = DB::table('jurisdiction_shapes')
                ->when($parentId !== null, fn ($q) => $q->where('parent_id', $parentId))
                ->where('band', $band)
                ->whereIn('jurisdiction_id', $ids)
                ->get(['jurisdiction_id', 'geojson', 'min_x', 'min_y', 'max_x', 'max_y', 'centroid_lat', 'centroid_lng']);
        } catch (Throwable) {
            return [];
        }
        foreach ($rows as $r) {
            $out[(string) $r->jurisdiction_id] = $r;
        }

        return $out;
    }

    /** @param  array{0:float,1:float,2:float,3:float}  $bbox */
    private static function overlaps(object $shape, array $bbox): bool
    {
        if ($shape->min_x === null || $shape->max_x === null) {
            return true;   // extent unknown: keep it rather than hide a place
        }
        [$west, $south, $east, $north] = $bbox;

        return (float) $shape->max_x >= $west && (float) $shape->min_x <= $east
            && (float) $shape->max_y >= $south && (float) $shape->min_y <= $north;
    }

    /** @param  list<string>  $features */
    private static function collection(array $features, int $page, ?int $nextPage, int $band): string
    {
        return '{"type":"FeatureCollection","features":['.implode(',', $features).']'
            .',"page":'.$page.',"next_page":'.($nextPage === null ? 'null' : $nextPage)
            .',"band":'.$band.'}';
    }

    private static function ready(): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        try {
            $ready = Schema::hasTable('jurisdiction_shapes');
        } catch (Throwable) {
            $ready = false;
        }

        return $ready;
    }
}
