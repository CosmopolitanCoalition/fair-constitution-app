<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Seats committed inside each giant child of a scope. Read path only.
 *
 * The district mapper shows, for each giant child G of the viewed scope, the
 * seats of the districts that sit inside G. A district sits inside G when one
 * of its members lies in G's subtree, 0 to 4 levels below G. A member is a
 * jurisdiction, or a drawn subdivision counted at its parent jurisdiction.
 *
 * This class starts from the small side. It reads the districts of one
 * legislature and one map, then their members, then climbs each member's
 * parent chain UP by primary key. It never walks a subtree down. The work is
 * bounded by the members of one map (at most five key lookups per distinct
 * member), not by the size of the jurisdiction tree. Every query takes a
 * bounded id list.
 *
 * The depth rule: a member at depth k below G reaches G after exactly k parent
 * steps. The climb takes 0 to MAX_DEPTH steps, so it accepts the same members
 * as a downward walk of levels 0 to MAX_DEPTH. Every node on the path, the
 * member and G included, must be live (deleted_at IS NULL).
 */
final class DistrictChildSeats
{
    /** Deepest level below a giant child that still counts. */
    public const MAX_DEPTH = 4;

    /** Most ids in one query. Postgres accepts 65,535 bound values per statement. */
    private const MAX_BINDINGS = 60000;

    /**
     * @param  string        $scopeId        the viewed scope; a giant child must have this parent
     * @param  list<string>  $giantChildIds  cascade giants that are direct children of the scope
     * @param  string|null   $mapId          one map, or null for every map of the legislature
     * @param  int|null      $chunk          ids per query; null reads the host-derived sweep chunk
     * @return array<string, array{seats:int, bonus:int}>  giant child id => sums over DISTINCT districts
     */
    public static function sums(string $scopeId, array $giantChildIds, string $legislatureId, ?string $mapId, ?int $chunk = null): array
    {
        if ($giantChildIds === []) {
            return [];
        }
        // One statement holds at most 65,535 bound values (the Postgres wire
        // limit). The operator dial CGA_SWEEP_CHUNK can exceed that, so the id
        // list per query stays inside the limit. The total work is unchanged.
        $chunk  = max(1, min(self::MAX_BINDINGS, $chunk ?? HostCapacity::sweepChunk()));
        $giants = array_fill_keys(array_map('strval', $giantChildIds), true);

        // 1. The districts of this legislature and map. Live rows only.
        $districts = [];   // district id => [seats, bonus]
        $rows = DB::table('legislature_districts')
            ->where('legislature_id', $legislatureId)
            ->whereNull('deleted_at')
            ->when($mapId !== null, fn ($q) => $q->where('map_id', $mapId))
            ->get(['id', 'seats', 'bonus_seats', 'jurisdiction_id']);
        $drawnAt = [];     // the scopes the districts were drawn at
        foreach ($rows as $r) {
            if ($r->jurisdiction_id !== null) {
                $drawnAt[(string) $r->jurisdiction_id] = true;
            }
            $districts[(string) $r->id] = [(int) $r->seats, (int) ($r->bonus_seats ?? 0)];
        }
        if ($districts === []) {
            return [];
        }

        // 2. Their members, as anchor jurisdictions. A jurisdiction member is
        //    its own anchor. A subdivision member anchors at the live
        //    subdivision's parent jurisdiction.
        $anchorDistricts = [];   // anchor jurisdiction id => [district id => true]
        foreach (array_chunk(array_keys($districts), $chunk) as $ids) {
            $members = DB::table('legislature_district_jurisdictions')
                ->whereIn('district_id', $ids)
                ->get(['district_id', 'jurisdiction_id', 'subdivision_id']);

            $bySubdivision = [];   // subdivision id => [district id => true]
            foreach ($members as $m) {
                if ($m->jurisdiction_id !== null) {
                    $anchorDistricts[(string) $m->jurisdiction_id][(string) $m->district_id] = true;
                }
                if ($m->subdivision_id !== null) {
                    $bySubdivision[(string) $m->subdivision_id][(string) $m->district_id] = true;
                }
            }
            foreach (array_chunk(array_keys($bySubdivision), $chunk) as $subIds) {
                $subs = DB::table('district_subdivisions')
                    ->whereIn('id', $subIds)
                    ->whereNull('deleted_at')
                    ->get(['id', 'parent_jurisdiction_id']);
                foreach ($subs as $s) {
                    foreach ($bySubdivision[(string) $s->id] as $did => $_) {
                        $anchorDistricts[(string) $s->parent_jurisdiction_id][$did] = true;
                    }
                }
            }
        }
        if ($anchorDistricts === []) {
            return [];
        }

        // 3. The climb. $frontier maps the node reached so far to the anchors
        //    that reached it, so anchors that share an ancestor cost one lookup.
        $frontier = [];   // node id => [anchor id => true]
        foreach ($anchorDistricts as $anchor => $_) {
            $frontier[(string) $anchor] = [(string) $anchor => true];
        }
        // Almost every member is a direct child of the scope its district was drawn at. The
        // children of those scopes lie together in the parent index, so they are read as whole
        // lists here. The climb then looks up by id only what these lists do not hold.
        $known = [];      // live node id => parent id
        foreach (array_chunk(array_map('strval', array_keys($drawnAt)), $chunk) as $ids) {
            foreach (DB::table('jurisdictions')->whereIn('parent_id', $ids)->whereNull('deleted_at')->get(['id', 'parent_id']) as $n) {
                $known[(string) $n->id] = (string) $n->parent_id;
            }
        }
        $inside = [];     // giant child id => [district id => true]
        for ($lvl = 0; $lvl <= self::MAX_DEPTH && $frontier !== []; $lvl++) {
            $parentOf = array_intersect_key($known, $frontier);   // live node id => parent id or null
            $ask = array_keys(array_diff_key($frontier, $parentOf));
            foreach (array_chunk(array_map('strval', $ask), $chunk) as $ids) {
                $nodes = DB::table('jurisdictions')
                    ->whereIn('id', $ids)
                    ->whereNull('deleted_at')
                    ->get(['id', 'parent_id']);
                foreach ($nodes as $n) {
                    $parentOf[(string) $n->id] = $n->parent_id !== null ? (string) $n->parent_id : null;
                }
            }

            $next = [];
            foreach ($frontier as $node => $anchors) {
                $node = (string) $node;
                if (! array_key_exists($node, $parentOf)) {
                    continue;   // deleted or missing: the path is broken here
                }
                $parent = $parentOf[$node];
                if (isset($giants[$node]) && $parent === $scopeId) {
                    foreach ($anchors as $anchor => $_) {
                        $inside[$node] = ($inside[$node] ?? []) + $anchorDistricts[$anchor];
                    }
                }
                // Keep climbing after a match. A tree gives no second match;
                // this keeps the answer equal to the downward walk on any data.
                if ($parent !== null && $lvl < self::MAX_DEPTH) {
                    $next[$parent] = ($next[$parent] ?? []) + $anchors;
                }
            }
            $frontier = $next;
        }

        // 4. Sum each DISTINCT district once per giant child.
        $out = [];
        foreach ($inside as $giant => $dids) {
            $seats = 0;
            $bonus = 0;
            foreach ($dids as $did => $_) {
                $seats += $districts[$did][0];
                $bonus += $districts[$did][1];
            }
            $out[(string) $giant] = ['seats' => $seats, 'bonus' => $bonus];
        }

        return $out;
    }
}
