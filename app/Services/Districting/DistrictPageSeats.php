<?php

namespace App\Services\Districting;

use App\Services\DistrictingService;
use App\Support\DistrictMemberReader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The seat cascade for the districts map page (W-0670). Read path only: a page request makes one
 * and drops it. The law is DistrictingService, unchanged. Only the three row reads differ.
 *
 * Why. The engine asks "has this child a shape" of the place table, one wide row per child, and
 * asks for each child's own row and its district one at a time. On a slow disk with a cold cache
 * that was 12 of the 21 seconds of the Earth page (Defiant, 2026-12-22). Here:
 *   - the children of a scope come from the covering index, and the few places with no shape come
 *     from their own small index (jurisdictions_parent_nogeom_idx);
 *   - a child's own row is kept from that list, so it is never asked for again;
 *   - the districts of the legislature and their members are read once, for every child.
 *
 * DistrictPageSeatsTest pins that every answer equals the engine's answer.
 */
class DistrictPageSeats extends DistrictingService
{
    /** @var array<string, object> live jurisdiction id => its row (id, parent_id, population) */
    private array $rows = [];

    /** @var array<string, array<string, int>> legislature id => member jurisdiction id => lawful seats */
    private array $memberSeats = [];

    private ?DistrictMemberReader $reader = null;

    /** The page's one reader of districts and members. The other parts of the page read through it too. */
    public function reader(): DistrictMemberReader
    {
        return $this->reader ??= new DistrictMemberReader();
    }

    protected function cascadeChildRows(string $scopeId): Collection
    {
        $children = DB::table('jurisdictions')
            ->where('parent_id', $scopeId)
            ->whereNull('deleted_at')
            ->get(['id', 'population']);
        $shapeless = DB::table('jurisdictions')
            ->where('parent_id', $scopeId)
            ->whereNull('geom')
            ->whereNull('deleted_at')
            ->pluck('id')
            ->mapWithKeys(fn ($id) => [(string) $id => true])
            ->all();

        foreach ($children as $c) {
            $c->has_geom = ! isset($shapeless[(string) $c->id]);
            $this->rows[(string) $c->id] = (object) ['id' => $c->id, 'parent_id' => $scopeId, 'population' => $c->population];
        }

        return $children;
    }

    protected function seatSelfRow(string $jurisdictionId): ?object
    {
        return $this->rows[$jurisdictionId] ?? parent::seatSelfRow($jurisdictionId);
    }

    protected function memberSeatRow(string $jurisdictionId, string $legislatureId, ?string $mapId): ?object
    {
        if ($mapId !== null) {
            return parent::memberSeatRow($jurisdictionId, $legislatureId, $mapId);
        }
        $this->memberSeats[$legislatureId] ??= $this->readMemberSeats($legislatureId);
        $seats = $this->memberSeats[$legislatureId][$jurisdictionId] ?? null;

        return $seats !== null ? (object) ['seats' => $seats] : null;
    }

    /**
     * Every member of every live district of the legislature, retired maps left out (the rule of
     * the engine's read). A member of two districts keeps the one with the most seats.
     *
     * @return array<string, int>
     */
    private function readMemberSeats(string $legislatureId): array
    {
        $districts = DB::table('legislature_districts as ld')
            ->leftJoin('legislature_district_maps as m', 'm.id', '=', 'ld.map_id')
            ->where('ld.legislature_id', $legislatureId)
            ->whereNull('ld.deleted_at')
            ->where(fn ($q) => $q->whereNull('m.id')
                ->orWhere(fn ($live) => $live->whereNull('m.deleted_at')->where('m.status', '<>', 'archived')))
            ->orderByDesc('ld.seats')
            ->get(['ld.id', 'ld.seats', 'ld.bonus_seats']);

        $rank = [];
        foreach ($districts as $n => $d) {
            $rank[(string) $d->id] = [$n, (int) $d->seats - (int) ($d->bonus_seats ?? 0)];
        }
        $best = [];
        foreach ($this->reader()->members(array_map('strval', array_keys($rank))) as $m) {
            if ($m->jurisdiction_id === null) {
                continue;
            }
            $mine = $rank[(string) $m->district_id];
            $jid = (string) $m->jurisdiction_id;
            if (! isset($best[$jid]) || $mine[0] < $best[$jid][0]) {
                $best[$jid] = $mine;
            }
        }

        return array_map(fn (array $b): int => $b[1], $best);
    }
}
