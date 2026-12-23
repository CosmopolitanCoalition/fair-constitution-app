<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The districts of a map and their members, read once for one page (W-0670). Read path only.
 *
 * Four parts of the districts map page need the same rows: the district of each child, the seats
 * inside each giant child, the drawn seats of each child, and the seat cascade. On a slow disk with
 * a cold cache each read of them costs one disk seek per district. This class keeps the rows it has
 * read for the life of one page, so the page pays for them once. A page makes one and drops it.
 */
final class DistrictMemberReader
{
    /** Most ids in one query. Postgres accepts 65,535 bound values per statement. */
    private const MAX_BINDINGS = 60000;

    private readonly int $chunk;

    /** @var array<string, array<string, object>> legislature and map => district id => row */
    private array $districts = [];

    /** @var array<string, list<object>> district id => its member rows (district_id, jurisdiction_id, subdivision_id) */
    private array $members = [];

    /** @var array<string, ?string> subdivision id => the place it was drawn in, null when it is not live */
    private array $drawnIn = [];

    public function __construct(?int $chunk = null)
    {
        $this->chunk = max(1, min(self::MAX_BINDINGS, $chunk ?? HostCapacity::sweepChunk()));
    }

    /** @return array<string, object> the live districts of one map, or of every map of the legislature when $mapId is null */
    public function districts(string $legislatureId, ?string $mapId): array
    {
        return $this->districts[$legislatureId.'|'.$mapId] ??= DB::table('legislature_districts')
            ->where('legislature_id', $legislatureId)
            ->whereNull('deleted_at')
            ->when($mapId !== null, fn ($q) => $q->where('map_id', $mapId))
            ->get(['id', 'seats', 'bonus_seats', 'floor_override', 'jurisdiction_id'])
            ->keyBy(fn ($d) => (string) $d->id)
            ->all();
    }

    /**
     * The member rows of these districts. A district read before is not asked for again.
     *
     * @param  list<string>  $districtIds
     * @return \Generator<int, object>
     */
    public function members(array $districtIds): \Generator
    {
        $ask = array_values(array_filter($districtIds, fn ($id) => ! isset($this->members[$id])));
        foreach (array_chunk($ask, $this->chunk) as $ids) {
            foreach ($ids as $id) {
                $this->members[$id] = [];
            }
            foreach (DB::table('legislature_district_jurisdictions')->whereIn('district_id', $ids)->get(['district_id', 'jurisdiction_id', 'subdivision_id']) as $m) {
                $this->members[(string) $m->district_id][] = $m;
            }
        }
        foreach ($districtIds as $id) {
            foreach ($this->members[$id] as $m) {
                yield $m;
            }
        }
    }

    /**
     * The place each live subdivision was drawn in.
     *
     * @param  list<string>  $subdivisionIds
     * @return array<string, string>
     */
    public function drawnIn(array $subdivisionIds): array
    {
        $ask = array_values(array_filter($subdivisionIds, fn ($id) => ! array_key_exists($id, $this->drawnIn)));
        foreach (array_chunk($ask, $this->chunk) as $ids) {
            $this->drawnIn += array_fill_keys($ids, null);
            foreach (DB::table('district_subdivisions')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'parent_jurisdiction_id']) as $s) {
                $this->drawnIn[(string) $s->id] = $s->parent_jurisdiction_id !== null ? (string) $s->parent_jurisdiction_id : null;
            }
        }

        return array_filter(array_intersect_key($this->drawnIn, array_fill_keys($subdivisionIds, true)), fn ($p) => $p !== null);
    }

    /**
     * The seats of the drawn districts inside each place: one sum over the drawn pieces of the map.
     *
     * @return array<string, int> place id => seats
     */
    public function drawnSeats(string $legislatureId, ?string $mapId): array
    {
        $districts = $this->districts($legislatureId, $mapId);
        $pieces = [];
        foreach ($this->members(array_map('strval', array_keys($districts))) as $m) {
            if ($m->subdivision_id !== null) {
                $pieces[] = [(string) $m->subdivision_id, (int) $districts[(string) $m->district_id]->seats];
            }
        }
        $place = $this->drawnIn(array_values(array_unique(array_column($pieces, 0))));
        $out = [];
        foreach ($pieces as [$sid, $seats]) {
            if (isset($place[$sid])) {
                $out[$place[$sid]] = ($out[$place[$sid]] ?? 0) + $seats;
            }
        }

        return $out;
    }
}
