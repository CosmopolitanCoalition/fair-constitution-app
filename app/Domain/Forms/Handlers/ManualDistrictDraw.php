<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\BoardProvenance;
use App\Models\User;
use App\Services\ConstitutionalDefaults;
use App\Services\Districting\PopulationRaster;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * F-ELB-008 — Manual District Draw (R-08; design §4.3).
 *
 * The HUMAN counterpart to shortest-splitline (F-ELB-007): for a CHILDLESS LEAF
 * GIANT — a jurisdiction whose whole seat budget exceeds the resolved ceiling
 * but which has no child jurisdictions to compose from — an election-board
 * member draws an intra-jurisdiction district on the map. This handler persists
 * one committed hand-drawn shape as a `district_subdivisions` row (method
 * 'manual') + its `legislature_districts` row + a polymorphic membership row
 * (subdivision_id), inside a DRAFT plan. Activation stays F-ELB-003.
 *
 * Hard gates (all enforced before any write; a failure throws a
 * ConstitutionalViolation and the engine records a rejected audit edge):
 *   - the scope is genuinely a childless leaf giant (entitlement > resolved
 *     ceiling, no children) — manual draw is ONLY for this case (Art. II §8);
 *   - the drawn piece's rounded seats sit in the resolved [floor, ceiling] band
 *     (Art. II §2 / Art. V §3, amendable — never a literal 5/9);
 *   - the piece is a single contiguous polygon (Art. II §8);
 *   - the piece lies inside the giant's own boundary;
 *   - the piece does not overlap a sibling drawn piece already in the plan.
 *
 * Population is the AGGREGATE worldpop raster sum (population_within_multi) —
 * never raw locations (§5 P1). The giant's own clamp district (the one
 * `clamped_pending_subdivision_capability` stub seating it at the ceiling) is
 * superseded in this plan the first time a piece is drawn.
 */
class ManualDistrictDraw implements FormHandler
{
    public function __construct(
        private readonly PopulationRaster $raster,
    ) {}

    public function module(): string
    {
        return 'elections';
    }

    public function event(): string
    {
        return 'district.drawn';
    }

    public function requiredRoles(): array
    {
        return ['R-08'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $legislatureId = (string) ($payload['legislature_id'] ?? '');
        $scopeId = (string) ($payload['scope_id'] ?? '');
        $mapId = (string) ($payload['map_id'] ?? '');
        $geoJson = $payload['geojson'] ?? null;
        $label = trim((string) ($payload['label'] ?? ''));
        $year = (int) ($payload['population_year'] ?? 2023);
        // Autoseed-only (LeafGiantResolver sets it when the recompute IS the
        // plan): a marginally sub-floor piece files as the SAME recorded
        // floor_override posture composite bins carry (Art. II §2 — the
        // assessor treats those rows as postures, not violations). A human
        // previewed commit never sets it — a human can redraw.
        $floorPosture = (bool) ($payload['floor_posture'] ?? false);

        if (is_array($geoJson)) {
            $geoJson = json_encode($geoJson);
        }
        if (! is_string($geoJson) || $geoJson === '') {
            throw new ConstitutionalViolation(__('F-ELB-008 requires a drawn polygon (geojson).'),
                'CGA Forms Catalog (F-ELB-008)'
            );
        }

        $leg = DB::table('legislatures')->where('id', $legislatureId)->whereNull('deleted_at')->first();
        if ($leg === null) {
            throw new ConstitutionalViolation(__('F-ELB-008 targets an unknown legislature.'), 'CGA Forms Catalog (F-ELB-008)');
        }

        $map = DB::table('legislature_district_maps')->where('id', $mapId)->whereNull('deleted_at')->first();
        if ($map === null || $map->legislature_id !== $leg->id) {
            throw new ConstitutionalViolation(__('F-ELB-008 targets an unknown district map.'), 'CGA Forms Catalog (F-ELB-008)');
        }
        if ($map->status !== 'draft') {
            // SETUP-context exception, same posture as the provenance skip below:
            // during Initial Setup the FOUNDING map IS the active map — there is no
            // standing government to run the draft → approval → vote procedure
            // (that begins at map v2), so the founder/system draws v1 directly.
            // Governed context keeps drafts-only.
            $activeFoundingMap = $map->status === 'active'
                && BoardProvenance::inSetupContext((string) $leg->jurisdiction_id);
            if (! $activeFoundingMap) {
                throw new ConstitutionalViolation(__('District map [:id] is not a draft (status: :status) — a standing government drafts new plans and votes them active.', ['id' => $map->id, 'status' => $map->status]),
                    'CGA Forms Catalog (F-ELB-008)'
                );
            }
        }

        // An operator-chosen label must be unique per plan among LIVE rows (the
        // partial unique index) — refuse a duplicate up front, with the other
        // cheap input gates, so the filing fails with a citation before any
        // raster work and never as a raw 23505 out of the database.
        if ($label !== '') {
            $labelTaken = DB::table('district_subdivisions')
                ->where('map_id', $mapId)
                ->where('label', $label)
                ->whereNull('deleted_at')
                ->exists();
            if ($labelTaken) {
                throw new ConstitutionalViolation(__('A drawn district named ":label" already exists in this plan — choose another label.', ['label' => $label]),
                    'CGA Forms Catalog (F-ELB-008)'
                );
            }
        }

        // SCOPE (R-08): a HUMAN board member may only draw districts for a legislature whose jurisdiction's
        // board they sit on — the role gate proves a seat on SOME board, board-blind. The system path (null
        // actor) bypasses (the engine bypasses the role gate for a system filing).
        //
        // SETUP-context exception (Art. II bootstrap posture — operator ruling, map v1/map v2):
        // the FOUNDING map is drawn during Initial Setup, before any government exists, so it
        // carries no election-board requirement — the institution that would hold provenance
        // has not been stood up yet (the bootstrap board's synthetic user_id-NULL member is
        // the system, not a government). While the legislature's jurisdiction has no
        // human-seated active board, the OPERATOR (the founder building the world) files
        // without a seat. The first human seated on an active board ends the context — map
        // version 2 onward is drafted by the standing government, and own-seat provenance
        // binds exactly as before. Non-operator humans get no exception in any context: they
        // fail the R-08 role gate or the own-seat resolution below, citation intact.
        if ($actor !== null && ! BoardProvenance::isFounderInSetupContext($actor, (string) $leg->jurisdiction_id)) {
            $board = BoardProvenance::boardForJurisdiction((string) $leg->jurisdiction_id, 'F-ELB-008');
            BoardProvenance::resolveMemberOnBoard($actor, $board, 'F-ELB-008');
        }

        $giant = DB::table('jurisdictions')->where('id', $scopeId)->whereNull('deleted_at')->first();
        if ($giant === null || $giant->geom === null) {
            throw new ConstitutionalViolation(__('F-ELB-008 targets an unknown jurisdiction.'), 'CGA Forms Catalog (F-ELB-008)');
        }

        $floor = ConstitutionalDefaults::floor($leg->jurisdiction_id);
        $ceiling = ConstitutionalDefaults::ceiling($leg->jurisdiction_id);

        // The scope must be a CHILDLESS LEAF GIANT — manual draw exists for
        // no other case (composite districts every child-bearing scope).
        // ONE-FRAME LAW (2026-07-19): the test + budget are the SHARED
        // detector's (LeafGiantResolver::context → the cascade's local
        // frame), so the handler, the panel, and the mass sweep can never
        // disagree about what a leaf giant is. The old root-flat-share test
        // refused nested giants (a child dominating a sub-scope) that the
        // composite had lawfully excluded — territory with no path to a
        // district. Direct children of the root are unchanged (the root's
        // local frame IS the root frame).
        $ctx = app(\App\Services\Districting\LeafGiantResolver::class)
            ->context($legislatureId, $scopeId);
        if ($ctx === null) {
            $childCount = (int) DB::table('jurisdictions')
                ->where('parent_id', $scopeId)->whereNull('deleted_at')->count();
            throw new ConstitutionalViolation(__(':name is not a childless leaf giant at its parent\'s scope (:childcount children) — manual line-drawing applies only to the case composite cannot: a giant with no children.', ['name' => $giant->name, 'childcount' => $childCount]),
                'Art. II §8'
            );
        }

        // Whole seat budget the giant divides into (the cascade budget) and
        // the local quota for the pieces.
        $giantPop = (int) $giant->population;
        $S = (int) $ctx['budget'];
        $quota = $giantPop / max($S, 1);
        // ONE FRAME (2026-09-02): a piece measures as share-of-grid x the
        // stored population, and the quota is stored population / S, so the
        // row cancels: fractional seats = S x share. Proportion is all that
        // survives, exactly the leaf law — no plan-side quota may replace
        // this quota (a pixel quota against a row-scaled pop inflated
        // Alamudun's 9-seat slice to "58 seats" on 2026-09-02).

        // Geometry validation in one round-trip: contiguity, within the giant,
        // and the piece's part census for persistence.
        //
        // CONTIGUITY RULE (2026-07-17 LA-County islands ruling; COMPONENT
        // census 2026-07-20, the scattered-remainder class): a giant whose
        // OWN territory is non-contiguous can only be districted if its
        // detached components ride WHOLE inside some district. Part counting
        // cannot express that law — source data stores loosely-touching
        // rings as separate components, and a blade side's union merges a
        // cut chunk with the whole islands it touches, so the same lawful
        // shape can surface as any number of parts. The census therefore
        // counts against the COMPONENTS themselves: the piece may cut at
        // most ONE landmass (one component partially present), and that cut
        // territory must be ONE connected chunk. Whole components ride in
        // any number, merged or not; two chunks of one landmass, or cuts of
        // two different landmasses, refuse exactly as ever (Art. II §8 —
        // the one-fragment LAW is unchanged; only its bookkeeping is
        // merge-proof now).
        // A MACHINE piece (planned_seats present) needs only its part
        // count, emptiness and containment. The component census fed the
        // fragment refusal, which the leaf law does not apply to machine
        // pieces, so it is skipped for them (2026-09-02: thousands of
        // per-landmass intersections per piece on an archipelago).
        $machinePiece = is_int($payload['planned_seats'] ?? null);
        \App\Services\Districting\LeafGiantResolver::stepBegin('leaf.census');
        try {
            $geo = self::partCensus($geoJson, $scopeId, ! $machinePiece);
        } finally {
            \App\Services\Districting\LeafGiantResolver::stepEnd('leaf.census');
        }

        if ($geo === null || (bool) $geo->empty) {
            throw new ConstitutionalViolation(__('The drawn polygon is empty or invalid.'), 'Art. II §2');
        }
        $parts = (int) $geo->parts;
        $cutComponents = (int) $geo->cut_components;
        $fragmentPieces = (int) $geo->fragment_pieces;
        // CONTIGUITY IS A HOPE, NOT A GATE (operator ruling 2026-09-02): the
        // fragment refusal was an incorrect reading of Art. II §8 — the
        // composite side has filed non-contiguous districts all along
        // (Los Angeles County, USA map: mainland + Catalina + San Clemente).
        // A MACHINE piece (planned_seats present: box, mask, components)
        // files with its parts recorded and is_contiguous scored, never
        // refused. The hand-draw path keeps the refusal as guidance.
        if (! $machinePiece && ($cutComponents > 1 || $fragmentPieces > 1)) {
            throw new ConstitutionalViolation(__('A district may not fragment :name\'s territory (the drawn shape cuts :cutcomponents separate landmasses and carries the cut territory in :fragmentpieces disconnected chunks — at most one connected cut fragment of one landmass is allowed).', ['name' => $giant->name, 'cutcomponents' => $cutComponents, 'fragmentpieces' => $fragmentPieces]),
                'Art. II §8'
            );
        }
        if (! (bool) $geo->within) {
            throw new ConstitutionalViolation(__('The drawn district extends outside :name\'s boundary.', ['name' => $giant->name]),
                'Art. II §8'
            );
        }

        // The piece's population and seat entitlement (pieceCount): a
        // machine piece records the plan's own lossless pixel partition and
        // runs NO raster measurement; a hand-drawn piece measures with the
        // SAME zero-coverage fallback the planners use.
        $count = $this->pieceCount($scopeId, $year, $S, $quota, $geoJson, $payload);
        $pop = $count['pop'];
        $popSource = $count['source'];
        $fractional = $count['fractional'];
        $seats = $count['seats'];

        // THE LEAF LAW (operator ruling 2026-09-02, the Okhotsky 9+5 on 18):
        // for a leaf the head fixes the seat vector IN ADVANCE (18 -> 9/9
        // inside the band); the cut splits whatever population exists in
        // that same proportion; the row-versus-raster gap never enters. A
        // machine piece therefore files its PLANNED seats, always. PLAN
        // PARITY (operator ruling 2026-07-26: drift is ALWAYS wrong): the
        // planned vector sums to the head, and that is the law.
        // The fractional share above is the plan's own partition for a
        // machine piece (pieceCount) and the measured share for a hand-drawn
        // piece. Either share is a WITNESS: a share more than one seat away
        // from the planned seats is logged for the record and never changes
        // the seats.
        $plannedSeats = $payload['planned_seats'] ?? null;
        if (is_int($plannedSeats)
            && $plannedSeats >= 1
            && $plannedSeats <= $ceiling
            && ($plannedSeats >= $floor || $floorPosture)
        ) {
            // THE MEASUREMENT IS A WITNESS, NOT A JUDGE (operator law
            // 2026-09-02).
            if (abs($fractional - $plannedSeats) > 1.0) {
                \Illuminate\Support\Facades\Log::warning('district filing: measurement disagrees with the plan (planned seats kept)', [
                    'scope_id' => $scopeId, 'planned' => $plannedSeats,
                    'measured_fractional' => round($fractional, 2), 'measured_pop' => $pop, 'source' => $popSource,
                ]);
            }
            $seats = $plannedSeats;
        }

        // Band gate: a ceiling violation or an empty/zero-seat piece always
        // refuses. A sub-floor piece refuses on the HUMAN path (redraw it),
        // but files as the recorded floor_override posture on the autoseed
        // path (pixel granularity means the best achievable cut of a small
        // scope can round one piece just under floor — the same posture the
        // composite side's sub-floor bins record, seated by nearest rounding
        // with no total-forcing).
        if ($seats < 1 || $seats > $ceiling || ($seats < $floor && ! $floorPosture)) {
            throw new ConstitutionalViolation(__('The drawn district holds :pop people (:fractional of the local quota :quota) — :seats seats, outside the resolved band [:floor, :ceiling]. Redraw it larger or smaller.', ['pop' => ReaderLanguage::number($pop), 'fractional' => ReaderLanguage::number((float) $fractional, 2), 'quota' => ReaderLanguage::number((float) $quota, 1), 'seats' => (int) ($seats), 'floor' => (int) ($floor), 'ceiling' => (int) ($ceiling)]),
                'Art. II §2'
            );
        }

        // No overlap with a sibling piece already drawn in this plan.
        $overlap = DB::selectOne(
            'SELECT count(*) AS n
               FROM district_subdivisions ds
              WHERE ds.map_id = ?
                AND ds.parent_jurisdiction_id = ?
                AND ds.deleted_at IS NULL
                AND ST_Overlaps(ds.geom, ST_Multi(ST_MakeValid(ST_GeomFromGeoJSON(?))))',
            [$mapId, $scopeId, $geoJson]
        );
        if ((int) ($overlap->n ?? 0) > 0) {
            throw new ConstitutionalViolation(__('The drawn district overlaps a district already drawn in this plan — voter pools may not overlap.'),
                'Art. II §8'
            );
        }

        // ── Persist ──────────────────────────────────────────────────────────
        // Supersede the giant's clamp district in THIS plan the first time a
        // piece is drawn (the stub that seats the whole giant at the ceiling).
        $clampDistrictIds = DB::table('legislature_districts AS ld')
            ->join('legislature_district_jurisdictions AS ldj', 'ldj.district_id', '=', 'ld.id')
            ->where('ld.map_id', $mapId)
            ->where('ld.jurisdiction_id', $scopeId)
            ->where('ldj.jurisdiction_id', $scopeId)
            ->whereNull('ld.deleted_at')
            ->pluck('ld.id');
        if ($clampDistrictIds->isNotEmpty()) {
            DB::table('legislature_districts')->whereIn('id', $clampDistrictIds)->update(['deleted_at' => now()]);
        }

        $nextNumber = (int) DB::table('legislature_districts')
            ->where('legislature_id', $legislatureId)
            ->where('map_id', $mapId)
            ->where('jurisdiction_id', $scopeId)
            ->whereNull('deleted_at')
            ->max('district_number');
        $nextNumber++;

        if ($label === '') {
            // Auto-label numbering is collision-proof by construction: the live
            // district_number sequence resets when districts are cleared, but a
            // label may survive as a soft-deleted ghost (or a live row from an
            // operator's own naming) — so start from the HIGHEST number any
            // label on this map+scope has ever carried (soft-deleted rows
            // included; DB::table applies no soft-delete scope), then bump
            // until the label is free among live rows. A 23505 out of the
            // partial unique index must be unreachable from this path.
            $labelBase = "{$giant->name} — drawn district ";
            $maxLabelNumber = (int) DB::table('district_subdivisions')
                ->where('map_id', $mapId)
                ->where('parent_jurisdiction_id', $scopeId)
                ->where('label', 'like', $labelBase.'%')
                ->selectRaw("MAX(NULLIF(substring(label from '[0-9]+$'), '')::int) AS n")
                ->value('n');

            $n = max($nextNumber, $maxLabelNumber + 1);
            $label = $labelBase.$n;
            while (DB::table('district_subdivisions')
                ->where('map_id', $mapId)
                ->where('label', $label)
                ->whereNull('deleted_at')
                ->exists()) {
                $label = $labelBase.(++$n);
            }
        }

        $subdivisionId = (string) Str::uuid();
        DB::statement(
            "INSERT INTO district_subdivisions
                (id, map_id, parent_jurisdiction_id, method, label, geom, centroid,
                 population, population_source, population_year, fractional_seats, seats, status,
                 created_at, updated_at)
             VALUES
                (?, ?, ?, 'manual', ?,
                 ST_Multi(ST_MakeValid(ST_GeomFromGeoJSON(?))),
                 ST_Centroid(ST_MakeValid(ST_GeomFromGeoJSON(?))),
                 ?, ?, ?, ?, ?, 'draft', now(), now())",
            [$subdivisionId, $mapId, $scopeId, $label, $geoJson, $geoJson, $pop, $popSource, $year, $fractional, $seats]
        );

        $districtId = (string) Str::uuid();
        DB::table('legislature_districts')->insert([
            'id' => $districtId,
            'legislature_id' => $legislatureId,
            'map_id' => $mapId,
            'jurisdiction_id' => $scopeId,
            'district_number' => $nextNumber,
            'seats' => $seats,
            'target_population' => $pop,
            'actual_population' => $pop,
            'fractional_seats' => round($fractional, 6),
            'floor_override' => $seats < $floor,
            'status' => 'active',
            // Honest part census: a piece carrying whole detached components
            // (islands) is multi-part and counted non-contiguous, exactly like
            // the composite side's nc statistics.
            'num_geom_parts' => $parts,
            'is_contiguous' => $parts === 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('legislature_district_jurisdictions')->insert([
            'id' => (string) Str::uuid(),
            'district_id' => $districtId,
            'subdivision_id' => $subdivisionId,
        ]);

        // Convex-hull ratio for the map-quality panel, straight from the drawn geom.
        DB::statement(
            'UPDATE legislature_districts ld SET convex_hull_ratio = (
                 SELECT ST_Area(ds.geom) / NULLIF(ST_Area(ST_ConvexHull(ds.geom)), 0)
                   FROM district_subdivisions ds WHERE ds.id = ?
             ) WHERE ld.id = ?',
            [$subdivisionId, $districtId]
        );

        if ($actor !== null) {
            app(\App\Services\AchievementService::class)->awardSelf($actor, 'ACH-ELB-004');
        }

        return [
            'legislature_id' => $legislatureId,
            'jurisdiction_id' => $scopeId,
            'map_id' => $mapId,
            'subdivision_id' => $subdivisionId,
            'district_id' => $districtId,
            'district_number' => $nextNumber,
            'seats' => $seats,
            'population' => $pop,
            'fractional_seats' => round($fractional, 6),
            'giant_seat_budget' => $S,
            'clamp_superseded' => $clampDistrictIds->isNotEmpty(),
        ];
    }

    /**
     * The piece's population, fractional seats and source.
     *
     * THE ORIGINAL COUNT IS THE RECORD (operator ruling 2026-09-02): the
     * planner partitioned the scope's pixels losslessly, every pixel on
     * exactly one side, the sides summing to the scope. A MACHINE piece
     * (planned_seats with plan_pop and plan_total_pop) records that count:
     * pop = plan_pop, fractional seats = S x plan_pop / plan_total_pop.
     * No raster measurement runs for it. The leaf law fixes its seats in
     * advance, so a re-measurement changed nothing and cost a full-grid
     * ray-cast per piece (dropped 2026-09-02).
     *
     * A HAND-DRAWN piece measures: the half-plane chain when the payload
     * carries cut_path (pure arithmetic over the planning grid, island mass
     * added: the Kujalleq class), else the ray-cast share of the planning
     * grid with the same zero-coverage fallback the planners use.
     *
     * @return array{pop:int, fractional:float, seats:int, source:string}
     */
    public function pieceCount(string $scopeId, int $year, int $S, float $quota, string $geoJson, array $payload): array
    {
        $planPop = (int) ($payload['plan_pop'] ?? 0);
        $planTotal = (int) ($payload['plan_total_pop'] ?? 0);
        if (is_int($payload['planned_seats'] ?? null) && $planPop > 0 && $planTotal > 0) {
            $fractional = $S * $planPop / $planTotal;

            return [
                'pop'        => $planPop,
                'fractional' => $fractional,
                'seats'      => (int) round($fractional),
                // The basis the plan partitioned on names the source (the
                // subdivisions table's CHECK constraint names the bases).
                'source'     => $this->raster->basis($scopeId, $year) === 'area' ? 'area_proportional' : 'worldpop_raster',
            ];
        }

        $cutPath = $payload['cut_path'] ?? null;
        $islandPop = (float) ($payload['island_pop'] ?? 0);
        $measure = is_array($cutPath)
            ? $this->raster->measureByCutPath($scopeId, $cutPath, $year, $islandPop)
            : $this->raster->measureWithFallback($scopeId, $geoJson, $year);
        $fractional = $this->raster->impliedSeats((int) $measure['pop'], $quota);

        return [
            'pop'        => (int) $measure['pop'],
            'fractional' => $fractional,
            'seats'      => (int) round($fractional),
            'source'     => (string) $measure['source'],
        ];
    }

    /**
     * The Art. II §8 COMPONENT census — merge-proof by construction: instead
     * of classifying the piece's parts (which union-merging distorts), it
     * asks the scope's own components what happened to them.
     *   cut_components  — components PARTIALLY present in the piece (their
     *                     in-piece share within (2%, 98%) — the thresholds
     *                     absorb the 1e-8° interior shave and boundary
     *                     slivers). Lawful maximum: 1.
     *   fragment_pieces — connected chunks the cut territory forms inside
     *                     the piece (chunks under 1% of the cut ignored as
     *                     noise). Lawful maximum: 1.
     * Whole components (≥98% present) ride in any number, merged or not.
     * Public + static so the constitutional pin can interrogate the exact
     * arithmetic the handler enforces (FragmentAccountingTest).
     *
     * $componentCensus = false (machine pieces, 2026-09-02) returns the part
     * count, containment and emptiness only, with cut_components and
     * fragment_pieces reported as 0: the fragment refusal does not apply to
     * a machine piece, so its per-landmass intersections are not computed.
     *
     * THE STORED PARTS FIRST (2026-09-02): when the session already holds
     * the scope's dissolved parts (SubdivisionAutoseedService::scopePartsRef,
     * filled once per scope by the ladder) the landmasses come from that
     * store; a human draw with no stored parts dissolves live, as before.
     * The intersection of the piece with a touched landmass is computed
     * ONCE per landmass and reused by the share test and the chunk dump.
     *
     * @return object{parts:int, cut_components:int, fragment_pieces:int, within:bool, empty:bool}|null
     */
    public static function partCensus(string $geoJson, string $scopeId, bool $componentCensus = true): ?object
    {
        if (! $componentCensus) {
            return DB::selectOne(
                'WITH d AS (
                     SELECT ST_MakeValid(ST_GeomFromGeoJSON(:gj)) AS g
                 ),
                 gi AS (
                     SELECT ST_MakeValid(geom) AS g FROM jurisdictions WHERE id = :scope
                 )
                 SELECT
                     ST_NumGeometries(ST_Multi((SELECT g FROM d)))              AS parts,
                     0                                                          AS cut_components,
                     0                                                          AS fragment_pieces,
                     ST_CoveredBy((SELECT g FROM d), (SELECT g FROM gi))        AS within,
                     ST_IsEmpty((SELECT g FROM d))                              AS empty',
                ['gj' => $geoJson, 'scope' => $scopeId]
            );
        }

        $stored = \App\Services\Districting\SubdivisionAutoseedService::hasScopeParts($scopeId);
        $gcomps = $stored
            ? 'SELECT g AS c FROM '.\App\Services\Districting\SubdivisionAutoseedService::SCOPE_PARTS_TABLE.'
                WHERE scope = :scope_parts
                  AND 2 * area_m2 / NULLIF(perim_m, 0) >= 0.5'
            // TRUE landmasses: UnaryUnion dissolves loosely-touching rings
            // AND overlapping duplicate slivers (scattered-remainder data
            // noise) into the connected landmasses the law protects (the
            // Penamaluru class). DEGENERATE RIBBONS, landmasses with
            // effective width under ~1 m (2*area/perimeter < 0.5 m), are
            // boundary noise, not territory: censused on the same
            // de-minimis footing as the interior shave.
            : 'SELECT c FROM (
                   SELECT (ST_Dump(ST_UnaryUnion((SELECT g FROM gi)))).geom AS c
               ) t
               WHERE 2 * ST_Area(c::geography)
                     / NULLIF(ST_Perimeter(c::geography), 0) >= 0.5';
        $bindings = ['gj' => $geoJson, 'scope' => $scopeId];
        if ($stored) {
            $bindings['scope_parts'] = $scopeId;
        }

        return DB::selectOne(
            'WITH d AS (
                 SELECT ST_MakeValid(ST_GeomFromGeoJSON(:gj)) AS g
             ),
             gi AS (
                 SELECT ST_MakeValid(geom) AS g FROM jurisdictions WHERE id = :scope
             ),
             gcomps AS ('.$gcomps.'),
             cutcomps AS (
                 SELECT gc.c, x.ig, ST_Area(x.ig) AS ia
                   FROM (SELECT c FROM gcomps
                          WHERE ST_Intersects((SELECT g FROM d), c)) gc
                  CROSS JOIN LATERAL (
                      SELECT ST_Intersection((SELECT g FROM d), gc.c) AS ig
                  ) x
                  WHERE ST_Area(x.ig) > 0.02 * ST_Area(gc.c)
                    AND ST_Area(x.ig) < 0.98 * ST_Area(gc.c)
             ),
             fragchunks AS (
                 SELECT (ST_Dump(ST_CollectionExtract(ST_MakeValid(cc.ig), 3))).geom AS fg,
                        cc.ia
                   FROM cutcomps cc
             )
             SELECT
                 ST_NumGeometries(ST_Multi((SELECT g FROM d)))              AS parts,
                 (SELECT count(*) FROM cutcomps)                            AS cut_components,
                 (SELECT count(*) FROM fragchunks
                   WHERE ST_Area(fg) > 0.01 * ia)                           AS fragment_pieces,
                 ST_CoveredBy((SELECT g FROM d), (SELECT g FROM gi))        AS within,
                 ST_IsEmpty((SELECT g FROM d))                              AS empty',
            $bindings
        );
    }
}
