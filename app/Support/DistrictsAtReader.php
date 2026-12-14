<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The read side of GET /api/legislatures/{id}/districts-at in one pass per kind of fact
 * (lane districts-read, W-0670). Read path only.
 *
 * The endpoint used to ask three correlated subqueries for every member row (the member's
 * child count, the district scope's population, the district scope's child count) and two
 * for every giant child (whether districts lie in it, and their seats). Each of the giant
 * subqueries read every district member of the whole legislature again. This class asks
 * each fact once for the whole id set, in bounded chunks, and joins the answers in PHP.
 * The rows and values it returns are the ones the old statements returned (pinned in
 * DistrictsPageReadCostTest against the old statements).
 */
final class DistrictsAtReader
{
    /** Most ids in one query. Postgres accepts 65,535 bound values per statement. */
    private const MAX_BINDINGS = 60000;

    /**
     * Member rows of the districts that belong to a scope: members that are direct children
     * of the scope, or grandchildren through a live child. Each row carries jchild_count,
     * scope_pop and scope_child_count, the fields the old correlated subqueries supplied.
     *
     * @return list<object>
     */
    public static function memberRows(string $legislatureId, ?string $mapId, string $scopeId, ?int $chunk = null): array
    {
        $chunk = self::chunk($chunk);

        // The same joins and filters as the old statement, so the rows come back in the same
        // order. Only the three correlated subqueries are gone from the column list.
        $rows = DB::table('legislature_districts AS ld')
            ->join('legislature_district_jurisdictions AS ldj', 'ldj.district_id', '=', 'ld.id')
            ->join('jurisdictions AS j', function ($join) {
                $join->on('j.id', '=', 'ldj.jurisdiction_id')
                     ->whereNull('j.deleted_at');
            })
            ->where('ld.legislature_id', $legislatureId)
            ->whereNull('ld.deleted_at')
            ->when($mapId, fn ($q) => $q->where('ld.map_id', $mapId))
            ->where(function ($q) use ($scopeId) {
                $q->where('j.parent_id', $scopeId)
                  ->orWhereExists(function ($sub) use ($scopeId) {
                      $sub->from('jurisdictions AS parent')
                          ->whereColumn('parent.id', 'j.parent_id')
                          ->where('parent.parent_id', $scopeId)
                          ->whereNull('parent.deleted_at');
                  });
            })
            ->select(
                'ld.id', 'ld.seats', 'ld.district_number', 'ld.actual_population',
                'ld.fractional_seats', 'ld.floor_override',
                'ld.convex_hull_ratio', 'ld.is_contiguous',
                'ld.jurisdiction_id AS ld_scope_id',
                'j.id AS jid', 'j.name AS jname', 'j.iso_code AS jiso', 'j.adm_level AS jadm',
                'j.population AS jpop'
            )
            ->get()
            ->all();

        if ($rows === []) {
            return [];
        }

        $scopeIds = [];
        $countIds = [];
        foreach ($rows as $r) {
            $countIds[(string) $r->jid] = true;
            if ($r->ld_scope_id !== null) {
                $scopeIds[(string) $r->ld_scope_id] = true;
                $countIds[(string) $r->ld_scope_id] = true;
            }
        }

        $childCounts = self::liveChildCounts(array_keys($countIds), $chunk);
        $scopePops   = [];
        foreach (array_chunk(array_keys($scopeIds), $chunk) as $ids) {
            foreach (DB::table('jurisdictions')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'population']) as $s) {
                $scopePops[(string) $s->id] = $s->population;
            }
        }

        foreach ($rows as $r) {
            $sid = $r->ld_scope_id !== null ? (string) $r->ld_scope_id : null;
            $r->jchild_count      = $childCounts[(string) $r->jid] ?? 0;
            // The old subquery gave NULL when the district scope row was missing or deleted.
            $r->scope_pop         = $sid !== null ? ($scopePops[$sid] ?? null) : null;
            $r->scope_child_count = $sid !== null ? ($childCounts[$sid] ?? 0) : 0;
            unset($r->ld_scope_id);
        }

        return $rows;
    }

    /**
     * The giant children rows of a scope. $giantIds is the cascade's list of giant children
     * of the scope. Each row carries child_count, has_districts and child_assigned_seats.
     *
     * has_districts and child_assigned_seats keep the old rule exactly: every live district
     * of the legislature (every map) counts, once per member row whose member is a live child
     * of the giant, or a live grandchild through a live child.
     *
     * @param  list<string>  $giantIds
     * @return list<object>
     */
    public static function giantRows(string $legislatureId, string $scopeId, array $giantIds, int $totalSeats, int $rootPop, ?int $chunk = null): array
    {
        $chunk = self::chunk($chunk);
        $giantIds = array_values(array_unique(array_map('strval', $giantIds)));
        if ($giantIds === []) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($giantIds, $chunk) as $ids) {
            $part = DB::table('jurisdictions AS j')
                ->where('j.parent_id', $scopeId)
                ->whereNull('j.deleted_at')
                ->whereIn('j.id', $ids)
                ->select(
                    'j.id', 'j.name', 'j.iso_code', 'j.adm_level', 'j.population',
                    DB::raw('NULL AS type_a_apportioned'),
                    // The same numeric expression as the old statement, so the rounding matches.
                    DB::raw('(CAST(j.population AS numeric) * ' . (int) $totalSeats . ' / ' . max(1, (int) $rootPop) . ') AS fractional_seats')
                )
                ->get()
                ->all();
            array_push($rows, ...$part);
        }
        if ($rows === []) {
            return [];
        }

        $found = [];
        foreach ($rows as $r) {
            $found[(string) $r->id] = true;
        }

        $childCounts = self::liveChildCounts(array_keys($found), $chunk);
        [$has, $seats] = self::seatsInsideGiants($legislatureId, $found, $chunk);

        foreach ($rows as $r) {
            $id = (string) $r->id;
            $r->child_count          = $childCounts[$id] ?? 0;
            $r->has_districts        = isset($has[$id]);
            $r->child_assigned_seats = $seats[$id] ?? 0;
        }

        return $rows;
    }

    /**
     * Live child counts of a set of parents, one grouped query per chunk.
     *
     * @param  list<string>  $parentIds
     * @return array<string,int>
     */
    public static function liveChildCounts(array $parentIds, ?int $chunk = null): array
    {
        $chunk = self::chunk($chunk);
        $out = [];
        foreach (array_chunk(array_values(array_unique($parentIds)), $chunk) as $ids) {
            $counts = DB::table('jurisdictions')
                ->whereIn('parent_id', $ids)
                ->whereNull('deleted_at')
                ->groupBy('parent_id')
                ->select('parent_id', DB::raw('COUNT(*) AS n'))
                ->get();
            foreach ($counts as $c) {
                $out[(string) $c->parent_id] = (int) $c->n;
            }
        }

        return $out;
    }

    /**
     * For each giant: whether a live district of the legislature has a member one or two
     * levels below it, and the sum of those districts' seats per member row. Starts from the
     * legislature's districts and climbs two parent steps, so the work is bounded by the
     * legislature's own members, never by the size of the tree under the giants.
     *
     * @param  array<string,true>  $giants
     * @return array{0: array<string,true>, 1: array<string,int>}
     */
    private static function seatsInsideGiants(string $legislatureId, array $giants, int $chunk): array
    {
        $districtSeats = DB::table('legislature_districts')
            ->where('legislature_id', $legislatureId)
            ->whereNull('deleted_at')
            ->pluck('seats', 'id')
            ->all();
        if ($districtSeats === []) {
            return [[], []];
        }

        // Member rows: one entry per membership row, as the old join counted them.
        $memberRows = [];   // list of [jurisdiction id, seats]
        foreach (array_chunk(array_map('strval', array_keys($districtSeats)), $chunk) as $ids) {
            $members = DB::table('legislature_district_jurisdictions')
                ->whereIn('district_id', $ids)
                ->whereNotNull('jurisdiction_id')
                ->get(['district_id', 'jurisdiction_id']);
            foreach ($members as $m) {
                $memberRows[] = [(string) $m->jurisdiction_id, (int) $districtSeats[(string) $m->district_id]];
            }
        }
        if ($memberRows === []) {
            return [[], []];
        }

        // Step one: each live member's parent.
        $memberIds = [];
        foreach ($memberRows as [$jid]) {
            $memberIds[$jid] = true;
        }
        $parentOf = self::liveParents(array_keys($memberIds), $chunk);

        // Step two: the parent of each live parent.
        $needed = [];
        foreach ($parentOf as $parent) {
            if ($parent !== null) {
                $needed[$parent] = true;
            }
        }
        $grandOf = self::liveParents(array_keys($needed), $chunk);

        $has = [];
        $seats = [];
        foreach ($memberRows as [$jid, $s]) {
            if (! array_key_exists($jid, $parentOf)) {
                continue;   // the member is deleted or missing: the old join dropped it
            }
            $parent = $parentOf[$jid];
            if ($parent === null) {
                continue;
            }
            // A member directly under the giant.
            if (isset($giants[$parent])) {
                $has[$parent] = true;
                $seats[$parent] = ($seats[$parent] ?? 0) + $s;
            }
            // A member under a live child of the giant.
            if (array_key_exists($parent, $grandOf)) {
                $grand = $grandOf[$parent];
                if ($grand !== null && isset($giants[$grand])) {
                    $has[$grand] = true;
                    $seats[$grand] = ($seats[$grand] ?? 0) + $s;
                }
            }
        }

        return [$has, $seats];
    }

    /**
     * Live rows among $ids, each with its parent id (null at the root).
     *
     * @param  list<string>  $ids
     * @return array<string,?string>
     */
    private static function liveParents(array $ids, int $chunk): array
    {
        $out = [];
        foreach (array_chunk($ids, $chunk) as $part) {
            foreach (DB::table('jurisdictions')->whereIn('id', $part)->whereNull('deleted_at')->get(['id', 'parent_id']) as $n) {
                $out[(string) $n->id] = $n->parent_id !== null ? (string) $n->parent_id : null;
            }
        }

        return $out;
    }

    private static function chunk(?int $chunk): int
    {
        return max(1, min(self::MAX_BINDINGS, $chunk ?? HostCapacity::sweepChunk()));
    }
}
