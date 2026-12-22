<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The children of a viewed scope with their district, for the districts map page (W-0670).
 * Read path only.
 *
 * The page asked one statement for all of it. That statement looked up the district of each child
 * on its own, two reads per child on a slow disk. This class reads the children from the covering
 * index, the districts of the one legislature and map with their members (the member list the
 * page needs anyway), and one grouped child count. The rows and values are the ones the old
 * statement returned: one row per child in id order, and the district with the lowest id when a
 * child is in two (pinned in DistrictPageSeatsTest).
 */
final class DistrictChildRows
{
    /** Most ids in one query. Postgres accepts 65,535 bound values per statement. */
    private const MAX_BINDINGS = 60000;

    /** @return list<object> */
    public static function read(string $scopeId, string $legislatureId, ?string $mapId, float $quota, ?int $chunk = null): array
    {
        $chunk = max(1, min(self::MAX_BINDINGS, $chunk ?? HostCapacity::sweepChunk()));

        $children = DB::table('jurisdictions as j')
            ->where('j.parent_id', $scopeId)
            ->whereNull('j.deleted_at')
            ->orderBy('j.id')
            ->select(['j.id', 'j.name', 'j.slug', 'j.adm_level', 'j.population'])
            ->selectRaw('ROUND(CAST(j.population AS numeric) / ?, 4) AS fractional_seats', [$quota])
            ->get()
            ->all();
        if ($children === []) {
            return [];
        }

        $districts = [];
        $rows = DB::table('legislature_districts')
            ->where('legislature_id', $legislatureId)
            ->whereNull('deleted_at')
            ->when($mapId !== null, fn ($q) => $q->where('map_id', $mapId))
            ->get(['id', 'seats', 'floor_override']);
        foreach ($rows as $d) {
            $districts[(string) $d->id] = $d;
        }

        $wanted = [];
        foreach ($children as $c) {
            $wanted[(string) $c->id] = true;
        }
        $districtOf = [];
        foreach (array_chunk(array_keys($districts), $chunk) as $ids) {
            $members = DB::table('legislature_district_jurisdictions')
                ->whereIn('district_id', $ids)
                ->whereNotNull('jurisdiction_id')
                ->get(['district_id', 'jurisdiction_id']);
            foreach ($members as $m) {
                $jid = (string) $m->jurisdiction_id;
                $did = (string) $m->district_id;
                if (isset($wanted[$jid]) && (! isset($districtOf[$jid]) || strcmp($did, $districtOf[$jid]) < 0)) {
                    $districtOf[$jid] = $did;
                }
            }
        }

        $counts = DistrictsAtReader::liveChildCounts(array_keys($wanted), $chunk);
        foreach ($children as $c) {
            $id = (string) $c->id;
            $d = isset($districtOf[$id]) ? $districts[$districtOf[$id]] : null;
            $c->type_a_apportioned   = null;   // the caller asks the cascade
            $c->district_id          = $d?->id;
            $c->district_seats       = $d?->seats;
            $c->floor_override       = $d?->floor_override;
            $c->child_count          = (int) ($counts[$id] ?? 0);
            $c->child_assigned_seats = 0;
            $c->child_bonus_seats    = 0;
        }

        return $children;
    }
}
