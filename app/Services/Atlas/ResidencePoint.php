<?php

namespace App\Services\Atlas;

use Illuminate\Support\Facades\DB;

/**
 * Lane atlas-boot (W-0693) - where a person lives, and where a place sits, as one point.
 *
 * A person's residence is their deepest active residency confirmation. The point is the centre
 * point the map data already holds for that place (the `centroid` column of jurisdictions).
 * This class reads that column and writes no geometry. It reads a handful of rows by key: the
 * person's own confirmations, and one place row.
 *
 * The centre point is a PostGIS column, so the read runs on PostgreSQL. On another database the
 * answer is null, and a test binds its own instance of this class.
 */
class ResidencePoint
{
    /** The place a person lives in: the deepest active confirmation, or null. */
    public function placeOf(string $userId): ?string
    {
        try {
            $id = DB::table('residency_confirmations as rc')
                ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
                ->where('rc.user_id', $userId)
                ->where('rc.is_active', true)
                ->whereNull('j.deleted_at')
                ->orderByDesc('j.adm_level')
                ->value('j.id');
        } catch (\Throwable) {
            return null;
        }

        return $id === null ? null : (string) $id;
    }

    /**
     * The point of a person's residence, as [lat, lng], or null when they have none.
     *
     * @return array{0: float, 1: float}|null
     */
    public function forUser(string $userId): ?array
    {
        $place = $this->placeOf($userId);

        return $place === null ? null : $this->forPlace($place);
    }

    /**
     * The centre point of one place, as [lat, lng], or null.
     *
     * @return array{0: float, 1: float}|null
     */
    public function forPlace(string $jurisdictionId): ?array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }
        try {
            $row = DB::table('jurisdictions')
                ->where('id', $jurisdictionId)
                ->whereNotNull('centroid')
                ->selectRaw('ST_Y(centroid) AS lat, ST_X(centroid) AS lng')
                ->first();
        } catch (\Throwable) {
            return null;
        }
        if ($row === null || $row->lat === null || $row->lng === null) {
            return null;
        }

        return [(float) $row->lat, (float) $row->lng];
    }
}
