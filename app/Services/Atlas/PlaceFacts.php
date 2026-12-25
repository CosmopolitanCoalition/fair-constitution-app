<?php

namespace App\Services\Atlas;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * W-1116: what the rules of the map choices ask about places. Every read is by key and takes a
 * handful of rows. Nothing here reads a position of a person: not the location checks of a residence
 * claim and not the position of a device.
 *
 * The area and the overlap are PostGIS reads. On another database the answer is null or false, which
 * the rules take as "too small" and "outside". A test binds its own instance of this class.
 */
class PlaceFacts
{
    /** The most steps from a place up to the planet. */
    private const MAX_DEPTH = 14;

    /**
     * The confirmed residence chain of each of these people, the smallest place first.
     *
     * @param  list<string>  $userIds
     * @return array<string, list<string>>
     */
    public function chains(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        try {
            $rows = DB::table('residency_confirmations as rc')->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
                ->whereIn('rc.user_id', $userIds)->where('rc.is_active', true)->whereNull('j.deleted_at')
                ->orderByDesc('j.adm_level')->orderBy('j.id')->get(['rc.user_id', 'j.id']);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->user_id][] = (string) $r->id;
        }

        return $out;
    }

    /** @return list<string> */
    public function chain(string $userId): array
    {
        return $this->chains([$userId])[$userId] ?? [];
    }

    /**
     * These places by id, with the name and the number of people. A place that is gone is not in the answer.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string, parent_id: ?string, population: ?int}>
     */
    public function places(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        try {
            $rows = DB::table('jurisdictions')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'name', 'parent_id', 'population']);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->id] = [
                'id' => (string) $r->id, 'name' => (string) $r->name,
                'parent_id' => $r->parent_id === null ? null : (string) $r->parent_id,
                'population' => $r->population === null ? null : (int) $r->population,
            ];
        }

        return $out;
    }

    /**
     * A place and every place that holds it, the smallest first.
     *
     * @return list<array{id: string, name: string, parent_id: ?string, population: ?int}>
     */
    public function upward(string $placeId): array
    {
        $out = [];
        $seen = [];
        $id = $placeId;
        while ($id !== null && ! isset($seen[$id]) && count($out) < self::MAX_DEPTH) {
            $seen[$id] = true;
            $place = $this->places([$id])[$id] ?? null;
            if ($place === null) {
                break;
            }
            $out[] = $place;
            $id = $place['parent_id'];
        }

        return $out;
    }

    /** The size of a place in square kilometres, or null when it is not known. Kept for a week. */
    public function areaKm2(string $placeId): ?float
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }
        $kept = Cache::get('map-choice:area:'.$placeId);
        if (is_numeric($kept)) {
            return (float) $kept;
        }
        try {
            $area = DB::table('jurisdictions')->where('id', $placeId)->whereNotNull('geom')->selectRaw('ST_Area(geom::geography) / 1000000 AS km2')->value('km2');
        } catch (\Throwable) {
            return null;
        }
        if (! is_numeric($area) || (float) $area <= 0) {
            return null;
        }
        Cache::put('map-choice:area:'.$placeId, (float) $area, now()->addWeek());

        return (float) $area;
    }

    /**
     * The edges of these places, for "is it in view". A place with no known edge is not in the
     * answer. Kept for a week.
     *
     * @param  list<string>  $ids
     * @return array<string, array{south: float, west: float, north: float, east: float}>
     */
    public function bounds(array $ids): array
    {
        $out = [];
        foreach (array_unique($ids) as $id) {
            $kept = Cache::get('map-choice:bounds:'.$id);
            if (! is_array($kept) && DB::connection()->getDriverName() === 'pgsql') {
                try {
                    $row = DB::table('jurisdictions')->where('id', $id)->whereNotNull('geom')
                        ->selectRaw('ST_YMin(geom) AS south, ST_XMin(geom) AS west, ST_YMax(geom) AS north, ST_XMax(geom) AS east')->first();
                } catch (\Throwable) {
                    $row = null;
                }
                if ($row !== null) {
                    $kept = array_map(fn ($v) => round((float) $v, 6), (array) $row);
                    Cache::put('map-choice:bounds:'.$id, $kept, now()->addWeek());
                }
            }
            if (is_array($kept)) {
                $out[$id] = $kept;
            }
        }

        return $out;
    }

    /** True when a square covers a part of a place. */
    public function touches(string $placeId, MapSquare $square): bool
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return false;
        }
        $b = $square->bounds();
        try {
            return DB::table('jurisdictions')->where('id', $placeId)
                ->whereRaw('ST_Intersects(geom, ST_MakeEnvelope(?, ?, ?, ?, 4326))', [$b['west'], $b['south'], $b['east'], $b['north']])->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The middle of a place, the public point of the map data, as [lat, lng]. Null when it has none.
     *
     * @return array{0: float, 1: float}|null
     */
    public function middle(string $placeId): ?array
    {
        return app(ResidencePoint::class)->forPlace($placeId);
    }
}
