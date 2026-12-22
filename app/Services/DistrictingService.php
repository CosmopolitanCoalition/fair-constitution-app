<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WI-B3 — DistrictingService: the district auto-composite algorithm,
 * extracted MECHANICALLY from LegislatureController (2026-06-12) so the
 * election scheduling path (F-ELB-001 / ScheduleGeneralElectionJob, design
 * PHASE_B_DESIGN_schema_lifecycle §B.4 — San Marino initial-map
 * auto-generation, WI-B7) can run it without an HTTP controller.
 *
 * EVERY method body below is byte-identical to its controller original —
 * battle-tested code, moved not refactored. The controller now delegates
 * (thresholds / computeSeatBudget / computeNonGiantQuota /
 * recomputeDistrict / runAutoCompositeForScope / publishMassProgress keep
 * their exact signatures there). Constitutional thresholds resolve through
 * ConstitutionalDefaults exactly as before.
 *
 * Per-request memos (legislature rows, seat budgets) live on the instance;
 * the controller holds one instance per request (constructor injection),
 * preserving the original memoization scope.
 *
 * 2026-07-08 DOCTRINE REWORK (constitutional review: operator-sanctioned) —
 * the auto-composite search no longer matches the controller originals.
 * The objective function now encodes the operator's manual-districting
 * doctrine, validated against his Manual Draft 1 (50/81 scopes better on
 * equality, worst district 8.27% vs auto's 32.32%):
 *   floor/ceiling inviolable → population balance (banded) → contiguity
 *   (breaks are purchasable; fragments kept close) → compactness →
 *   seat-mix/UPD optimality (abandoned first).
 * Mechanisms: integer seat-quota targets with dynamic retargeting
 * (optimalIntegerTargets), population-anchor seeding, deliberate-break
 * rebalancing (breakRebalance), fragment-proximity scoring (fragment_gap),
 * and the scoreRank()/scoreBeats() comparator.
 *
 * APPORTIONMENT LAW (operator ruling 2026-07-13 — there is NO Webster /
 * Sainte-Laguë / largest-remainder method anywhere in this legislature):
 * the root's cube-root total splits to children by population share, each
 * child's own row over the sum of the direct children's own rows (THE
 * LEVEL LAW below); children whose share would round past the
 * ceiling (≥ ceiling+0.5) round to NEAREST WHOLE immediately and lock; the budget
 * minus the locked giants redistributes among the rest, repeating down the
 * layers (computeSeatBudget + Steps 2-5). Drawn districts then round to
 * nearest INDEPENDENTLY (Step 11) — no total-forcing, no rebudgeting after
 * the giant split. A pool whose drawn districts miss whole multiples seats
 * a drifted total; that is the drawing's defect to fix by redrawing.
 *
 * THE LEVEL LAW (operator ruling 2026-08-30, his walk): every seat split
 * reads exactly ONE level — the direct children's own population rows.
 * Each child's own row is its numerator; the sum of the children's own
 * rows is the denominator; drilling into a giant starts the same
 * calculation fresh over that giant's direct children's own rows; the
 * root's chamber sizes from the root's OWN row. One split, one level, one
 * frame (levelRows). Three landings make every total exact (the Germany
 * 439 convergence, 2026-08-30): the fixed-composition seat landing at
 * Step 11, the all-giant lock landing in giantChildrenForScope, and the
 * stale-scope purge after every full-map sweep.
 */
class DistrictingService
{
    /**
     * Resolve the three constitutional fractional-seats thresholds used
     * throughout the district-mapper. With default 5/9 settings these
     * return 9.5 / 5.0 / 4.5 (matching the historical hardcoded literals).
     * With operator-set 3/7 they return 7.5 / 3.0 / 2.5.
     *
     * @return array{giant: float, floor: float, override: float}
     *   giant    — fractional ≥ giant must be split (ceiling + 0.5)
     *   floor    — composite fractional sum ≥ floor rounds to ≥ floor
     *   override — fractional < override triggers a floor-override flag
     */
    public function thresholds(string $jurisdictionId): array
    {
        return [
            'giant'    => ConstitutionalDefaults::giantThreshold($jurisdictionId),
            'floor'    => ConstitutionalDefaults::floorBoundary($jurisdictionId),
            'override' => ConstitutionalDefaults::floorOverrideBoundary($jurisdictionId),
        ];
    }

    /** Per-request memo for getLegislature(). */
    private array $legislatureMemo = [];

    /** Per-request memo for the level-law reader (levelRows). */
    private array $levelRowsMemo = [];

    /** Per-request memo over the shape-stats store. */
    private array $shapeStatsMemo = [];

    /**
     * THE SHAPE-STATS STORE (operator order 2026-08-30): hull ratio, part
     * count and contiguity are pure functions of the member set, so they
     * are computed once per unique set and recalled forever after. The
     * fingerprint is md5 of the sorted member ids. The store holds three
     * numbers, never geometry.
     */
    private function shapeFingerprint(array $jids): string
    {
        $ids = array_map('strval', $jids);
        sort($ids);

        return md5(implode(',', $ids));
    }

    private function shapeStatsLookup(string $fp): ?object
    {
        if (array_key_exists($fp, $this->shapeStatsMemo)) {
            return $this->shapeStatsMemo[$fp];
        }
        try {
            $row = DB::table('district_shape_stats')->where('member_fingerprint', $fp)->first();
        } catch (\Throwable) {
            $row = null;   // pre-migration boxes: the store is optional
        }

        return $this->shapeStatsMemo[$fp] = $row;
    }

    private function shapeStatsStore(string $fp, ?float $chr, ?int $parts, ?bool $contiguous, bool $kept): void
    {
        try {
            DB::statement('
                INSERT INTO district_shape_stats
                    (member_fingerprint, convex_hull_ratio, num_geom_parts, is_contiguous, kept, created_at)
                VALUES (?, ?, ?, ?, ?, now())
                ON CONFLICT (member_fingerprint) DO UPDATE
                    SET convex_hull_ratio = COALESCE(district_shape_stats.convex_hull_ratio, EXCLUDED.convex_hull_ratio),
                        num_geom_parts    = COALESCE(district_shape_stats.num_geom_parts, EXCLUDED.num_geom_parts),
                        is_contiguous     = COALESCE(district_shape_stats.is_contiguous, EXCLUDED.is_contiguous),
                        kept              = district_shape_stats.kept OR EXCLUDED.kept
            ', [$fp, $chr, $parts, $contiguous, $kept]);
            $this->shapeStatsMemo[$fp] = (object) [
                'member_fingerprint' => $fp,
                'convex_hull_ratio'  => $chr,
                'num_geom_parts'     => $parts,
                'is_contiguous'      => $contiguous,
                'kept'               => $kept,
            ];
        } catch (\Throwable) {
            // The store is an accelerator, never load-bearing.
        }
    }

    /**
     * THE LEVEL LAW (operator ruling 2026-08-30, his walk): every seat
     * split reads exactly ONE level — the direct children's own population
     * rows. The child's own row is every numerator; the sum of the
     * children's rows is the denominator; drilling into a giant starts the
     * same calculation fresh over ITS direct children's rows. No number
     * from the level above ever crosses down. The memo lives on the
     * instance only — a base pinned across population writes minted the
     * Founding-Map Bayern 70/71.
     *
     * @return array<string, int> direct live child id => its own population row
     */
    public function levelRows(string $parentId): array
    {
        if (isset($this->levelRowsMemo[$parentId])) {
            return $this->levelRowsMemo[$parentId];
        }

        $out = [];
        $rows = DB::table('jurisdictions')
            ->where('parent_id', $parentId)
            ->whereNull('deleted_at')
            ->pluck('population', 'id');
        foreach ($rows as $id => $pop) {
            $out[(string) $id] = (int) $pop;
        }

        return $this->levelRowsMemo[$parentId] = $out;
    }

    /**
     * Shared-border lengths for the scope currently being autoseeded, keyed
     * "j1|j2" with j1 < j2 (the Step-7 adjacency query's ordering). Feeds the
     * cut_length shape signal in scoreConfiguration() (round 10). Populated per
     * runAutoCompositeForScope() invocation; empty means the signal is neutral
     * (reflection-driven scoring in tests stays byte-compatible).
     */
    private array $borderLen = [];

    /**
     * Monotonic ns of the last progress beat — the heartbeat throttle's clock
     * (2026-08-09, the re-run loop). hrtime, never microtime: a wall-clock jump
     * mid-scope would either silence the beat or flood it, and this signal is
     * what stands between a long scope and being reclaimed as dead.
     */
    private float $lastBeatNs = 0.0;

    /** Resolved heartbeat gap in ns — config() is too costly for a 639-iteration loop. */
    private ?int $beatGapNs = null;

    /**
     * THE BEAT CONNECTION (2026-09-02, the composite transaction split): the
     * named connection publishMassProgress writes a lane's liveness rows
     * through. Same env as 'pgsql' (config/database.php); a separate session,
     * so a beat never joins the lane's work transaction and commits at once.
     */
    public const BEAT_CONNECTION = 'pgsql_beat';

    /**
     * THE K-LOOP EARLY EXIT (2026-09-02, the composite planner cost): once a
     * component's incumbent is EXACT (seat_drift 0), this many consecutive k
     * values that fail to beat it end the k-loop. The loop never ends on
     * misses while no exact landing exists.
     */
    private const K_LOOP_MISS_LIMIT = 2;

    /**
     * Member cap shared by the final-drawing polish passes (hullRepairPass,
     * comparatorPolishPass): above it a pass returns its bins untouched. The
     * standard maps' polish wins live in the small bisected scopes.
     */
    private const POLISH_MEMBER_CAP = 150;

    /**
     * THE FAN-OUT SIZE GATE (operator ruling 2026-09-02, the gate27 New York
     * regression): the k-order, the early exit and the builder gate cut the
     * Step 8 candidate set to save time, and the time they save exists only
     * on big components (measured: <50 children 0-1 s, 50-149 children 19 s,
     * >=150 children 88 s at the median). Below this member count the full
     * search runs exactly as before (ascending k, every builder, every
     * bisection candidate): New York's 62 counties lost a 6-district map to
     * a 5-district one with a non-contiguous district for a saving of
     * seconds. Shares the polish passes' cap so there is one number.
     */
    private const FANOUT_CUT_MEMBERS = self::POLISH_MEMBER_CAP;

    /** Ceiling on the 1:1 swap grid per side in hullRepairPass; the pair's size derives the rest. */
    private const HULL_SWAP_CAP = 16;

    /**
     * THE ZERO-POPULATION CLOSE (operator ruling 2026-09-02): the one reason
     * text for a legislature with no residents and no seats. The singles
     * path (SinglesBatchProcessor), the composite arm (Step 1b) and the
     * sweep's finalize all write this string.
     */
    public const ZERO_POPULATION_REASON = 'zero population: no seats to fill';

    /**
     * The work connection's PDO the cached backend pid was read on
     * (workBackendPid). A reconnect replaces the PDO object; the mismatch
     * re-reads the pid. Weak, so the reference never keeps a dead PDO alive.
     *
     * @var \WeakReference<\PDO>|null
     */
    private ?\WeakReference $beatPdoRef = null;

    /** The work connection's postgres backend pid, cached per PDO instance. */
    private ?int $beatWorkPid = null;

    /** Accumulated ms per labelled step, and the call count behind each. */
    private array $stepMs = [];

    private array $stepN = [];

    /** Open step timers, label => start ns. */
    private array $stepOpen = [];

    /** Facts recorded beside the timers (caps, gates, counts), label => facts. */
    private array $stepMeta = [];

    /** Resolved once — the timers sit in hot loops. */
    private ?bool $stepTimingsOn = null;

    /** Per-request memo for computeSeatBudget(). Keyed "{legId}:{jid}". */
    private array $seatBudgetMemo = [];

    /**
     * Per-request memo for giantChildrenForScope(). Keyed "{legId}:{scopeId}".
     * The fixpoint loop is cheap but not free, and computeSeatBudget now asks
     * the parent's table for every child it resolves.
     */
    private array $giantScopeMemo = [];

    /**
     * Memoized legislature row loader. Same row may be needed by several
     * computeSeatBudget() walks during one request.
     */
    private function getLegislature(string $legislatureId): ?object
    {
        if (array_key_exists($legislatureId, $this->legislatureMemo)) {
            return $this->legislatureMemo[$legislatureId];
        }
        $row = DB::table('legislatures')
            ->where('id', $legislatureId)
            ->whereNull('deleted_at')
            ->first();
        // NULL IS NOT A MEMOIZABLE ANSWER (the Bayern 70/71 verdict,
        // 2026-08-30): one transient miss cached here poisoned every
        // downstream budget ask for the instance's whole life. A found row
        // caches; a miss retries next ask.
        if ($row === null) {
            return null;
        }

        return $this->legislatureMemo[$legislatureId] = $row;
    }

    /**
     * The three row reads of the seat cascade, each in one method, so the districts map page can
     * answer the same questions from indexes (Districting\DistrictPageSeats, W-0670). The rows are
     * the contract: a reader changes where a row is read from, never which rows or values it holds.
     */
    protected function cascadeChildRows(string $scopeId): \Illuminate\Support\Collection
    {
        return DB::table('jurisdictions')
            ->where('parent_id', $scopeId)
            ->whereNull('deleted_at')
            ->get(['id', 'population', DB::raw('(geom IS NOT NULL) AS has_geom')]);
    }

    /** The live row (id, parent_id, population) of one jurisdiction, or null. */
    protected function seatSelfRow(string $jurisdictionId): ?object
    {
        return DB::table('jurisdictions')
            ->where('id', $jurisdictionId)
            ->whereNull('deleted_at')
            ->first(['id', 'parent_id', 'population']);
    }

    /** The lawful seats (bonus left out) of the district that holds this jurisdiction, or null. */
    protected function memberSeatRow(string $jurisdictionId, string $legislatureId, ?string $mapId): ?object
    {
        $sql = "
            SELECT (ld.seats - COALESCE(ld.bonus_seats, 0)) AS seats
              FROM legislature_districts ld
              JOIN legislature_district_jurisdictions ldj
                ON ldj.district_id = ld.id
              LEFT JOIN legislature_district_maps m
                ON m.id = ld.map_id
             WHERE ldj.jurisdiction_id = ?
               AND ld.legislature_id  = ?
               AND ld.deleted_at IS NULL
               AND " . ($mapId !== null
                    ? 'ld.map_id = ?'
                    // LEFT JOIN, and map-less districts still count: a district
                    // with no map_id predates the versioned-map era (and is what
                    // the reflection fixtures build). Excluding it would not fix
                    // a stale budget, it would erase a live one.
                    : "(m.id IS NULL OR (m.deleted_at IS NULL AND m.status <> 'archived'))") . "
             ORDER BY ld.seats DESC LIMIT 1
        ";
        $bindings = $mapId !== null
            ? [$jurisdictionId, $legislatureId, $mapId]
            : [$jurisdictionId, $legislatureId];

        return DB::selectOne($sql, $bindings);
    }

    /**
     * Returns the seat count for a jurisdiction at its own scope.
     *
     * Exit paths (first match wins):
     *   1. ROOT     — jurisdiction is the legislature's root jurisdiction:
     *                 return legislatures.type_a_seats.
     *   2. LOOKUP   — jurisdiction is already a member of a non-deleted
     *                 legislature_districts row in this legislature:
     *                 return that row's seats. Cheap gate that covers
     *                 ~all non-giant jurisdictions after autoseed.
     *   3. CASCADE  — only fires when the lookup misses (jurisdiction is
     *                 a GIANT at its parent's scope, so Step 12 never
     *                 inserts a district for it; or parent scope hasn't
     *                 been autoseeded yet). Recursively compute parent's
     *                 budget, then apply Calc A at parent scope:
     *                   Q(parent) = sum_children_pop(parent) / S(parent)
     *                   frac(self) = self.pop / Q(parent)
     *                 Return max(floor, round(frac)).
     *
     * Memoized per request. Recursion depth ≤ ADM hierarchy depth (~5).
     * Works at N layers of nested giants (Earth → China → Guangzhou
     * → Shenzhenxian → …) without code change.
     *
     * The lookup gate (Path 2) keeps the helper bounded when called
     * across many jurisdictions: only giants reach Path 3, and giants
     * are a small fraction of the table.
     *
     * @return int|null  null when chain breaks (no legislature, no
     *                   parent, zero children pop, etc.)
     */
    public function computeSeatBudget(string $jurisdictionId, string $legislatureId, ?string $mapId = null): ?int
    {
        $key = "{$legislatureId}:{$jurisdictionId}:" . ($mapId ?? '-');
        if (array_key_exists($key, $this->seatBudgetMemo)) {
            return $this->seatBudgetMemo[$key];
        }

        $leg = $this->getLegislature($legislatureId);
        // Null is never memoized (the Bayern verdict, 2026-08-30).
        if (!$leg) return null;

        // ── Path 1: ROOT ─────────────────────────────────────────────
        if ($jurisdictionId === $leg->jurisdiction_id) {
            return $this->seatBudgetMemo[$key] = (int) $leg->type_a_seats;
        }

        // ── Path 1.5: A LOCKED GIANT — THE CASCADE OUTRANKS MEMBERSHIP ──
        // (2026-08-09, the Ukraine "+1" flag.) Path 2 below is a shortcut with
        // an unstated precondition: "if this jurisdiction is already seated in
        // a district, that district's seats ARE its budget." True for an
        // ordinary child. FALSE for a giant — a giant's seats are locked by the
        // cascade and its districts live one scope DOWN, drawn to that lock, so
        // a membership row for a giant is either stale or somebody else's
        // scope. Asking membership first let an old seating outrank the law:
        // Ukraine, seated at 9 under the pre-fixpoint classification, kept
        // reporting 9 while its own scope correctly drew 10 — surfacing as
        // "Ukraine: districts total 10 seats (budget 9, +1)", a constitutional
        // flag raised against a map that was right.
        //
        // So the cascade is asked FIRST, for exactly the case it owns, and the
        // membership shortcut still handles everything else.
        $self = $this->seatSelfRow($jurisdictionId);
        if ($self !== null
            && $self->parent_id !== null
            && (string) $self->parent_id !== $jurisdictionId) {   // self-parent data guard
            $parentGiants = $this->giantChildrenForScope((string) $self->parent_id, $legislatureId);
            if (isset($parentGiants[$jurisdictionId])) {
                return $this->seatBudgetMemo[$key] = $parentGiants[$jurisdictionId];
            }
        }

        // ── Path 2: LOOKUP (cheap; gates the recursion) ──────────────
        // If this jurisdiction is already a member of a district in this
        // legislature, return that district's seats. Avoids any cascade
        // work for the common non-giant case.
        //
        // THE MAP MATTERS (2026-08-09, the Serravalle 9-vs-10). This lookup
        // carried no map filter, so it answered from district membership in
        // ANY map of the legislature — including RETIRED ones. The moment a
        // second map exists (and cloning a map to hand-tweak it is the normal
        // way to get one), a jurisdiction seated in an archived draft returned
        // that dead map's seat count and the live cascade never ran: San
        // Marino's cascade locked Serravalle at 10 while this returned the
        // archived bootstrap's 9. A budget that depends on which retired maps
        // happen to still exist is not a budget.
        //
        // An explicit $mapId answers from that map alone. Unqualified callers
        // get every NON-archived map, which preserves the load-bearing in-run
        // behaviour — a sweep building a draft must keep seeing the districts
        // it is inserting — while retired maps stop voting.
        $row = $this->memberSeatRow($jurisdictionId, $legislatureId, $mapId);
        if ($row) {
            return $this->seatBudgetMemo[$key] = (int) $row->seats;
        }

        // ── Path 3: CASCADE — only when lookup missed ────────────────
        // Reaches here when an ORDINARY child has no district membership yet:
        // the parent scope's autoseed hasn't run (first-time-create path), or
        // it sits outside every drawn district. Giants never reach here —
        // Path 1.5 answers them from the cascade, which is the whole point.
        // ($self was already loaded by Path 1.5 — giants are resolved there.)
        if (!$self || !$self->parent_id) {
            return null;   // null is never memoized (2026-08-30)
        }

        $parentBudget = $this->computeSeatBudget($self->parent_id, $legislatureId);
        if ($parentBudget === null) {
            return null;   // null is never memoized (2026-08-30)
        }

        // Calc A — THE LEVEL LAW (operator ruling 2026-08-30, his walk):
        //         Q(parent) = Σ direct-children rows / S(parent);
        //         frac(self) = self's own row / Q(parent).
        // Every split reads ONE level: the direct children's own rows give
        // every numerator, and their sum gives the denominator. No number
        // from the level above ever crosses down; drilling a giant starts
        // the same calculation fresh over ITS direct children's rows. The
        // sum of all parent-children fracs equals S(parent) exactly, so
        // chaining stays budget-exact at every level.
        $siblings = $this->levelRows((string) $self->parent_id);
        $parentChildrenPop = array_sum($siblings);
        if ($parentChildrenPop <= 0) {
            return null;   // null is never memoized (2026-08-30)
        }

        $parentLocalQuota = $parentChildrenPop / max($parentBudget, 1);
        $frac  = ($siblings[$jurisdictionId] ?? 0) / max($parentLocalQuota, 1);
        $floor = ConstitutionalDefaults::floor($leg->jurisdiction_id);

        return $this->seatBudgetMemo[$key] = max($floor, (int) round($frac));
    }

    /**
     * THE ONE-FRAME LAW (2026-07-19 — the share-base unification one layer
     * up): gianthood at a scope is judged in the SCOPE'S OWN frame — the
     * same children-sum denominator and cascade budget computeSeatBudget()
     * locks giants with — never the root's flat share. Every surface that
     * enumerates scopes (the mass sweep's walk, the wizard stepper, the
     * autoscale completeness assessor, the F-ELB-008 leaf-giant test) reads
     * THIS helper, so a child that dominates its parent (Kozhikode/Kerala,
     * Saint-Pierre/Réunion) can never again be a giant to the composite yet
     * invisible to the scope list. This helper IS the giant decision: the
     * threshold fixpoint (Calc-A frac, ≥ ceiling+0.5, nearest, floor
     * clamp), the pool capacity promotion (operator ruling 2026-09-02: a
     * pool owing more than its atoms hold under the ceiling promotes its
     * highest round-down atom to ceiling + 1, a giant), and the all-giant
     * lock landing. Every reader of gianthood reads this one answer.
     *
     * @return array<string, int> geometry-bearing giant child id => cascade budget
     */
    public function giantChildrenForScope(string $scopeId, string $legislatureId): array
    {
        $memoKey = "{$legislatureId}:{$scopeId}";
        if (array_key_exists($memoKey, $this->giantScopeMemo)) {
            return $this->giantScopeMemo[$memoKey];
        }

        $budget = $this->computeSeatBudget($scopeId, $legislatureId);
        if ($budget === null || $budget <= 0) {
            return $this->giantScopeMemo[$memoKey] = [];
        }

        $leg = $this->getLegislature($legislatureId);
        if (! $leg) {
            return [];
        }
        $threshold = ConstitutionalDefaults::giantThreshold($leg->jurisdiction_id);
        $floor     = ConstitutionalDefaults::floor($leg->jurisdiction_id);
        $ceiling   = ConstitutionalDefaults::ceiling($leg->jurisdiction_id);

        // Denominator: ALL live children (matching the cascade's
        // parentChildrenPop); output: geometry-bearing giants only — a
        // geomless giant cannot be a scope (it stays the assessor's honest
        // review flag, never silently dropped from the math).
        $children = $this->cascadeChildRows($scopeId);

        // THE LEVEL LAW (2026-08-30): the rows above ARE the frame — each
        // child's own row is its numerator and their sum is the denominator.
        $childSum = (int) $children->sum('population');
        if ($childSum <= 0) {
            return [];
        }

        // ── THE GIANT SPLIT ITERATES (apportionment law, step 4) ─────────────
        // "Budget minus locked giants redistributes among the rest; repeat down
        // the layers. If redistribution pushes a share past the ceiling, the
        // giant split repeats until no layer has an unsplit giant."
        //
        // Classifying ONCE against the pre-redistribution quota misses exactly
        // the band that sentence exists to catch. Earth, live: Ukraine is
        // 9.4809 of the full quota — not a giant — but once the real giants
        // lock their 1,642 seats and the remainder redistributes, the quota
        // falls from 4,010,325 to 3,991,987 and Ukraine is 9.5244: past the
        // ceiling, owed a split it never got. It surfaced as a jurisdiction the
        // sidebar drew with 10 seats and a drill arrow the server refused to
        // open, because the two sides were reading different rounds of the same
        // law (operator, 2026-08-09: "Are you saying that Ukraine gets turned
        // into a Giant after the initial round of Giant Rounding?" — yes).
        //
        // Terminates: a pass only ever ADDS giants and the child set is finite.
        // It converges fast because a promoted giant usually rounds UP, which
        // RAISES the quota for the remaining pool and pulls the other
        // borderline children down rather than cascading.
        //
        // Geomless giants are locked for the MATH (they consume budget) but
        // stay out of the returned set, which is the existing contract: a
        // geomless giant cannot be a scope, it is the assessor's review flag.
        $locked = [];
        for ($outer = 0, $maxOuter = $children->count() + 1; $outer < $maxOuter; $outer++) {
        for ($pass = 0, $maxPasses = $children->count() + 1; $pass < $maxPasses; $pass++) {
            $lockedPop = 0;
            $lockedSeats = 0;
            foreach ($children as $c) {
                if (isset($locked[(string) $c->id])) {
                    $lockedPop   += (int) $c->population;
                    $lockedSeats += $locked[(string) $c->id];
                }
            }
            $poolPop    = $childSum - $lockedPop;
            $poolBudget = $budget - $lockedSeats;
            if ($poolPop <= 0 || $poolBudget <= 0) {
                break;
            }

            $poolQuota = $poolPop / $poolBudget;
            $promoted  = false;
            foreach ($children as $c) {
                $id = (string) $c->id;
                if (isset($locked[$id])) {
                    continue;
                }
                $frac = ((int) $c->population) / max($poolQuota, 1);
                if ($frac >= $threshold) {
                    $locked[$id] = max($floor, (int) round($frac));
                    $promoted = true;
                }
            }
            if (! $promoted) {
                break;
            }
        }

        // THE POOL CAPACITY PROMOTION (operator ruling 2026-09-02, the Vinh
        // Long / Le Raincy class). The pool can owe more seats than its
        // atoms can hold under the ceiling: Vinh Long's residue owes 28 over
        // three atoms of 9.40 / 9.35 / 9.27 (capacity 3 x 9 = 27), so every
        // drawing filed 27 and the chamber drifted -1. The ruling: each
        // spare seat goes to the pool atom with the highest round-down (the
        // largest fraction lost to nearest rounding; ties to the larger
        // population, then the lower id). That atom now holds ceiling + 1
        // seats, so it IS a giant: it locks here, the walk materializes it
        // as a scope with this budget, and it splits among its own children
        // by the level law, or line-splits as a leaf giant when it has none
        // (a 10 lands as 5 + 5). Capacity counts geometry-bearing pool atoms
        // whose nearest share is at least one seat (ceiling each) plus the
        // one bin the crumbs can form together (the Cordillera dust seats
        // its own 1, so a dominant atom beside dust is NOT this case). Only
        // an atom already seated at the ceiling is promoted; one promotion
        // per pass, and the threshold pass above re-runs over the remaining
        // pool before the next capacity test.
        $lockedPop   = 0;
        $lockedSeats = 0;
        foreach ($children as $c) {
            if (isset($locked[(string) $c->id])) {
                $lockedPop   += (int) $c->population;
                $lockedSeats += $locked[(string) $c->id];
            }
        }
        $poolPop    = $childSum - $lockedPop;
        $poolBudget = $budget - $lockedSeats;
        if ($poolPop <= 0 || $poolBudget <= 0) {
            break;
        }
        $poolQuota  = $poolPop / $poolBudget;
        $holders    = 0;
        $crumbFrac  = 0.0;
        $promote    = null;   // [roundDown, population, id]
        foreach ($children as $c) {
            $id = (string) $c->id;
            if (isset($locked[$id]) || ! $c->has_geom || (int) $c->population <= 0) {
                continue;
            }
            $frac    = ((int) $c->population) / max($poolQuota, 1);
            $nearest = (int) round($frac);
            if ($nearest >= 1) {
                $holders++;
            } else {
                $crumbFrac += $frac;
            }
            if ($nearest < $ceiling) {
                continue;   // only an atom seated at the ceiling can take a spare seat
            }
            $roundDown = $frac - $ceiling;
            $pop       = (int) $c->population;
            if ($promote === null
                || $roundDown > $promote[0] + 1e-12
                || (abs($roundDown - $promote[0]) <= 1e-12
                    && ($pop > $promote[1] || ($pop === $promote[1] && $id < $promote[2])))) {
                $promote = [$roundDown, $pop, $id];
            }
        }
        $capacity = $holders * $ceiling + min($ceiling, (int) round($crumbFrac));
        if ($promote === null || $poolBudget <= $capacity) {
            break;
        }
        $locked[$promote[2]] = $ceiling + 1;
        }

        // THE ALL-GIANT LOCK LANDING (operator, 2026-08-30 — the NRW 95-on-94).
        // When EVERY populated child is a locked giant, there is no pool to
        // absorb rounding: nearest locks can oversum the scope budget
        // (Düsseldorf 27 + Köln 24 + Arnsberg 19 + Münster 14 + Detmold 11
        // = 95 on NRW's 94) and the law's redistribution step has no "rest"
        // to run on. The lock vector lands by the same least-distortion
        // greedy as optimalIntegerTargets, in the scope's own frame
        // (quota = children-sum / budget): repeatedly demote (or promote)
        // the lock whose change costs the least |pop − seats×quota|, floor
        // low-bound, deterministic ties to the lowest child id. Exactness
        // outranks nearest (drift-is-always-wrong, 0e9eda0).
        $unlockedPop = 0;
        foreach ($children as $c) {
            if (! isset($locked[(string) $c->id])) {
                $unlockedPop += (int) $c->population;
            }
        }
        $lockedSum = array_sum($locked);
        // THE DUST-RESIDUE EXTENSION (operator gate catch 2026-08-31, the
        // Greece 219-on-218): a pool whose own nearest share is ZERO seats
        // (Agion Oros, 1,675 people beside seven giants) cannot absorb a
        // lock oversum any more than an empty pool can — the giants must
        // land budget − 0 themselves, and the residue rides the
        // giant-consumed-residue plane (ceiling exception step 8, the Kuala
        // Lumpur zero case: drawn 0, lifted to exactly 2 by bonus). The
        // landing therefore targets budget − nearest(pool share) whenever
        // the pool's nearest share is 0; a pool with real seats keeps
        // absorbing through the drawing landings as before.
        $frameQuotaPre = $childSum / max($budget, 1);
        $poolNearest = (int) round($unlockedPop / max($frameQuotaPre, 1));
        $landTarget = $budget - ($unlockedPop > 0 ? $poolNearest : 0);
        if ($locked !== [] && ($unlockedPop === 0 || $poolNearest === 0) && $lockedSum !== $landTarget) {
            $budget = $landTarget;
            $popById = [];
            foreach ($children as $c) {
                $popById[(string) $c->id] = (float) $c->population;
            }
            $frameQuota = $childSum / max($budget, 1);
            $cost = fn (float $p, int $s): float => abs($p - $s * $frameQuota);
            while ($lockedSum > $budget) {
                $bestId = null;
                $bestDelta = PHP_FLOAT_MAX;
                foreach ($locked as $id => $s) {
                    if ($s <= max($floor, 1)) {
                        continue;
                    }
                    $delta = $cost($popById[$id], $s - 1) - $cost($popById[$id], $s);
                    if ($delta < $bestDelta || ($delta === $bestDelta && ($bestId === null || $id < $bestId))) {
                        $bestDelta = $delta;
                        $bestId = $id;
                    }
                }
                if ($bestId === null) {
                    break;
                }
                $locked[$bestId]--;
                $lockedSum--;
            }
            while ($lockedSum < $budget) {
                $bestId = null;
                $bestDelta = PHP_FLOAT_MAX;
                foreach ($locked as $id => $s) {
                    $delta = $cost($popById[$id], $s + 1) - $cost($popById[$id], $s);
                    if ($delta < $bestDelta || ($delta === $bestDelta && ($bestId === null || $id < $bestId))) {
                        $bestDelta = $delta;
                        $bestId = $id;
                    }
                }
                if ($bestId === null) {
                    break;
                }
                $locked[$bestId]++;
                $lockedSum++;
            }
        }

        $out = [];
        foreach ($children as $c) {
            $id = (string) $c->id;
            if (isset($locked[$id]) && $c->has_geom) {
                $out[$id] = $locked[$id];
            }
        }

        return $this->giantScopeMemo[$memoKey] = $out;
    }

    /**
     * THE ONE HEAD (operator ruling 2026-08-30, the Guyana 91-on-84).
     * Resize a legislature's Type A chamber from the sizing law and return
     * the landed size. This is the ONLY writer of a root's size during
     * districting: the mint, the mass sweep's root block, and scope-tree
     * materialization all call HERE, so the head can never be sized from
     * two different bases inside one map.
     *
     * THE LEVEL LAW (step 1): the root sizes from its OWN population row.
     * Children-sum is the fallback for an empty own row only — never a
     * competing base. The disease this kills: the mint sized Guyana from
     * its children-sum (825,547 → 94), the child scopes drew their frames
     * against 94 (Essequibo 15, East Berbice 12, Demerara 40), then the
     * root scope — last under stepper order — re-sized from the own row
     * (596,856 → 84) and drew its pool at 24. Sum of children 91 on a head
     * of 84. The head is DISTRIBUTED to the children, so the sum of the
     * children must equal the head even when the population layers
     * disagree; two sizing moments with two bases is the only way that
     * identity can break, and this method removes both.
     */
    public function resizeRootSeats(string $legislatureId): int
    {
        $leg = $this->getLegislature($legislatureId);
        if (! $leg) {
            throw new \RuntimeException("resizeRootSeats: unknown legislature {$legislatureId}");
        }
        $rootId = (string) $leg->jurisdiction_id;
        $ownPop = (int) DB::table('jurisdictions')->where('id', $rootId)->value('population');
        $base = $ownPop > 0
            ? $ownPop
            : (int) DB::table('jurisdictions')
                ->where('parent_id', $rootId)
                ->whereNull('deleted_at')
                ->sum('population');
        $newSeats = \App\Services\ConstitutionalDefaults::sizeFromPopulation($base, $rootId);
        if ((int) $leg->type_a_seats !== $newSeats) {
            $newTotal = $newSeats + (int) $leg->type_b_seats;
            DB::table('legislatures')->where('id', $legislatureId)->update([
                'type_a_seats'    => $newSeats,
                'total_seats'     => $newTotal,
                'quorum_required' => \App\Services\ActivationService::quorumRequired($newTotal),
            ]);
            // The memoized budgets were computed against the old head.
            $this->seatBudgetMemo = [];
            $this->giantScopeMemo = [];
            unset($this->legislatureMemo[$legislatureId]);
        }

        return $newSeats;
    }

    /**
     * Core auto-composite algorithm for a single scope.
     *
     * THE TRANSACTION BOUNDARY IS THE WRITE PHASE (2026-09-02, the composite
     * transaction split). Steps 1-8 (reads, adjacency, the pure-PHP search)
     * run with no transaction open. This method opens ONE transaction where
     * the writes begin (Step 9 clears through Step 12 inserts and recompute;
     * the early residue plane is wrapped the same way) and commits or rolls
     * it back itself, so a crash mid-write cannot leave a half-drawn map and
     * an exception never leaves an open transaction on the lane. A caller
     * that holds its own transaction nests this one as a savepoint. Colors
     * are computed at read time by colorIndicesForDistricts() (scope-local
     * greedy adjacency 7-coloring), so no recompute step is needed here.
     * Returns ['districts_created' => int, 'error' => string|null].
     * 'error' is non-null for recoverable no-op cases (e.g. no compositable children).
     * Throws on genuine exceptions after rolling back its own write phase.
     *
     * @param int $seatBudget  Exact integer seat allocation for this scope
     *                         (leg->type_a_seats at root; type_a_apportioned at sub-scopes).
     */
    public function runAutoCompositeForScope(
        string  $legislature_id,
        object  $leg,
        string  $scopeId,
        bool    $clearExisting,
        int     $seatBudget,
        ?string $mapId = null
    ): array {
        // Constitutional thresholds — substituted throughout the algorithm
        // for the legacy 9.5 / 5.0 / 4.5 / 9 / 5 literals.
        ['giant' => $giantThreshold, 'floor' => $floorBoundary] = $this->thresholds($leg->jurisdiction_id);
        $floor   = ConstitutionalDefaults::floor($leg->jurisdiction_id);
        $ceiling = ConstitutionalDefaults::ceiling($leg->jurisdiction_id);

        // Fresh timing record per scope — the service is resolved once per
        // worker and drains many scopes, so a carried-over record would
        // attribute one scope's cost to the next.
        $this->stepMs = $this->stepN = $this->stepOpen = $this->stepMeta = [];

        // ── Step 1: Fetch ALL direct children with geometry ──────────────────
        $this->publishMassProgress($legislature_id, [
            'phase'       => 'loading',
            'phase_label' => 'Loading children + centroids',
        ]);
        // Pull-engine read path (2026-07-19, mechanics only): the run-level
        // precompute stores ST_Centroid(geom) per jurisdiction — the EXACT
        // expression below, so COALESCE preserves byte-identity. NEVER the
        // stored jurisdictions.centroid column (mixed provenance —
        // childrenGeoJson falls back to ST_PointOnSurface); a different
        // centroid would move BFS seeds and violate the Draft-4/5
        // byte-identity property.
        $this->stepBegin('step1.load');
        $allChildrenRows = DB::select("
            SELECT
                j.id, j.name, j.population,
                -- ANTIMERIDIAN-AWARE centroids (operator walk 2026-08-27):
                -- a geometry spanning the date line gets its centroid from the
                -- shifted-longitude frame, normalized back to (-180,180] —
                -- Kiribati's raw centroid landed in the mid-ATLANTIC (-51°),
                -- poisoning every distance it touched and building the
                -- ocean-spanning districts the operator vetoed.
                COALESCE(pc.x, CASE WHEN ST_XMax(j.geom) - ST_XMin(j.geom) > 180 THEN
                    CASE WHEN ST_X(ST_Centroid(ST_ShiftLongitude(j.geom))) > 180
                         THEN ST_X(ST_Centroid(ST_ShiftLongitude(j.geom))) - 360
                         ELSE ST_X(ST_Centroid(ST_ShiftLongitude(j.geom))) END
                    ELSE ST_X(ST_Centroid(j.geom)) END) AS centroid_x,
                COALESCE(pc.y, CASE WHEN ST_XMax(j.geom) - ST_XMin(j.geom) > 180
                    THEN ST_Y(ST_Centroid(ST_ShiftLongitude(j.geom)))
                    ELSE ST_Y(ST_Centroid(j.geom)) END) AS centroid_y
            FROM jurisdictions j
            LEFT JOIN jurisdiction_centroids pc ON pc.jurisdiction_id = j.id
            WHERE j.parent_id = :scope_id
              AND j.deleted_at IS NULL
              AND j.geom IS NOT NULL
            ORDER BY j.population DESC, j.id
        ", ['scope_id' => $scopeId]);
        $this->stepEnd('step1.load');

        if (empty($allChildrenRows)) {
            return ['districts_created' => 0, 'error' => 'No children with geometry found at this scope'];
        }

        // ── Step 1b: ZERO POPULATION (operator ruling 2026-09-02) ───────────
        // A composite whose head is 0 has no seats to fill: its own row holds
        // nobody and every child row holds nobody (Hatohobei, Sonsorol, the
        // Åland composites). The lawful inactive map is ZERO districts, done,
        // the same answer the singles path gives ('zero population: no seats
        // to fill'). Before this guard the k-loop ran on a zero quota and the
        // one-seat safety clamp minted a 1-seat district over no residents.
        // The giant-consumed POPULATED residue (Kuala Lumpur) never reaches
        // here: its head is positive and it keeps its sub-2 lift below.
        if ($seatBudget <= 0) {
            $ownPop = (int) DB::table('jurisdictions')->where('id', $scopeId)->value('population');
            $kidPop = array_sum(array_map(fn ($c) => (int) $c->population, $allChildrenRows));
            if ($ownPop <= 0 && $kidPop <= 0) {
                if ($clearExisting) {
                    DB::transaction(function () use ($legislature_id, $scopeId, $mapId) {
                        $clearQ = DB::table('legislature_districts')
                            ->where('legislature_id', $legislature_id)
                            ->where('jurisdiction_id', $scopeId)
                            ->whereNull('deleted_at');
                        if ($mapId !== null) {
                            $clearQ->where('map_id', $mapId);
                        }
                        foreach ($clearQ->pluck('id') as $eid) {
                            DB::table('legislature_district_jurisdictions')->where('district_id', $eid)->delete();
                            DB::table('legislature_districts')->where('id', $eid)->delete();
                        }
                    });
                }
                $this->publishMassProgress($legislature_id, [
                    'phase'       => 'inserted',
                    'phase_label' => self::ZERO_POPULATION_REASON,
                ]);

                return ['districts_created' => 0, 'error' => null, 'reason' => self::ZERO_POPULATION_REASON];
            }
        }

        // ── Step 2: Level-local quota + fractional seats ──────────────────────
        $totalChildPop = array_sum(array_map(fn($c) => (int) $c->population, $allChildrenRows));
        $localQuota    = $totalChildPop / max($seatBudget, 1);

        foreach ($allChildrenRows as $c) {
            $c->fractional_seats = (float) $c->population / max($localQuota, 1);
        }

        // ── Step 3: Classify giants vs non-giants ─────────────────────────────
        $giantRows    = [];
        $nonGiantRows = [];
        foreach ($allChildrenRows as $c) {
            if ($c->fractional_seats >= $giantThreshold) {
                $giantRows[] = $c;
            } else {
                $nonGiantRows[] = $c;
            }
        }
        $this->publishMassProgress($legislature_id, [
            'phase'         => 'classified',
            'phase_label'   => sprintf(
                'Classified %d children: %d giant + %d compositable, budget %d seats',
                count($allChildrenRows), count($giantRows), count($nonGiantRows), $seatBudget,
            ),
            'phase_current' => 0,
            'phase_total'   => count($nonGiantRows),
        ]);

        // ── Step 4: Lock giant seat allocations ───────────────────────────────
        // Each giant's locked seat count is the round-up of its fractional
        // seats. The value isn't persisted to a column — downstream readers
        // (computeSeatBudget Path 3) recompute it on demand by walking the
        // parent cascade. Step 12 below only inserts non-giant bin
        // districts; giants have no row at this scope and their budget is
        // derived through the cascade when sub-scopes need it.
        $giantSeats = [];
        foreach ($giantRows as $g) {
            $seats = max($floor, (int) round($g->fractional_seats));
            $giantSeats[$g->id] = $seats;
        }

        // ── ONE-FRAME GIANT LOCK (operator ruling 2026-07-26: drift is always
        // wrong). Two independent giant computations existed and could
        // DISAGREE: the local one above (fractional from this call's own
        // quota, no geometry test) and giantChildrenForScope() — which every
        // downstream reader uses, requires geometry, and derives its quota
        // from computeSeatBudget. When they differed, this scope reserved a
        // different number of seats than the cascade had allotted its giants,
        // so the composite pool was sized wrong and the scope seated a wrong
        // total. Rheinland-Pfalz was the specimen: the cascade allotted its
        // giants 11 of 22, this code locked 9, the pool seated 13, and
        // Germany's chamber came out 442 against a constitutional 439.
        // The cascade's answer is the authoritative one — everything
        // downstream reads it — so adopt it whenever it is available and
        // agrees about the budget being divided.
        $this->stepBegin('step4.cascade');
        $cascadeGiants = $this->giantChildrenForScope($scopeId, $legislature_id);
        // THE GATE THAT KNEW now SAYS SO (the Bayern 70/71 verdict, operator
        // order 2026-08-30): this compare detected the draw-time budget
        // disagreement and previously took a silent else-branch, drawing the
        // wrong number in the local frame — the conflict was computed,
        // compared, and discarded. A mismatch now fails the scope loudly
        // into review with both numbers logged; a silent wrong map becomes
        // a loud flagged one.
        $gateBudget = $this->computeSeatBudget($scopeId, $legislature_id);
        $this->stepEnd('step4.cascade');
        if ($cascadeGiants !== [] && $gateBudget !== $seatBudget) {
            throw new \RuntimeException(sprintf(
                'Budget-frame disagreement at scope %s: the cascade says %s, this draw was handed %d '
                .'— refusing to seat a disputed budget (operator ruling 2026-08-30).',
                $scopeId,
                $gateBudget === null ? 'null' : (string) $gateBudget,
                $seatBudget
            ));
        }
        if ($cascadeGiants !== []
            && $gateBudget === $seatBudget) {
            $giantSeats   = [];
            $regrouped    = [];
            $regroupedNon = [];
            foreach ($allChildrenRows as $c) {
                if (isset($cascadeGiants[$c->id])) {
                    $giantSeats[$c->id] = (int) $cascadeGiants[$c->id];
                    $regrouped[] = $c;
                } else {
                    $regroupedNon[] = $c;
                }
            }
            // A geometry-less child the local test called giant is NOT a
            // cascade giant (it cannot hold a district); it stays out of the
            // giant lock and the completeness assessor flags it honestly.
            $giantRows    = $regrouped;
            $nonGiantRows = $regroupedNon;
        }

        // ── Step 5: Non-giant seat budget ─────────────────────────────────────
        $nonGiantBudget = $seatBudget - array_sum($giantSeats);

        if (empty($nonGiantRows)) {
            return ['districts_created' => 0, 'error' => 'No compositable (non-giant) children found at this scope'];
        }

        // THE LEGISLATURE CEILING EXCEPTION — the zero case (operator ruling
        // 2026-08-28, the Kuala Lumpur residue): locked giants consumed the
        // ENTIRE scope budget while residue atoms remain on the drawn plane.
        // No lawful seat exists for them, and "everyone, everywhere, all the
        // time" is the law — the residue forms ONE district seated entirely
        // by bonus (lawful 0 + 2), honest fractional, marked floor_override.
        // The chamber grows by the bonus; every exactness identity nets
        // bonus_seats out. (Before this guard the engine minted an unlawful
        // +1 district with a fabricated 1.00 fractional — Malaysia, the
        // era-1 retest, chamber 328/327.)
        if ($nonGiantBudget <= 0 && $seatBudget > 0) {
            // A write plane (insert + memberships + recompute): one
            // transaction, the same rule as Steps 9-12 below.
            return DB::transaction(fn () => $this->insertZeroBudgetResidueDistrict(
                $legislature_id, $scopeId, $mapId, $clearExisting, $leg,
                $nonGiantRows, $giantRows, $seatBudget
            ));
        }

        // ── Step 6: Filter already-assigned non-giants (when not clearing) ────
        if (!$clearExisting) {
            $this->stepBegin('step6.assigned');
            $nonGiantIds  = array_column($nonGiantRows, 'id');
            $assignedQuery = DB::table('legislature_district_jurisdictions as ldj')
                ->join('legislature_districts as ld', 'ld.id', '=', 'ldj.district_id')
                ->where('ld.legislature_id', $legislature_id)
                ->whereNull('ld.deleted_at')
                ->whereIn('ldj.jurisdiction_id', $nonGiantIds);
            if ($mapId !== null) {
                $assignedQuery->where('ld.map_id', $mapId);
            }
            $assignedIds  = $assignedQuery->pluck('ldj.jurisdiction_id')->toArray();
            $nonGiantRows = array_values(array_filter($nonGiantRows, fn($c) => !in_array($c->id, $assignedIds)));
            $this->stepEnd('step6.assigned');
        }

        if (empty($nonGiantRows)) {
            return ['districts_created' => 0, 'error' => 'No unassigned compositable children found at this scope'];
        }

        // Build childById + centroids for BFS (non-giants only)
        $childById = [];
        $centroids  = [];
        foreach ($nonGiantRows as $c) {
            $childById[$c->id] = $c;
            $centroids[$c->id] = ['x' => (float) $c->centroid_x, 'y' => (float) $c->centroid_y];
        }
        $childIds = array_column($nonGiantRows, 'id');

        $this->stepBegin('step7.edges');
        // ── Step 7: Adjacency + BFS connected components ──────────────────────
        // Two-tier conditional simplify on huge geoms. ST_Intersection on raw
        // multipart polygons (Quebec, Russian oblasts, Nunavut) takes 30-180s
        // per pair and is uninterruptible; on simplified geoms it's seconds.
        //
        // Tier 1 (>1M vertices, e.g. Nunavut at 5.4M): 0.01° ≈ 1.1km. Even
        // with single-tier 0.001° simplification, Nunavut still emerges at
        // 434k vertices, and the simplify call alone takes ~55s. The 0.01°
        // tier brings Nunavut to ~40k, completing in <10s for all of Canada.
        // Tier 2 (>50k vertices): 0.001° ≈ 110m, finer than geoBoundaries'
        // real border precision.
        //
        // ST_MakeValid wraps each simplify because simplifying complex
        // coastlines can introduce self-intersections (e.g. James Bay coast)
        // that crash ST_Intersection with a GEOS topology exception.
        // Each edge also carries the LENGTH of the shared border (round 10): the
        // linework of the already-computed intersection, summed per pair. This is
        // the real-geometry compactness currency — a partition's total cut length
        // (borders between districts) is what the operator's eye reads as
        // stringiness, where centroid Rg² is blind to low-population tendrils
        // (the São Paulo snake carried 7× Manual's border length at equal Rg²).
        // The inner subquery computes ST_Intersection once per pair.
        $idsStr = '{' . implode(',', $childIds) . '}';
        // Pull-engine read path (2026-07-19, mechanics only): sibling
        // adjacency + border lengths are stable topology keyed on the parent.
        // When the run-level precompute has fully materialized this parent
        // (jurisdiction_adjacency_parents = done), read the table —
        // byte-identical by construction: same simplify tiers, same
        // a.id < b.id orientation, same ST_Dimension >= 1 filter, and the
        // same load-bearing ORDER BY. Otherwise the live query below runs
        // UNCHANGED and its edges are written back (marked complete only
        // when the pool covered ALL geometry-bearing children).
        $adjacencyPre = app(\App\Services\Autoscale\AdjacencyPrecompute::class);
        if ($adjacencyPre->isDone($scopeId)) {
            $edges = DB::select("
                SELECT j1, j2, border_len
                  FROM jurisdiction_adjacency
                 WHERE parent_id = :scope_id
                   AND dim >= 1
                   AND j1 = ANY(:ids::uuid[])
                   AND j2 = ANY(:ids2::uuid[])
                 ORDER BY j1, j2
            ", ['scope_id' => $scopeId, 'ids' => $idsStr, 'ids2' => $idsStr]);
        } else {
        $edges  = DB::select("
            WITH g AS (
                SELECT id,
                       CASE
                           WHEN ST_NPoints(geom) > 1000000
                                THEN ST_MakeValid(ST_Simplify(geom, 0.01))
                           WHEN ST_NPoints(geom) > 50000
                                THEN ST_MakeValid(ST_Simplify(geom, 0.001))
                           ELSE geom
                       END AS geom
                FROM jurisdictions
                WHERE id = ANY(:ids::uuid[])
                  AND deleted_at IS NULL
                  AND geom IS NOT NULL
            ),
            pair AS (
                SELECT a.id AS j1, b.id AS j2,
                       ST_Intersection(a.geom, b.geom) AS ix
                FROM g a
                JOIN g b ON a.id < b.id
                    AND a.geom && b.geom
                    AND ST_Intersects(a.geom, b.geom)
            )
            SELECT j1, j2,
                   ST_Length(ST_CollectionExtract(ix, 2)) AS border_len
            FROM pair
            WHERE ST_Dimension(ix) >= 1
            ORDER BY j1, j2
        ", ['ids' => $idsStr]);
            $adjacencyPre->writeBack($scopeId, $childIds, array_map(
                static fn ($e) => [
                    'j1'         => (string) $e->j1,
                    'j2'         => (string) $e->j2,
                    // Live rows passed the dim>=1 filter; the table's only
                    // consumer reads dim >= 1, so 1 is the faithful stamp.
                    'dim'        => 1,
                    'border_len' => $e->border_len !== null ? (float) $e->border_len : null,
                ],
                $edges,
            ));
        }
        // ORDER BY is LOAD-BEARING (the Draft-10 Ethiopia lottery): without it
        // Postgres returns join rows in plan/heap order, which shifts whenever a
        // jurisdictions tuple is rewritten — the adjacency lists inherit that
        // order, BFS growth inherits it from them, and the candidate pool tilts.
        // The scope-by-scope walk and the recursive sweep then disagree on the
        // SAME data (Draft 9 drew Ethiopia 8+6+5 exact; Draft 10 drew 8+7+5,
        // +1). Determinism of the drawing is a settled property (the Draft-4/5
        // byte-identity proof) — never remove this clause.

        $adj = [];
        $this->borderLen = [];
        foreach ($childIds as $id) $adj[$id] = [];
        foreach ($edges as $edge) {
            $adj[$edge->j1][] = $edge->j2;
            $adj[$edge->j2][] = $edge->j1;
            $this->borderLen[$edge->j1 . '|' . $edge->j2] = (float) $edge->border_len;
        }

        $visited    = [];
        $components = [];
        foreach ($childIds as $id) {
            if (isset($visited[$id])) continue;
            // HEAD CURSOR, NOT array_shift (2026-08-09, the São Paulo runtime).
            // array_shift reindexes the whole array on every pop, so a BFS over
            // n nodes costs O(n²) in zval moves alone — on a 638-municipality
            // component that is ~200k pointless memmoves per traversal, and the
            // refinement passes run thousands of traversals. A cursor yields the
            // same elements in the same order (the queues here are append-only
            // FIFOs, never spliced), so every drawn map is bit-identical; only
            // peak memory differs, bounded by total pushes. Do NOT "simplify"
            // any of these to array_pop: this one sets $component's order, which
            // is load-bearing — it seeds the Phase-A scan.
            $component = [];
            $queue     = [$id];
            $qh        = 0;
            $visited[$id] = true;
            while (isset($queue[$qh])) {
                $curr        = $queue[$qh++];
                $component[] = $curr;
                foreach ($adj[$curr] as $neighbor) {
                    if (!isset($visited[$neighbor])) {
                        $visited[$neighbor] = true;
                        $queue[] = $neighbor;
                    }
                }
            }
            $components[] = $component;
        }

        // ── Sub-floor component budget ACCOUNTING (round-9) ──────────────────────
        // Round 8 physically pre-merged tiny island components into their hosts;
        // that fixed France's wrong-budget k-choice but reshuffled every
        // multi-component scope and degraded Draft 7 (operator verdict: avoidable
        // breaks, worse spread, the 14.5% India-root district). Retraction keeps
        // ONLY the arithmetic: a component too small to ever round to a district
        // (< floorBoundary − 0.5 fracs) COUNTS toward its nearest host's budget,
        // quota, and split decision — France's mainland plans for 16 seats, not
        // 15 — but candidates are built on the real landmass, and islands attach
        // AFTER scoring by closest approach (the Draft-6 flow the operator
        // validated), with the post-attachment rebalance compensating.
        $ownFrac = [];
        $accountedPop = [];
        foreach ($components as $ci => $comp) {
            $ownFrac[$ci]      = array_sum(array_map(fn($j) => (float) $childById[$j]->fractional_seats, $comp));
            $accountedPop[$ci] = array_sum(array_map(fn($j) => (int) $childById[$j]->population, $comp));
        }
        $accountedFrac  = $ownFrac;
        $satelliteComps = [];   // hostIdx => [satellite member lists]
        if (count($components) > 1) {
            $satBoundary = $floorBoundary - 0.5;
            $hosts = array_keys(array_filter($ownFrac, fn($f) => $f >= $satBoundary));
            if (!empty($hosts)) {
                foreach ($components as $ci => $comp) {
                    if ($ownFrac[$ci] >= $satBoundary) continue;
                    $bestJ = -1; $bestD = PHP_FLOAT_MAX;
                    foreach ($hosts as $hj) {
                        $d = $this->closestApproachSq($comp, $components[$hj], $centroids);
                        if ($d < $bestD) { $bestD = $d; $bestJ = $hj; }
                    }
                    if ($bestJ >= 0) {
                        $accountedPop[$bestJ]    += $accountedPop[$ci];
                        $accountedFrac[$bestJ]   += $ownFrac[$ci];
                        $satelliteComps[$bestJ][] = $comp;
                    }
                }
            }
        }

        $this->stepEnd('step7.edges');

        // ── Step 8: Multi-attempt seed expansion — retain best by the operator's doctrine ────
        // For each component, tries every integer k in [kMin, min(kMax, kMin+7)]; for each k,
        // every component member seeds one attempt (far-point spread for the rest) plus one
        // population-anchor attempt (top-k most populous children as seeds, so lumpy
        // population — Canada-class — gets its own bins). A cheap BFS-only proxy scored
        // against INTEGER seat targets gates the top 20 into the full pipeline.
        //
        // Scoring priority (operator doctrine rulings 2026-07-08 + 2026-07-13, retuned to the
        // Good Maps standard 2026-08-23 — see scoreRank()):
        //   0. BUDGET EXACTNESS (seat_drift): drawings whose nearest-rounded seats miss the
        //      pool budget are EXCLUDED whenever any exact drawing exists
        //   1. Population balance as an ACCEPTABILITY THRESHOLD (≤4% avg / ≤10% max all tie —
        //      within it, deviation only returns as the LAST tiebreak)
        //   2. Contiguity — SPREAD first (fragment_gap bands: forced pieces sit
        //      near their hosts, the operator's 2026-08-23 spread law), then
        //      fewest breaks within a spread class
        //   3. Seat-mix equality as EXCESS over the candidate k's canonical partition —
        //      an uneven canonical mix (budget % k ≠ 0) is arithmetic, not a defect,
        //      so fat-district plans compete across k on their real qualities
        //   4. Compactness (cut_length: REAL border length between districts — stringy = bad;
        //      then neck_count pinch points, then avg Rg² as the centroid fallback)
        //   5. Seat-mix / UPD diversity (avg Droop threshold) — sacrificed first
        // The constitutional floor/ceiling stay hard throughout (frac guards + Step-11 clamps).
        //
        // After the contiguity-preserving pipeline, any per-k winner still >2.5% off its
        // worst integer target spawns a deliberate-break variant (breakRebalance — transfers
        // without adjacency, fragments kept close) that competes under the same comparator:
        // population balance may BUY a contiguity break, never the reverse.
        // Zero DB queries; uses the adjacency graph already in memory.
        $allBins     = [];
        $totalBinPop = array_sum(array_map(fn($jid) => (int) $childById[$jid]->population, $childIds));

        foreach ($components as $componentIdx => $component) {
            // Accounted frac: this component plus the sub-floor satellites that
            // will attach to it after scoring (round-9 budget accounting).
            $compFrac = $accountedFrac[$componentIdx];

            // Single-district components need no splitting — skip multi-attempt overhead.
            // THE POOL-RESIDUE LANDING (operator ruling 2026-09-02, the Cagayan
            // Valley / Erbil −1 class): the shortcut tests the component's
            // POPULATION share, but the seats it must carry are its share of
            // the REMAINDER (budget − locked giants). Giants lock at nearest,
            // so the remainder can exceed the ceiling while the population
            // share rounds under it (Erbil pool: 10 seats owed, 9.4 by
            // population) — one district then cannot hold the residue and
            // the chamber drifts −1. When the owed seats exceed the ceiling
            // the pool must split, so it enters the k-loop (k ≥ 2) and lands
            // its remainder exactly (the Cordillera [9,1]→[9,2] precedent).
            $compBudgetPre = $totalBinPop > 0
                ? (int) round($accountedPop[$componentIdx] * $nonGiantBudget / $totalBinPop)
                : $nonGiantBudget;
            if ($compFrac < $giantThreshold && $compBudgetPre <= $ceiling) {
                $allBins[] = $component;
                continue;
            }

            // k range: constitutional ceiling (max seats) → constitutional floor (min seats)
            $kMin = max(2, (int) ceil($compFrac / (float) $ceiling));
            $kMax = max($kMin, (int) floor($compFrac / (float) $floor));

            $this->publishMassProgress($legislature_id, [
                'phase'         => 'binning',
                'phase_label'   => sprintf(
                    'Component %d/%d — %d children, %d seats, k∈[%d..%d]',
                    $componentIdx + 1, count($components), count($component),
                    (int) round($compFrac), $kMin, min($kMax, $kMin + 7)
                ),
                'phase_current' => $componentIdx + 1,
                'phase_total'   => count($components),
            ]);

            // Exhaustive integer range [kMin, min(kMax, kMin+7)].
            // Cap at kMin+7 so runtime stays bounded for very large budgets.
            // Full range ensures UPD-optimal k values (e.g. k=10 for a 61-seat budget) are never skipped.
            $kCandidates = range($kMin, min($kMax, $kMin + 7));

            // Component-level proportional budget (fixed regardless of k) — the
            // ACCOUNTED population, so the plan anticipates its satellites.
            $compBinPop = $accountedPop[$componentIdx];
            $compBudget = $totalBinPop > 0
                ? (int) round($compBinPop * $nonGiantBudget / $totalBinPop)
                : $nonGiantBudget;
            $quotaPopC  = $compBudget > 0 ? (float) $compBinPop / $compBudget : 0.0;

            // THE K ORDER + EARLY EXIT (2026-09-02, the composite planner
            // cost). The range above is unchanged; only the ORDER the loop
            // visits it in changes: nearest-first to the middle of the
            // district band (budget / k closest to (floor + ceiling) / 2,
            // ties to the lower k), so the k most likely to land a clean
            // canonical mix is searched first. After each k the loop keeps an
            // incumbent (the best per-k winner so far). Once the incumbent is
            // EXACT (seat_drift 0, scoreRank's first key), a k whose winner
            // does not beat it counts a miss, and K_LOOP_MISS_LIMIT
            // consecutive misses end the loop. The loop never ends on misses
            // while no exact landing exists: exactness outranks the
            // comparator (drift is always wrong), so the search keeps looking
            // for one. Candidates reach the variants plane in ascending k
            // order whatever the visit order, so tie resolution there is
            // unchanged. The line-first path keeps the ascending range.
            // THE FAN-OUT SIZE GATE: see the constant. Small components keep
            // the ascending range, every generator and no early exit.
            $fanOutCut = count($component) >= self::FANOUT_CUT_MEMBERS;
            $kOrder = $fanOutCut
                ? $this->orderKCandidates($kCandidates, $compBudget, $floor, $ceiling)
                : array_values($kCandidates);

            // One edge cap for every generator on this component (2026-08-09).
            $compEdgeCapSq = $this->componentEdgeCapSq($component, $adj, $centroids);

            // Population-anchor seed ordering (deterministic: population desc, then id)
            $byPop = $component;
            usort($byPop, function ($a, $b) use ($childById) {
                return ((int) $childById[$b]->population <=> (int) $childById[$a]->population) ?: strcmp($a, $b);
            });

            // Virtual-attachment scoring (round-9): candidates are BUILT on the real
            // landmass but SCORED as they will exist after their satellites attach —
            // each satellite joins its closest-approach bin for scoring only. Without
            // this, pre-attachment bins run light by their islands' share against the
            // accounted quota and degenerate configs out-score honest ones.
            $mySats = $satelliteComps[$componentIdx] ?? [];
            $virtualize = function (array $bins) use ($mySats, $centroids): array {
                if (empty($mySats)) return $bins;
                $v = array_map(fn($b) => $b, $bins);
                foreach ($mySats as $sat) {
                    $bestJ = 0; $bestD = PHP_FLOAT_MAX;
                    foreach ($v as $j => $b) {
                        $d = $this->closestApproachSq($sat, $b, $centroids);
                        if ($d < $bestD) { $bestD = $d; $bestJ = $j; }
                    }
                    $v[$bestJ] = array_merge($v[$bestJ], $sat);
                }
                return $v;
            };

            $candidateConfigs = [];

            // ── Line-first fast path (round 13, the São Paulo runtime) ────────
            // The border-first generator already existed as candidate 25-of-36;
            // running it FIRST is what makes it useful, because its own cost is
            // twelve sorts of the member list while the growth search around it
            // scales with child count. When its polished winner is clean under
            // the UNTOUCHED ladder, the search has nothing left to win.
            // Default mode is 'shadow': compute, log against the winner the
            // search chose, adopt nothing — the flip to 'auto' is earned on the
            // real corpus, not argued. On any fall-through the original loop
            // runs with its original bindings; the fast path writes no instance
            // state, so 'off' and a refusal are byte-identical to before.
            $lfMode    = (string) config('cga.districting.line_first', 'shadow');
            $lineFirst = null;
            if ($lfMode !== 'off' && $this->lineFirstEngaged($component, $adj, $kCandidates, $lfMode)) {
                $this->beat($legislature_id, 'line-first: border sweep');
                $this->stepBegin('linefirst');
                $lineFirst = $this->lineFirstCandidate(
                    $component, $childById, $adj, $centroids, $kCandidates,
                    $compBudget, (float) $compBinPop, $quotaPopC,
                    $floor, $ceiling, $giantThreshold, $floorBoundary,
                    $virtualize, $compEdgeCapSq
                );
                $this->stepEnd('linefirst');
            }
            $adoptLineFirst = $lineFirst !== null
                && $lineFirst['clean']
                && ($lfMode === 'auto' || $lfMode === 'always');
            if ($adoptLineFirst) {
                $candidateConfigs[] = ['bins' => $lineFirst['bins'], 'score' => $lineFirst['score']];
            }

            $perKConfigs    = [];     // k => its winner(s); flattened in ascending k below
            $incumbentScore = null;   // best per-k winner across the k values visited so far
            $kMisses        = 0;
            $kVisited       = [];
            foreach (($adoptLineFirst ? [] : $kOrder) as $k) {
                $kVisited[]  = $k;
                $buildersRan = false;
                $targetPopK = $compBinPop > 0 ? (float) $compBinPop / $k : 0.0;

                // ── Phase A: BFS-only scan — every jid as first seed + a population-anchor set ─
                // geographicSeedExpansion($bfsOnly=true) returns after BFS before passes.
                // The proxy scores each raw partition against the OPTIMAL integer seat targets
                // for its realized bins (operator method: "look at the optimal breakdown of
                // reps per district first" — districts should land ON whole seat multiples,
                // because nearest-rounded seating rewards nothing else).
                $seedSets = [];
                foreach ($component as $firstSeed) {
                    $seedSets[] = $this->farPointSeeds($firstSeed, $k, $component, $centroids);
                }
                $seedSets[] = array_slice($byPop, 0, min($k, count($byPop)));

                $bfsCandidates = [];
                $this->stepBegin("phaseA.k{$k}");
                foreach ($seedSets as $seedIdx => $seeds) {
                    $this->beat($legislature_id, sprintf(
                        'k=%d: seed scan %d/%d', $k, $seedIdx + 1, count($seedSets)
                    ));
                    $bfsBins  = $this->geographicSeedExpansion($component, $childById, $adj, $centroids, $seeds, $giantThreshold, $floorBoundary, true, $compBudget, null, $compEdgeCapSq);
                    $binPopsA = array_map(
                        fn($bin) => array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $bin)),
                        $bfsBins
                    );
                    // Satellites count toward their nearest bin in the proxy too.
                    foreach ($mySats as $sat) {
                        $satPop = array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $sat));
                        $bestBi = 0; $bestD = PHP_FLOAT_MAX;
                        foreach ($bfsBins as $bi => $b) {
                            $d = $this->closestApproachSq($sat, $b, $centroids);
                            if ($d < $bestD) { $bestD = $d; $bestBi = $bi; }
                        }
                        $binPopsA[$bestBi] += $satPop;
                    }
                    $devProxy = 0.0;
                    if ($quotaPopC > 0) {
                        $targetsA = $this->optimalIntegerTargets($binPopsA, $quotaPopC, $compBudget, $floor, $ceiling);
                        foreach ($binPopsA as $bi => $bp) {
                            $devProxy += abs($bp - $targetsA[$bi] * $quotaPopC);
                        }
                    } else {
                        foreach ($binPopsA as $bp) {
                            $devProxy += abs($bp - $targetPopK);
                        }
                    }
                    $bfsCandidates[] = ['seeds' => $seeds, 'dev' => $devProxy];
                }
                usort($bfsCandidates, fn($a, $b) => $a['dev'] <=> $b['dev']);
                $this->stepEnd("phaseA.k{$k}");

                // ── Phase B: Full pipeline (balance + compact + balance) on top 20 ────
                // Running the full pipeline on every seed set is unnecessary; the integer-
                // target proxy reliably ranks which starting configurations converge well.
                $topN = min(count($bfsCandidates), 20);
                $bestBinsK = null; $bestScoreK = null;
                $bestPhaseB = null; $bestPhaseBScore = null;

                // ── Land-then-compete (2026-07-18, the Texas strips probe) ──
                // The canonical-mix landing used to run only on each k's
                // ALREADY-SELECTED winner (compete-then-land) — but the
                // landing's biggest wins come from candidates that LOSE their
                // own k before landing. Texas: the k=10 sequential build
                // settles into 7 bins and, landed onto the 7-way canonical
                // [8,7,7,7,7,7,7], scores avg 1.95% / cut 4.02M m — beating
                // the shipped coastal strips (cut 4.45M m) under the UNTOUCHED
                // comparator; pre-landing it lost k=10 and was never landed.
                // Every built candidate now offers its landed variant to the
                // per-k competition. This pass proposes; scoreBeats disposes.
                $landedVariant = function (array $bins, array $score) use ($virtualize, $childById, $centroids, $adj, $quotaPopC, $compBudget, $compBinPop, $floor, $ceiling, $giantThreshold, $floorBoundary): ?array {
                    if ($quotaPopC <= 0) return null;
                    $live = array_values(array_filter($bins, fn($b) => !empty($b)));
                    if (count($live) < 2) return null;
                    $parts = $this->canonicalPartition($compBudget, count($live), $floor, $ceiling);
                    if ($parts === null) return null;
                    if (($score['seat_spread'] ?? 0) <= (max($parts) - min($parts)) && (($score['seat_drift'] ?? 0) <= 0)) {
                        return null;
                    }
                    $landed = $this->landSeatVector($live, $parts, $childById, $centroids, $adj, $quotaPopC, $floor, $ceiling, $giantThreshold, $floorBoundary);
                    if ($landed === $live) return null;
                    $effBudget = max(count($landed), $compBudget);

                    return [$landed, $this->scoreConfiguration($virtualize($landed), $childById, $adj, (float) $compBinPop, $effBudget, $floor, $ceiling, $floorBoundary)];
                };

                $this->stepBegin("phaseB.k{$k}");
                foreach (array_slice($bfsCandidates, 0, $topN) as $candIdx => $candidate) {
                    $this->beat($legislature_id, sprintf(
                        'k=%d: refining candidate %d/%d', $k, $candIdx + 1, $topN
                    ));
                    $bins = $this->geographicSeedExpansion($component, $childById, $adj, $centroids, $candidate['seeds'], $giantThreshold, $floorBoundary, false, $compBudget, null, $compEdgeCapSq);

                    $effectiveBudget = max(count($bins), $compBudget);

                    $score = $this->scoreConfiguration($virtualize($bins), $childById, $adj, (float) $compBinPop, $effectiveBudget, $floor, $ceiling, $floorBoundary);

                    if ($bestScoreK === null || $this->scoreBeats($score, $bestScoreK)) {
                        $bestBinsK  = $bins;
                        $bestScoreK = $score;
                    }
                    if ($bestPhaseBScore === null || $this->scoreBeats($score, $bestPhaseBScore)) {
                        $bestPhaseB      = $bins;
                        $bestPhaseBScore = $score;
                    }
                    if (($lv = $landedVariant($bins, $score)) !== null) {
                        if ($bestScoreK === null || $this->scoreBeats($lv[1], $bestScoreK)) {
                            $bestBinsK  = $lv[0];
                            $bestScoreK = $lv[1];
                        }
                        if ($bestPhaseBScore === null || $this->scoreBeats($lv[1], $bestPhaseBScore)) {
                            $bestPhaseB      = $lv[0];
                            $bestPhaseBScore = $lv[1];
                        }
                    }
                }

                $this->stepEnd("phaseB.k{$k}");

                // ── Sequential constructive candidates (round-5): the operator's
                // manual method as a generator. Build toward the most-equal
                // partition of this budget at this k, in both build orders
                // (big districts first / small first), polish with a clean-only
                // rebalance toward the same partition, and let them compete.
                // These reach the canonical configurations the transfer-walking
                // passes stall on (Egypt 7+7+7+7, Russia 9+9+9+9, Bihar 9+8+8+8).
                // THE BUILDER GATE (2026-09-02, the composite planner cost):
                // the sequential builders and the bisection sweep run for
                // this k only when Phase B has NOT already produced an exact
                // landing that beats the incumbent across k. Phase B exact
                // and ahead: the rest of this k's generators are skipped.
                // Phase B drifted, or exact but behind the incumbent: they
                // run as before. The comparator is untouched; only the
                // number of candidates it sees changes.
                $phaseBLeads = $bestScoreK !== null
                    && $this->isExactScore($bestScoreK)
                    && ($incumbentScore === null || $this->scoreBeats($bestScoreK, $incumbentScore));
                if ($quotaPopC > 0 && ! ($fanOutCut && $phaseBLeads)) {
                    $parts = $this->canonicalPartition($compBudget, $k, $floor, $ceiling);
                    if ($parts !== null) {
                        $buildersRan = true;
                        // Both builder flavors per order (round-8.1, the Mexico
                        // probe): the adaptive flavor wins archipelagos and fat
                        // atoms, the fixed-target flavor won Mexico's 0.84% —
                        // generate both, let the comparator pick per scope.
                        // Metro-seeded pair (Good Maps 2026-08-23): city cores
                        // first, big targets first — reaches the standard's
                        // metro districts (Michigan's Wayne+Oakland+Macomb)
                        // that corner seeding structurally splits.
                        $this->stepBegin("builders.k{$k}");
                        foreach ([[true, true, false], [true, false, false], [false, true, false], [false, false, false], [true, true, true], [true, false, true]] as [$bigFirst, $adaptive, $metroSeed]) {
                            $this->beat($legislature_id, sprintf('k=%d: sequential builders', $k));
                            $sBins = $this->sequentialBuild($component, $childById, $adj, $centroids, $compBudget, $k, $quotaPopC, $giantThreshold, $floor, $ceiling, $bigFirst, $adaptive, $metroSeed);
                            if ($sBins === null) continue;
                            $sBins = $this->breakRebalance($sBins, $childById, $centroids, $adj, $quotaPopC, $compBudget, $floor, $ceiling, $giantThreshold, $floorBoundary, $parts, true);
                            // Round-7: the built candidate gets the same shape passes
                            // Phase-B candidates get (compact exchanges + border
                            // smoothing under integer-target caps) — the remainder
                            // crescent becomes blocks at bounded balance cost.
                            $sBins = $this->geographicSeedExpansion($component, $childById, $adj, $centroids, [], $giantThreshold, $floorBoundary, false, $compBudget, $sBins, $compEdgeCapSq);
                            $effectiveBudget = max(count($sBins), $compBudget);
                            $sScore = $this->scoreConfiguration($virtualize($sBins), $childById, $adj, (float) $compBinPop, $effectiveBudget, $floor, $ceiling, $floorBoundary);
                            if ($bestScoreK === null || $this->scoreBeats($sScore, $bestScoreK)) {
                                $bestBinsK  = $sBins;
                                $bestScoreK = $sScore;
                            }
                            if (($lv = $landedVariant($sBins, $sScore)) !== null
                                && ($bestScoreK === null || $this->scoreBeats($lv[1], $bestScoreK))) {
                                $bestBinsK  = $lv[0];
                                $bestScoreK = $lv[1];
                            }
                        }

                        // ── Bisection candidates (round 12, the São Paulo snake):
                        // the BFS growers and the sequential builder both grow
                        // regions member-by-member, so the border is an emergent
                        // scar — on population-lopsided scopes it snakes, and no
                        // local pass can unwind it (the round-10 probe: greedy
                        // repair plateaued at 7× the manual border). The operator
                        // draws the BORDER first: a short line through the
                        // population field with whole seat multiples on each
                        // side. This generator mechanizes exactly that — sweep a
                        // line across 12 directions, cut the member list at the
                        // canonical population boundary, repair stray fragments,
                        // recurse for k > 2 — then each candidate takes the same
                        // polish as the sequential ones and competes under the
                        // full comparator (cut_length recognizes blocky borders
                        // on sight since round 10).
                        $this->stepEnd("builders.k{$k}");

                        $this->stepBegin("bisection.k{$k}");
                        foreach ($this->bisectionCandidates($component, $childById, $adj, $centroids, $compBudget, $k, $quotaPopC, $floor, $ceiling) as $bBins) {
                            $this->beat($legislature_id, sprintf('k=%d: bisection sweep', $k));
                            $bBins = $this->breakRebalance($bBins, $childById, $centroids, $adj, $quotaPopC, $compBudget, $floor, $ceiling, $giantThreshold, $floorBoundary, $parts, true);
                            $bBins = $this->geographicSeedExpansion($component, $childById, $adj, $centroids, [], $giantThreshold, $floorBoundary, false, $compBudget, $bBins, $compEdgeCapSq);
                            if (!$bBins) continue;
                            $effectiveBudget = max(count($bBins), $compBudget);
                            $bScore = $this->scoreConfiguration($virtualize($bBins), $childById, $adj, (float) $compBinPop, $effectiveBudget, $floor, $ceiling, $floorBoundary);
                            if ($bestScoreK === null || $this->scoreBeats($bScore, $bestScoreK)) {
                                $bestBinsK  = $bBins;
                                $bestScoreK = $bScore;
                            }
                            if (($lv = $landedVariant($bBins, $bScore)) !== null
                                && ($bestScoreK === null || $this->scoreBeats($lv[1], $bestScoreK))) {
                                $bestBinsK  = $lv[0];
                                $bestScoreK = $lv[1];
                            }
                        }
                    }
                }

                if ($bestBinsK !== null) {
                    $perKConfigs[$k][] = ['bins' => $bestBinsK, 'score' => $bestScoreK];
                    // Good Maps pool telemetry (2026-08-23): one line per k so a
                    // wrong across-k choice (the California probe: k=10 keeps
                    // beating the standard's fat k=9 class) is diagnosable from
                    // the run itself — which keys each k's best lost on, without
                    // re-running the scope. Same channel as the line-first shadow.
                    \Illuminate\Support\Facades\Log::info('districting pool k-best', [
                        'legislature_id' => $legislature_id,
                        'scope_id'       => $scopeId,
                        'component'      => $componentIdx,
                        'k'              => $k,
                        'k_visit'        => count($kVisited),
                        'builders_ran'   => $buildersRan,
                        'bins'           => count($bestBinsK),
                        'rank'           => $this->scoreRank($bestScoreK),
                    ]);
                }
                // Round-8.1 (the Mexico probe): the per-k winner is often a built
                // candidate whose shape stalls the downstream walkers, while the
                // Phase-B best is a better BASE for the equalizer and break
                // variants (Draft 4's lost 0.84% Mexico was exactly a walked
                // Phase-B base). Keep the Phase-B best as its own candidate so
                // the variant machinery below walks BOTH.
                if ($bestPhaseB !== null && $bestPhaseB !== $bestBinsK) {
                    $perKConfigs[$k][] = ['bins' => $bestPhaseB, 'score' => $bestPhaseBScore];
                }

                // THE EARLY EXIT (2026-09-02): see the k-order note above. An
                // improvement resets the miss count; a miss counts only while
                // the incumbent is exact.
                $improved = $bestScoreK !== null
                    && ($incumbentScore === null || $this->scoreBeats($bestScoreK, $incumbentScore));
                if ($improved) {
                    $incumbentScore = $bestScoreK;
                }
                $kMisses = $this->kLoopMisses($kMisses, $incumbentScore, $improved);
                if ($fanOutCut && $kMisses >= self::K_LOOP_MISS_LIMIT) {
                    \Illuminate\Support\Facades\Log::info('districting pool k-loop early exit', [
                        'legislature_id' => $legislature_id,
                        'scope_id'       => $scopeId,
                        'component'      => $componentIdx,
                        'k_visited'      => $kVisited,
                        'k_skipped'      => array_values(array_diff($kOrder, $kVisited)),
                    ]);
                    break;
                }
            }
            // Ascending k into the variants plane, whatever the visit order.
            ksort($perKConfigs);
            foreach ($perKConfigs as $kCfgs) {
                foreach ($kCfgs as $kCfg) {
                    $candidateConfigs[] = $kCfg;
                }
            }

            // ── Deliberate-break variants: balance may buy a contiguity break ─────────
            // The operator's last resort, mechanized: "Sometimes … I have to break
            // contiguity in order to be above the floor and below the ceiling."
            // Only candidates still >2.5% off a whole seat target on their worst district
            // spawn a variant, and the variant must WIN under scoreRank() (a full equality
            // band or better) to displace the contiguous configuration.
            $bestBins = null; $bestScore = null;
            $this->stepBegin('variants');
            foreach ($candidateConfigs as $cfg) {
                $this->beat($legislature_id, 'weighing break / equalization variants');
                if ($bestScore === null || $this->scoreBeats($cfg['score'], $bestScore)) {
                    $bestBins  = $cfg['bins'];
                    $bestScore = $cfg['score'];
                }
                // Seat-mix equalization variant (round-3 tuning: "it is giving up
                // reps per district balance long before it has to"; round-11
                // rework, the Draft-11 spread flags). When the most-equal legal
                // partition of this budget (6/6/6 for 18) is more even than the
                // winner's mix (7/6/5), or the winner's nearest-rounds miss the
                // budget (exactness rule), land the canonical vector with the
                // FEASIBILITY-AWARE pass — the old breakRebalance equalizer
                // chased arithmetic targets without checking which moves exist
                // and stalled on fat atoms and scattered pools (Hubei shipped
                // 8+6 with 7+7 one clean move away; Oromia 8+5; Vietnam 9+9+7;
                // Russia's 9+9+9+9 never materialized). scoreRank's seat_spread
                // slot still decides whether the balance it costs was worth it.
                if ($quotaPopC > 0) {
                    // NON-EMPTY bin count (2026-07-18): a candidate carrying
                    // empty bins aimed this landing at the wrong canonical
                    // partition, and landSeatVector's own count guard then
                    // turned the whole pass into a silent no-op.
                    $parts = $this->canonicalPartition($compBudget, count(array_filter($cfg['bins'], fn($b) => !empty($b))), $floor, $ceiling);
                    if ($parts !== null && ($cfg['score']['seat_spread'] > (max($parts) - min($parts))
                        || ($cfg['score']['seat_drift'] ?? 0) > 0)) {
                        $cfgLive = array_values(array_filter($cfg['bins'], fn($b) => !empty($b)));
                        $equalized = $this->landSeatVector($cfgLive, $parts, $childById, $centroids, $adj, $quotaPopC, $floor, $ceiling, $giantThreshold, $floorBoundary);
                        if ($equalized !== $cfgLive) {
                            $effectiveBudget = max(count($equalized), $compBudget);
                            $eScore = $this->scoreConfiguration($virtualize($equalized), $childById, $adj, (float) $compBinPop, $effectiveBudget, $floor, $ceiling, $floorBoundary);
                            if ($this->scoreBeats($eScore, $bestScore)) {
                                $bestBins  = $equalized;
                                $bestScore = $eScore;
                            }
                        }
                    }
                }
                if ($quotaPopC > 0 && $cfg['score']['max_deviation_pct'] > 2.5) {
                    $broken = $this->breakRebalance($cfg['bins'], $childById, $centroids, $adj, $quotaPopC, $compBudget, $floor, $ceiling, $giantThreshold, $floorBoundary);
                    if ($broken !== $cfg['bins']) {
                        $effectiveBudget = max(count($broken), $compBudget);
                        $bScore = $this->scoreConfiguration($virtualize($broken), $childById, $adj, (float) $compBinPop, $effectiveBudget, $floor, $ceiling, $floorBoundary);
                        if ($this->scoreBeats($bScore, $bestScore)) {
                            $bestBins  = $broken;
                            $bestScore = $bScore;
                        }
                    }
                }
            }

            $this->stepEnd('variants');

            // Shadow comparison: the border-first candidate did not compete, so
            // record how it WOULD have scored against the map the search chose.
            // One line per component; this is the evidence the 'auto' flip is
            // supposed to rest on.
            if ($lineFirst !== null && ! $adoptLineFirst && $bestScore !== null) {
                \Illuminate\Support\Facades\Log::info('districting line-first shadow', [
                    'legislature_id'  => $legislature_id,
                    'scope_id'        => $scopeId,
                    'children'        => count($component),
                    'budget'          => $compBudget,
                    'line_first_k'    => $lineFirst['k'],
                    'line_first_clean'=> $lineFirst['clean'],
                    'line_first_rank' => $this->scoreRank($lineFirst['score']),
                    'search_rank'     => $this->scoreRank($bestScore),
                    'line_first_wins' => $this->scoreBeats($lineFirst['score'], $bestScore),
                    'line_first_ms'   => $this->stepMs['linefirst'] ?? null,
                ]);
            }

            $allBins = array_merge($allBins, $bestBins ?? [$component]);
        }

        $this->publishMassProgress($legislature_id, [
            'phase'         => 'binning_done',
            'phase_label'   => sprintf('Bin partitioning complete: %d bins formed', count($allBins)),
            'phase_current' => count($allBins),
            'phase_total'   => count($allBins),
        ]);

        // 'step8.final' (2026-09-02): attachment, the post-attachment
        // rebalance, the pool-budget and canonical landings — untimed before.
        $this->stepBegin('step8.final');

        // Cross-component post-repair (the ATTACHMENT plane — runs AFTER scoring, so
        // it must be conservative). Merges bins that cannot legally round to the
        // floor (fractional < floorBoundary − 0.5) into their nearest absorbable
        // bin. Two round-2 rematch fixes live here (the Zhoushan mis-attachment):
        //   • Trigger is the OVERRIDE boundary, not the floor: a 4.79-frac mainland
        //     bin rounds to 5 seats legally (floor_override flags it for audit) and
        //     must NOT grab a far-away island as population ballast to cross 5.0.
        //   • Proximity is CLOSEST APPROACH (nearest member pair), never unweighted
        //     bin centroids — an island belongs to the nearest SHORE, and adjacent
        //     orphan islands thereby ride together to the same coast.
        $globalBinFracs = array_map(fn($bin) =>
            array_sum(array_map(fn($jid) => (float) $childById[$jid]->fractional_seats, $bin)),
            $allBins
        );

        $mergeBoundary = $floorBoundary - 0.5;
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($globalBinFracs as $i => $t) {
                if ($t >= $mergeBoundary || empty($allBins[$i])) continue;
                $bestJ    = -1;
                $bestDist = PHP_FLOAT_MAX;
                foreach ($globalBinFracs as $j => $tj) {
                    if ($j === $i || empty($allBins[$j])) continue;
                    if ($tj + $t >= $giantThreshold) continue;
                    $d = $this->closestApproachSq($allBins[$i], $allBins[$j], $centroids);
                    if ($d < $bestDist) { $bestDist = $d; $bestJ = $j; }
                }
                if ($bestJ >= 0) {
                    $allBins[$bestJ]        = array_merge($allBins[$bestJ], $allBins[$i]);
                    $globalBinFracs[$bestJ] += $globalBinFracs[$i];
                    $allBins[$i]            = [];
                    $globalBinFracs[$i]     = 0.0;
                    $changed = true;
                    break;
                }
            }
        }

        // Floor feasibility backstop: Step 11 needs binCount × floor ≤ budget. If
        // legal-but-small bins (override..floor) left too many bins standing, merge
        // the smallest into its closest absorbable neighbor until feasible — never
        // hand Step 11 a bin count that forces sub-floor seat vectors.
        while (true) {
            $live = array_keys(array_filter($allBins, fn($b) => !empty($b)));
            if (count($live) * $floor <= max($nonGiantBudget, $floor)) break;
            $minI = -1; $minT = PHP_FLOAT_MAX;
            foreach ($live as $li) {
                if ($globalBinFracs[$li] < $minT) { $minT = $globalBinFracs[$li]; $minI = $li; }
            }
            $bestJ = -1; $bestDist = PHP_FLOAT_MAX;
            foreach ($live as $lj) {
                if ($lj === $minI) continue;
                if ($globalBinFracs[$lj] + $minT >= $giantThreshold) continue;
                $d = $this->closestApproachSq($allBins[$minI], $allBins[$lj], $centroids);
                if ($d < $bestDist) { $bestDist = $d; $bestJ = $lj; }
            }
            if ($minI < 0 || $bestJ < 0) break;   // nothing mergeable — Step 11's safety paths take over
            $allBins[$bestJ]        = array_merge($allBins[$bestJ], $allBins[$minI]);
            $globalBinFracs[$bestJ] += $globalBinFracs[$minI];
            $allBins[$minI]         = [];
            $globalBinFracs[$minI]  = 0.0;
        }
        $allBins = array_values(array_filter($allBins, fn($b) => !empty($b)));

        // ── Post-attachment rebalance (round-5, mechanism 1) ──────────────────
        // Island attachment above shifts population AFTER every candidate was
        // scored and refined — Tanzania's 8+8 skeleton matched the operator's
        // exactly yet sat at 4.2%/4.2% vs his 0.1%/0.1%, purely because Zanzibar
        // landed on one side post-hoc. One CLEAN-ONLY rebalance over the FINAL
        // bin set (contiguity-preserving transfers only; islands never move)
        // lets the mainland compensate before Step 11 seats the bins.
        if (count($allBins) >= 2 && $nonGiantBudget > 0) {
            $popAll = 0.0;
            foreach ($allBins as $b) {
                foreach ($b as $jid) {
                    $popAll += (float) $childById[$jid]->population;
                }
            }
            $quotaPopAll = $popAll / max($nonGiantBudget, 1);
            if ($quotaPopAll > 0) {
                $allBins = $this->breakRebalance($allBins, $childById, $centroids, $adj, $quotaPopAll, $nonGiantBudget, $floor, $ceiling, $giantThreshold, $floorBoundary, null, true);

                // ── Budget-exactness repair over the FINAL bin set (operator
                // ruling 2026-07-13, the Draft-9 India rematch). The seat_drift
                // comparator key only referees candidate COMPETITIONS — but a
                // component below the giant threshold becomes a bin without ever
                // entering the k-loop, so a scattered-smalls pool (India's 23
                // non-giant states between the locked giants: four SINGLE-state
                // districts + attachment clusters) can round down a hair per bin
                // and drift with no scoring plane ever seeing the sum. The clean
                // rebalance above cannot fix it: the bins are separate
                // components, and contiguity-preserving transfers cannot cross
                // the gaps.
                //
                // Draft-9 rematch #2 (China +1, Earth +2): a break-tolerant walk
                // toward optimalIntegerTargets stalls here, because the target
                // optimizer is indivisibility-blind — it keeps demanding the
                // arithmetically-cheapest correction from a SINGLE-member
                // district (China's 7.560 province, Earth's 6.574/6.589 country
                // districts) that has nothing to give, while feasible
                // corrections sit one rank down the cost list. The repair is
                // therefore a direct feasibility-aware BOUNDARY NUDGE
                // (landPoolBudget): enumerate real (donor member → receiver)
                // moves that change the nearest-rounded sum by exactly one unit
                // while both bins stay in the round-to-legal window, prefer the
                // closest-fragment move (doctrine: breaks purchasable, pieces
                // close, islands never ballast), repeat per unit of drift. When
                // no feasible nudge exists (indivisible atoms), the drifted map
                // ships under the undercount flag, per the pin-16 fallback.
                $allBins = $this->landPoolBudget($allBins, $childById, $centroids, $adj, $quotaPopAll, $nonGiantBudget, $floor, $ceiling, $giantThreshold, $floorBoundary);

                // ── Canonical-mix landing over the FINAL bin set (round 11).
                // Scattered-pool scopes finalize here without any candidate
                // competition (auto-binned components + attachments), so the
                // k-loop equalizer never sees them — the Japan / Ethiopia /
                // Philippines spread class. When the final mix is less even
                // than the canonical partition, attempt the feasibility-aware
                // landing — and because this plane has no competition, the
                // result is COMPARATOR-GATED: it replaces the map only when
                // it wins under the full doctrine ladder (a landing that buys
                // its spread with too many breaks or too much deviation is
                // discarded). Canonical targets sum to the budget, so budget
                // exactness survives the landing by construction.
                $allBins = array_values(array_filter($allBins, fn($b) => !empty($b)));
                $finalParts = $this->canonicalPartition($nonGiantBudget, count($allBins), $floor, $ceiling);
                if ($finalParts !== null && count($allBins) >= 2) {
                    $roundsNow = array_map(
                        fn($b) => min($ceiling, max(1, (int) round(
                            array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $b)) / $quotaPopAll
                        ))),
                        $allBins
                    );
                    $spreadNow   = max($roundsNow) - min($roundsNow);
                    $spreadCanon = max($finalParts) - min($finalParts);

                    // DRIFT IS ALWAYS WRONG (operator ruling 2026-07-26). The
                    // chamber size is FIXED by the cube-root law, so a total
                    // that misses the budget leaves seats unfillable or
                    // unallotted — never "close enough". Two gates here used to
                    // suppress the repair and were BOTH wrong:
                    //   (a) the landing only ran when SPREAD was worse than
                    //       canonical — a scope with a fine spread but a wrong
                    //       TOTAL never attempted it at all;
                    //   (b) even when it ran and landed exactly, the doctrine
                    //       comparator could discard it.
                    // Now: attempt whenever the total misses, and an EXACT
                    // landing is adopted unconditionally — exactness outranks
                    // spread, compactness and every other preference, because
                    // those are qualities and this is the law.
                    $sumNow     = array_sum($roundsNow);
                    $driftHere  = $sumNow !== $nonGiantBudget;
                    if ($spreadNow > $spreadCanon || $driftHere) {
                        $landed = $this->landSeatVector($allBins, $finalParts, $childById, $centroids, $adj, $quotaPopAll, $floor, $ceiling, $giantThreshold, $floorBoundary);
                        if ($landed !== $allBins) {
                            $landedSum = array_sum(array_map(
                                fn ($b) => min($ceiling, max(1, (int) round(
                                    array_sum(array_map(fn ($jid) => (float) $childById[$jid]->population, $b)) / $quotaPopAll
                                ))),
                                $landed
                            ));
                            if ($driftHere && $landedSum === $nonGiantBudget) {
                                $allBins = $landed;   // exact beats everything
                            } else {
                                $before = $this->scoreConfiguration($allBins, $childById, $adj, (float) $popAll, $nonGiantBudget, $floor, $ceiling, $floorBoundary);
                                $after  = $this->scoreConfiguration($landed, $childById, $adj, (float) $popAll, $nonGiantBudget, $floor, $ceiling, $floorBoundary);
                                if ($this->scoreBeats($after, $before)) {
                                    $allBins = $landed;
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->stepEnd('step8.final');

        // ── Step 8c: HULL REPAIR on the final drawing (Good Maps, 2026-08-23) ──
        // The in-loop shape currency is cut length; the standard is measured in
        // convex hull ratio, and on concave/coastal scopes the two anticorrelate
        // (iter-5: Ukraine's shorter-cut re-split dropped the REAL hull ratio
        // .738 → .662; West Java lost a tied .792 the same way). One bounded
        // round over the FINAL bins: per touching pair, hull-check the incumbent
        // split against the cut-best and Rg²-best of the pair's 12 bisection
        // candidates — the exact recomputeDistrict formula, so the pass
        // optimizes the reported number itself — and adopt a strictly better
        // mean under the standing guards. Final-config-only keeps the PostGIS
        // cost to 2-3 union calls per pair.
        // Contiguity outranks compactness (the operator's order), so the break
        // repair runs FIRST: consolidate avoidable fragments into the fewest
        // districts and re-split pairs whose mainland was broken by a balance
        // variant. Hull repair then polishes shape without re-introducing
        // breaks (its mainland-connectivity guard forbids them).
        // Override elimination runs FIRST: floor exceptions are a last
        // resort (operator walk 2, 2026-08-27) and their repair outranks
        // contiguity in the comparator, so the later passes polish around
        // the exception-free shape (break repair's lawOk cannot mint a
        // sub-floor bin back).
        // Each pass carries its own timer (2026-09-02) so the next audit
        // sees the four final-drawing passes apart from the search.
        $this->stepBegin('step8c.override');
        $allBins = $this->overrideRepairPass(
            $allBins, $childById, $adj, $centroids,
            $nonGiantBudget, $floor, $ceiling, $giantThreshold, $floorBoundary
        );
        $this->stepEnd('step8c.override');
        $this->stepBegin('step8c.breakrepair');
        $allBins = $this->breakRepairPass(
            $allBins, $childById, $adj, $centroids, $legislature_id,
            $nonGiantBudget, $floor, $ceiling, $giantThreshold, $floorBoundary
        );
        $this->stepEnd('step8c.breakrepair');
        $this->stepBegin('step8c.hullrepair');
        $allBins = $this->hullRepairPass(
            $allBins, $childById, $adj, $centroids, $legislature_id,
            $nonGiantBudget, $floor, $ceiling, $giantThreshold, $floorBoundary
        );
        $this->stepEnd('step8c.hullrepair');
        $this->stepBegin('step8c.polish');
        $allBins = $this->comparatorPolishPass(
            $allBins, $childById, $adj, $centroids,
            $nonGiantBudget, $floor, $ceiling, $floorBoundary
        );
        $this->stepEnd('step8c.polish');

        // ── THE WRITE PHASE IS THE TRANSACTION (2026-09-02, the composite
        // transaction split). Everything above is reads and pure PHP. A
        // transaction opened around it held the lane's connection idle in
        // transaction for the whole Step-8 search, kept the first heartbeat's
        // row locks until scope commit, and queued sibling lanes on the
        // scopes table. Only the writes below need atomicity: Step 9 clears
        // through Step 12 inserts and recompute commit as one unit, so a
        // crash mid-write still cannot leave a half-drawn map. An exception
        // rolls this phase back and rethrows, so the lane's connection is
        // never left inside an aborted transaction. The try body keeps its
        // existing indentation on purpose: the block is the whole write
        // phase, and a re-indent would bury the change in whitespace.
        DB::beginTransaction();
        try {
        // ── Step 9: Clear existing districts if requested ─────────────────────
        if ($clearExisting) {
            $this->stepBegin('step9.clear');
            $this->publishMassProgress($legislature_id, [
                'phase'       => 'clearing',
                'phase_label' => 'Clearing existing districts at this scope',
            ]);
            // Clear null-jurisdiction composites whose members are direct children of this scope
            $nullClearQuery = DB::table('legislature_districts AS ld')
                ->join('legislature_district_jurisdictions AS ldj', 'ldj.district_id', '=', 'ld.id')
                ->join('jurisdictions AS j', 'j.id', '=', 'ldj.jurisdiction_id')
                ->where('ld.legislature_id', $legislature_id)
                ->whereNull('ld.jurisdiction_id')
                ->where('j.parent_id', $scopeId)
                ->whereNull('j.deleted_at');
            if ($mapId !== null) {
                $nullClearQuery->where('ld.map_id', $mapId);
            }
            $nullIds = $nullClearQuery->distinct()->pluck('ld.id')->toArray();
            foreach ($nullIds as $eid) {
                DB::table('legislature_district_jurisdictions')->where('district_id', $eid)->delete();
                DB::table('legislature_districts')->where('id', $eid)->delete();
            }

            // Clear districts scoped directly to this jurisdiction
            $existClearQuery = DB::table('legislature_districts')
                ->where('legislature_id', $legislature_id)
                ->where('jurisdiction_id', $scopeId);
            if ($mapId !== null) {
                $existClearQuery->where('map_id', $mapId);
            }
            $existingIds = $existClearQuery->pluck('id');
            foreach ($existingIds as $eid) {
                DB::table('legislature_district_jurisdictions')->where('district_id', $eid)->delete();
                DB::table('legislature_districts')->where('id', $eid)->delete();
            }
            $this->stepEnd('step9.clear');
        }

        // 'step10.seat' (2026-09-02): Steps 10-11b — bin populations, zero-pop
        // absorption, nearest seating and the exactness repairs.
        $this->stepBegin('step10.seat');
        // ── Step 10: Collect bin populations ─────────────────────────────────
        $binData = [];
        foreach ($allBins as $binJids) {
            if (empty($binJids)) continue;
            $pop = array_sum(array_map(fn($jid) => (int) $childById[$jid]->population, $binJids));
            $binData[] = [
                'jids'          => $binJids,
                'pop'           => $pop,
                'floor_override'=> false,   // set in Step 11
                'seats'         => 0,       // set in Step 11
                'fractional'    => 0.0,     // set in Step 11
            ];
        }

        // ── Step 10b: ZERO-POP ABSORPTION (2026-07-23, rotten-borough fix) ───
        // A bin holding zero people must never seat: territory has to be
        // covered, but a district over no electors is a rotten borough —
        // Step 11's minimum-seat clamp was minting 1-seat (floor-infeasible)
        // and 5-seat (floor-feasible) districts over zero-pop scattered
        // remainders. Each zero-pop bin merges into a LIVE sibling bin —
        // adjacency first (longest shared border, the compactness currency),
        // nearest-centroid fallback — adding zero population and zero seats,
        // so every surviving bin's share, rounding, and the pool budget are
        // untouched. A scope with no live sibling keeps its zero-pop bin
        // (nothing to absorb into); the completeness gate reviews it honestly.
        // CRUMB EXTENSION (2026-07-25, the De'an class): a bin whose seat
        // ENTITLEMENT rounds to ZERO (frac < 0.5 — 445 people against a
        // 4,160 quota) is as unseatable as a zero-pop bin: Step 11's clamp
        // would mint it 1 (or floor) unearned seats, over-representing its
        // few residents ~9x and drifting the pool. Crumbs merge like
        // zero-pop bins — but their PEOPLE ride along into the target
        // (represented by the neighbor's seats, one-person-one-vote served).
        // Bins with frac in [0.5, floorBoundary) keep the sanctioned
        // floor_override posture — only round-to-zero entitlements merge.
        $crumbCutoff = $nonGiantBudget > 0
            ? (array_sum(array_column($binData, 'pop')) / $nonGiantBudget) * 0.5
            : 0;
        $zeroIdx = [];
        $liveIdx = [];
        foreach ($binData as $i => $b) {
            if ($b['pop'] === 0 || ($crumbCutoff > 0 && $b['pop'] < $crumbCutoff)) {
                $zeroIdx[] = $i;
            } else {
                $liveIdx[] = $i;
            }
        }
        if ($zeroIdx !== [] && $liveIdx !== []) {
            foreach ($zeroIdx as $zi) {
                $target = null;
                $bestBorder = 0.0;
                foreach ($liveIdx as $li) {
                    $shared = 0.0;
                    foreach ($binData[$zi]['jids'] as $zj) {
                        foreach ($adj[$zj] ?? [] as $nb) {
                            if (in_array($nb, $binData[$li]['jids'], true)) {
                                $shared += $this->borderLen[$zj.'|'.$nb]
                                    ?? $this->borderLen[$nb.'|'.$zj] ?? 0.0;
                                $shared = max($shared, 1e-9); // adjacency with unrecorded length still counts
                            }
                        }
                    }
                    if ($shared > $bestBorder) {
                        $bestBorder = $shared;
                        $target = $li;
                    }
                }
                if ($target === null) {
                    // No adjacent live bin (scattered confetti): nearest live
                    // bin by minimum centroid pair distance, ties to the
                    // lowest bin index (determinism is a settled property).
                    $bestD = INF;
                    foreach ($liveIdx as $li) {
                        foreach ($binData[$zi]['jids'] as $zj) {
                            foreach ($binData[$li]['jids'] as $lj) {
                                $zc = $centroids[$zj] ?? null;
                                $lc = $centroids[$lj] ?? null;
                                if ($zc === null || $lc === null) continue;
                                $d = ($zc['x'] - $lc['x']) ** 2 + ($zc['y'] - $lc['y']) ** 2;
                                if ($d < $bestD) {
                                    $bestD = $d;
                                    $target = $li;
                                }
                            }
                        }
                    }
                    $target ??= $liveIdx[0];
                }
                $binData[$target]['jids'] = array_merge($binData[$target]['jids'], $binData[$zi]['jids']);
                // The crumb's people ride into the target (zero-pop bins add
                // nothing; De'an-class crumbs add their few hundred).
                $binData[$target]['pop'] += $binData[$zi]['pop'];
                $binData[$zi]['jids'] = [];
                $binData[$zi]['pop'] = 0;
            }
            $binData = array_values(array_filter($binData, fn($b) => $b['jids'] !== []));
        }

        // ── Step 11: Seat each drawn district by NEAREST ROUNDING ───────────
        // Operator ruling 2026-07-13 (settled law): "It always rounds to
        // nearest. … The rounding takes place in the giant splitting phase and
        // the district drawing phase. The district when drawn should round to
        // the nearest integer. There is no rebudgeting a district after giants
        // are split."
        //
        // Apportionment rounding therefore lives in exactly two places: the
        // giant-splitting phase (fracs ≥ ceiling+0.5 round to nearest and
        // lock; the remainder redistributes among what's left — Steps 2-5 and
        // computeSeatBudget()), and here, where each drawn district rounds to
        // nearest INDEPENDENTLY. When the drawn shares miss whole multiples,
        // the seated total may drift from the pool budget (a 5.46-frac
        // district seats 5, leaving a 61-seat pool seating 60; a 7.53-frac
        // district seats 8, pushing its pool one over). That drift is the
        // DRAWING's defect — visible, honest, and fixable by redrawing — and
        // is deliberately NOT papered over by any total-forcing loop. No
        // Webster / Sainte-Laguë / largest-remainder methods: those exist to
        // force a total, and forcing the total is exactly what the ruling
        // forbids.
        //
        // The constitutional floor/ceiling stay hard clamps: fracs in
        // [floorBoundary−0.5, floorBoundary) round up to the floor with
        // floor_override recorded for audit; out-of-range bins (possible only
        // through the attachment/backstop planes or degenerate budgets) are
        // clamped the same way. When the budget cannot support the floor for
        // every bin (degenerate tiny scopes), rounding still applies with a
        // 1-seat minimum, mirroring the old distribute-what-is-available
        // behavior.
        $totalBinPop     = array_sum(array_column($binData, 'pop'));
        $effectiveBudget = $nonGiantBudget;
        $binCount        = count($binData);
        // THE DOMINANT-ATOM FIX (operator's six-map walk, 2026-08-26): the old
        // pool-global floor test (budget >= bins x floor -> clamp every bin UP
        // to the floor) flipped the law on bin COUNT — Coquimbo at three bins
        // rounded 8+3+1 exact, while Cordillera/Ottawa/Edmonton/Davao at two
        // bins clamped their dust remainders to 5 and drifted every scope
        // over budget (14 vs 10). Drift is always wrong; the UK Celtic
        // remainder (3 seats, floor_override) is the blessed posture. Seats
        // now round NEAREST everywhere, ceiling-clamped, minimum 1; sub-floor
        // stays lawful ONLY as the marked floor_override posture.
        $binQuota        = $totalBinPop / max($effectiveBudget, 1);

        // Seats come from the LANDED vector (the Mbwe pin, 2026-07-24 +
        // 2026-08-26): nearest is the start, then optimalIntegerTargets'
        // least-distortion ±1 repair lands the budget exactly — when every
        // rounding falls the same way (9.33+5.12+6.18+4.37: nearest sums 24
        // on a 25 pool) the cheapest bump (4.37 → 5) is the lawful landing.
        // Floor low-bound is 1: sub-floor stays lawful as the marked
        // floor_override posture, and the comparator's override-count key
        // keeps it a last resort during generation.
        $landedSeats = $this->nearestSeatsWithSubFloorLifts(
            array_map(fn ($bb) => (float) $bb['pop'], $binData),
            $binQuota, $effectiveBudget, $floor, $ceiling
        );
        // THE FIXED-COMPOSITION LANDING (operator, 2026-08-30 — "the correct
        // number is 439 and 70"). When the nearest vector misses the budget
        // and no recomposition is legal (the Bayern pool: 6.92+6.65+5.89+5.54
        // rounds 7+7+6+6=26 on 25, every merge overshoots the ceiling), the
        // seat VECTOR itself lands via optimalIntegerTargets — the operator's
        // own least-distortion method, already the generation-plane targeter.
        // Adopted only when it lands the budget exactly; exactness outranks
        // nearest (drift-is-always-wrong, 0e9eda0).
        if (array_sum($landedSeats) !== $effectiveBudget) {
            $opt = $this->optimalIntegerTargets(
                array_map(fn ($bb) => (float) $bb['pop'], $binData),
                $binQuota, $effectiveBudget, $floor, $ceiling
            );
            if ($opt !== [] && array_sum($opt) === $effectiveBudget) {
                $landedSeats = $opt;
            }
        }
        foreach ($binData as $bi => &$b) {
            $b['fractional']     = $b['pop'] / max($binQuota, 1);
            $b['seats']          = $landedSeats[$bi] ?? min($ceiling, max(1, (int) round($b['fractional'])));
            // TRUE exception only (operator walk 2026-08-27): the flag means
            // seats BELOW the floor — the last-resort posture. A 4.9-frac bin
            // seated at 5 holds the floor lawfully and wears no badge.
            $b['floor_override'] = $b['seats'] < $floor;
        }
        unset($b);

        // ── Step 11b: THE EXACTNESS RULE ON THE COMPOSITE PLANE ─────────────
        // (operator ruling 2026-07-24, "there is no such thing as a lawful
        // drift map" — seating law step 6 generalized from the drawn plane.)
        // When the chosen bins' nearest-rounded seats MISS the pool budget,
        // a drifting configuration is EXCLUDED if another configuration
        // lands exactly: for scopes with <= 10 live children, exhaustively
        // enumerate set partitions, LAND each one with Step 11's own
        // arithmetic (nearestSeatsWithSubFloorLifts: nearest, min 1,
        // ceiling clamp, sub-floor lifts), keep those whose landed seats sum
        // to the budget EXACTLY, and adopt the best by the standing doctrine
        // ladder (scoreConfiguration: banded balance > contiguity >
        // compactness). The Mbwe class proved the gap: 4 children with fracs
        // summing 25.00 filed 24 while the trivial one-per-child partition
        // lands 25. When NO exact partition exists the current bins ship
        // unchanged — a PROVEN indivisible atom (Pinland pin 4 stays +1 by
        // exhaustion).
        //
        // THE LANDING RUNS BEFORE THE LEGALITY TEST (operator ruling
        // 2026-09-02, the Cagayan Valley / Erbil / Ica -1 class). The
        // enumeration used to clamp every group UP to the floor whenever
        // budget >= floor x k, so the one exact partition of a two-atom
        // pool owing 10 (Koysinjaq 8.36 + Al-Zibar 1.64 -> 8 + 2) was
        // seated 8 + 5 = 13 and rejected, and the pool shipped one 9-seat
        // district. Now every partition lands first. Partitions whose
        // landed vector keeps every bin at or above the floor compete
        // first; a partition carrying a sub-floor bin competes ONLY when no
        // fully in-band exact partition exists, and its sub-floor bin files
        // as a floor exception (floor_override), the forced last resort
        // (a single indivisible atom, or the pool-level forced case where
        // no in-band exact drawing exists at all). Its landed 1 or 0 takes
        // the sub-2 lift at write time (Batanes 0.84 -> 1 -> 2, bonus 1).
        // Exactness outranks the comparator: an exact partition with a
        // floor exception beats an inexact in-band drawing.
        $seatSum = array_sum(array_column($binData, 'seats'));
        $allJids = array_merge(...array_map(fn ($b) => $b['jids'], $binData ?: [['jids' => []]]));
        // LARGE SCOPES GET A MOVE-BASED REPAIR (2026-07-26). The exhaustive
        // partition search below only runs at <= 10 children because set
        // partitions explode (Bell numbers) — and countries/states carry
        // 20-90 children, which is EXACTLY where drift concentrated (31% of
        // country population, 36% of state population). That limit was my
        // defect, not a property of the problem: closing a seat gap does not
        // need every partition, only a move that changes the rounded total by
        // one. Walk single-child moves between bins, take the one that
        // reduces |gap| while both bins stay inside the band, and repeat.
        if ($seatSum !== $effectiveBudget && count($allJids) > 10 && $totalBinPop > 0) {
            // ($minSeat was retired by the dominant-atom fix 2026-08-26; the
            // stranded argument crashed every large-scope repair — the
            // Seoul/Istanbul/Mexico review class, caught live 2026-08-29.)
            $binData = $this->repairSeatSumByMoves($binData, $childById, $adj, $binQuota, $effectiveBudget, $floor, $ceiling);
            $seatSum = array_sum(array_column($binData, 'seats'));
        }

        if ($seatSum !== $effectiveBudget && count($allJids) >= 2 && count($allJids) <= 10 && $totalBinPop > 0) {
            $exactInBand    = [];   // every landed bin at or above the floor
            $exactException = [];   // exact, with a sub-floor bin: the forced last resort
            $groups = [];
            $enumQuota = $totalBinPop / max($effectiveBudget, 1);
            $enumerate = function (int $i) use (&$enumerate, &$groups, &$exactInBand, &$exactException, $allJids, $childById, $enumQuota, $effectiveBudget, $floor, $ceiling): void {
                if (count($exactInBand) >= 2000) {
                    return; // plenty of exact candidates — scoring picks the best
                }
                if ($i === count($allJids)) {
                    $pops = [];
                    $sum  = 0;
                    foreach ($groups as $g) {
                        $gp = 0;
                        foreach ($g as $jid) {
                            $gp += (int) $childById[$jid]->population;
                        }
                        $pops[] = (float) $gp;
                        // Lifts only ever ADD seats: a nearest sum already
                        // over the budget can never land, so prune here.
                        $sum += min($ceiling, max(1, (int) round($gp / max($enumQuota, 1))));
                        if ($sum > $effectiveBudget) {
                            return;
                        }
                    }
                    $seats = $this->nearestSeatsWithSubFloorLifts($pops, $enumQuota, $effectiveBudget, $floor, $ceiling);
                    if (array_sum($seats) !== $effectiveBudget) {
                        return;
                    }
                    $partition = array_map(fn ($g) => array_values($g), $groups);
                    if (min($seats) >= $floor) {
                        $exactInBand[] = $partition;
                    } elseif (count($exactException) < 2000) {
                        $exactException[] = $partition;
                    }
                    return;
                }
                foreach ($groups as $gi => $_) {
                    $groups[$gi][] = $allJids[$i];
                    $enumerate($i + 1);
                    array_pop($groups[$gi]);
                }
                $groups[] = [$allJids[$i]];
                $enumerate($i + 1);
                array_pop($groups);
            };
            $enumerate(0);

            // In-band exact partitions outrank exception-bearing ones; the
            // exception class is admitted only when the in-band class is empty.
            $exact = $exactInBand !== [] ? $exactInBand : $exactException;

            if ($exact !== []) {
                $best = null;
                $bestScore = null;
                foreach ($exact as $candidate) {
                    $score = $this->scoreConfiguration($candidate, $childById, $adj, (float) max($totalBinPop, 1), $effectiveBudget, $floor, $ceiling, $floorBoundary);
                    if ($best === null || $this->scoreBeats($score, $bestScore)) {
                        $best = $candidate;
                        $bestScore = $score;
                    }
                }
                // Rebuild binData from the winning exact partition and re-seat
                // it under the same Step 11 arithmetic.
                $binData = [];
                foreach ($best as $g) {
                    $gp = 0;
                    foreach ($g as $jid) {
                        $gp += (int) $childById[$jid]->population;
                    }
                    $binData[] = ['jids' => $g, 'pop' => $gp, 'floor_override' => false, 'seats' => 0, 'fractional' => 0.0];
                }
                $binCount      = count($binData);
                // Dominant-atom fix: nearest everywhere (see Step 11).
                $landedSeats2 = $this->nearestSeatsWithSubFloorLifts(
                    array_map(fn ($bb) => (float) $bb['pop'], $binData),
                    $binQuota, $effectiveBudget, $floor, $ceiling
                );
                // Fixed-composition landing here too (2026-08-30): the exact
                // partition's own nearest vector can still miss the budget.
                if (array_sum($landedSeats2) !== $effectiveBudget) {
                    $opt2 = $this->optimalIntegerTargets(
                        array_map(fn ($bb) => (float) $bb['pop'], $binData),
                        $binQuota, $effectiveBudget, $floor, $ceiling
                    );
                    if ($opt2 !== [] && array_sum($opt2) === $effectiveBudget) {
                        $landedSeats2 = $opt2;
                    }
                }
                foreach ($binData as $bi2 => &$b) {
                    $b['fractional']     = $b['pop'] / max($binQuota, 1);
                    $b['seats']          = $landedSeats2[$bi2] ?? min($ceiling, max(1, (int) round($b['fractional'])));
                    $b['floor_override'] = $b['seats'] < $floor;
                }
                unset($b);
            }
        }

        // ── Step 11c: DRIFT-GATED POOL REPLAN (operator ruling 2026-09-03) ──
        // Every repair above MOVES members between the finalized bins or
        // re-partitions a small (<= 10-child) pool; none can RAISE the bin
        // count. When the low-frac merge left too few bins to seat the pool
        // budget (count x ceiling < budget), the pool drifts no matter how
        // members move (Manjung's 20-seat pool shipped two [9,9] = 18 bins).
        // If drift remains here, re-partition the SAME members into a feasible
        // bin count with the file's own generators and adopt the result ONLY
        // when it lands the budget exactly. Gated on drift, so clean scopes
        // never enter this block and stay byte-identical.
        $seatSum = array_sum(array_column($binData, 'seats'));
        if ($seatSum !== $effectiveBudget && $totalBinPop > 0) {
            $replan = $this->replanDriftedPool(
                $binData, $childById, $adj, $centroids,
                $effectiveBudget, $floor, $ceiling, $giantThreshold, $floorBoundary
            );
            if ($replan !== null) {
                $rebuilt = [];
                foreach ($replan as $g) {
                    if (empty($g)) continue;
                    $gp = 0;
                    foreach ($g as $jid) {
                        $gp += (int) $childById[$jid]->population;
                    }
                    $rebuilt[] = ['jids' => array_values($g), 'pop' => $gp, 'floor_override' => false, 'seats' => 0, 'fractional' => 0.0];
                }
                // Re-seat under the identical Step-11 arithmetic (nearest, then
                // the fixed-composition landing). $binQuota is unchanged: the
                // replan re-partitions the same members, so the pool pop and
                // quota are identical.
                $rSeats = $this->nearestSeatsWithSubFloorLifts(
                    array_map(fn ($bb) => (float) $bb['pop'], $rebuilt),
                    $binQuota, $effectiveBudget, $floor, $ceiling
                );
                if (array_sum($rSeats) !== $effectiveBudget) {
                    $rOpt = $this->optimalIntegerTargets(
                        array_map(fn ($bb) => (float) $bb['pop'], $rebuilt),
                        $binQuota, $effectiveBudget, $floor, $ceiling
                    );
                    if ($rOpt !== [] && array_sum($rOpt) === $effectiveBudget) $rSeats = $rOpt;
                }
                // Adopt ONLY when the rebuilt pool lands the budget exactly.
                // A miss leaves the current (drifted) bins untouched.
                if (array_sum($rSeats) === $effectiveBudget) {
                    foreach ($rebuilt as $bi3 => &$b) {
                        $b['fractional']     = $b['pop'] / max($binQuota, 1);
                        $b['seats']          = $rSeats[$bi3] ?? min($ceiling, max(1, (int) round($b['fractional'])));
                        $b['floor_override'] = $b['seats'] < $floor;
                    }
                    unset($b);
                    $binData  = $rebuilt;
                    $binCount = count($binData);
                }
            }
        }

        $this->stepEnd('step10.seat');

        // ── Step 12: Insert districts ──────────────────────────────────────────
        // The district's `seats` value is the canonical seat budget for any
        // composite member at this scope. When a downstream caller needs a
        // member's locked seat budget, computeSeatBudget()'s Path 2 lookup
        // returns this district's `seats`. Giants (skipped here — Step 12
        // only inserts non-giant bins) take Path 3 and recompute their
        // budget via the parent cascade.
        $districtsCreated = 0;
        $totalDistricts   = count($binData);
        $this->publishMassProgress($legislature_id, [
            'phase'         => 'inserting',
            'phase_label'   => "Inserting {$totalDistricts} districts (computing geometry per district)",
            'phase_current' => 0,
            'phase_total'   => $totalDistricts,
        ]);
        // Timers (2026-09-02, the composite planner cost): 'step12' is the
        // whole insert loop; 'step12.writes' the district + membership
        // inserts; 'step12.recompute' the per-district recompute as a whole,
        // with 'step12.geometry' inside it for the PostGIS union + hull that
        // runs only on a shape-store miss.
        $this->stepBegin('step12');
        // The next district number is read ONCE (2026-09-02): this lane holds
        // the scope claim and every row below takes the number it is handed,
        // so the per-district MAX() re-read returned exactly this counter.
        $distNumQ = DB::table('legislature_districts')
            ->where('legislature_id', $legislature_id)
            ->where('jurisdiction_id', $scopeId)
            ->whereNull('deleted_at');
        if ($mapId !== null) {
            $distNumQ->where('map_id', $mapId);
        }
        $nextDistrictNumber = 1 + (int) $distNumQ->max('district_number');

        // THE ZERO BIN (operator ruling 2026-09-05, zero-seat-chambers A): a
        // bin whose lawful seats and reality-capped bonus are both 0 holds no
        // residents and never becomes a district — a district with seats = 0
        // blocks the chamber's whole Type A race plan. Its members fold into
        // the neighbouring bin (a population of 0 changes no seat identity);
        // when every bin is zero the scope writes no district at all (zero is
        // zero, Class D).
        $zeroBins = [];
        foreach ($binData as $zi => $zb) {
            if ((int) $zb['seats'] + $this->ceilingExceptionBonus((int) $zb['seats'], (int) round((float) $zb['pop'])) === 0) {
                $zeroBins[] = $zi;
            }
        }
        if ($zeroBins !== [] && count($zeroBins) === count($binData)) {
            $this->stepEnd('step12');
            // This return sits inside the write-phase transaction opened at
            // Step 9. The Step 9 clear stands (a scope over nobody keeps no
            // stale districts), so COMMIT here: the lane must never leave with
            // an open transaction (2026-09-13, CompositeTransactionSplitPinTest
            // caught the missing commit; every later scope on the connection
            // was nesting a savepoint under it).
            DB::commit();
            \App\Services\GeojsonDurableCache::flushLegislature((string) $legislature_id);
            $this->publishMassProgress($legislature_id, [
                'phase' => 'inserted', 'phase_label' => 'Zero is zero: uninhabited scope, no district written',
            ]);
            return ['districts_created' => 0, 'error' => null];
        }
        if ($zeroBins !== []) {
            $keep = null;
            foreach ($binData as $ki => $kb) {
                if (! in_array($ki, $zeroBins, true) && ($keep === null || $kb['seats'] < $binData[$keep]['seats'])) {
                    $keep = $ki;
                }
            }
            foreach ($zeroBins as $zi) {
                $binData[$keep]['jids'] = array_values(array_merge($binData[$keep]['jids'], $binData[$zi]['jids']));
                $binData[$keep]['pop'] += $binData[$zi]['pop'];
                unset($binData[$zi]);
            }
            $binData        = array_values($binData);
            $totalDistricts = count($binData);
        }

        foreach ($binData as $binIdx => $bin) {
            // Per-district progress so the operator can tell whether a slow
            // scope is stuck on geometry computation (Step 12, dominant cost)
            // versus stuck in the bin-balancing inner loops (earlier steps).
            $this->publishMassProgress($legislature_id, [
                'phase'         => 'geometry',
                'phase_label'   => sprintf(
                    'District %d of %d — %d members, %d seats — running ST_Union…',
                    $binIdx + 1, $totalDistricts, count($bin['jids']), $bin['seats'],
                ),
                'phase_current' => $binIdx + 1,
                'phase_total'   => $totalDistricts,
            ]);

            $districtNumber = $nextDistrictNumber++;

            $districtId = (string) \Illuminate\Support\Str::uuid();

            // THE LEGISLATURE CEILING EXCEPTION (operator ruling 2026-08-28):
            // applied at write time only, AFTER every landing/repair pass —
            // those all reason pre-bonus, so drift stays measured against the
            // lawful landing. A forced sub-2 bin lifts to exactly 2.
            $bonusSeats = $this->ceilingExceptionBonus((int) $bin['seats'], (int) round((float) $bin['pop']));

            $this->stepBegin('step12.writes');
            DB::table('legislature_districts')->insert([
                'id'               => $districtId,
                'legislature_id'   => $legislature_id,
                'map_id'           => $mapId,
                'jurisdiction_id'  => $scopeId,
                'district_number'  => $districtNumber,
                'seats'            => $bin['seats'] + $bonusSeats,
                'bonus_seats'      => $bonusSeats,
                'fractional_seats' => $binQuota > 0 ? round($bin['pop'] / $binQuota, 6) : 0.0,
                'floor_override'   => $bin['floor_override'] || $bonusSeats > 0,
                'target_population'=> $bin['pop'],
                'actual_population'=> $bin['pop'],
                'status'           => 'active',
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);

            $memberships = array_map(fn($jid) => [
                'id'              => (string) \Illuminate\Support\Str::uuid(),
                'district_id'     => $districtId,
                'jurisdiction_id' => $jid,
            ], $bin['jids']);
            DB::table('legislature_district_jurisdictions')->insert($memberships);
            $this->stepEnd('step12.writes');

            // Compute and cache spatial stats (convex_hull_ratio, num_geom_parts, is_contiguous)
            // so reseeded districts have stats immediately — same as manual create/update.
            // Pass $skipSeatsUpdate=true: Step 11 already seated the district against the
            // scope's pool quota; recomputeDistrict must not re-derive seats from a
            // different quota context. Step 7's adjacency rides along
            // (2026-09-02): the contiguity walk reads it instead of running a
            // pairwise ST_Intersects query per district, and the seat frame
            // (scope budget, sibling quotas) is not loaded — nothing in it is
            // written on this path.
            $this->stepBegin('step12.recompute');
            $this->recomputeDistrict($districtId, $legislature_id, $leg, true, $adj);
            $this->stepEnd('step12.recompute');

            $districtsCreated++;
        }
        $this->stepEnd('step12');
        DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // The one flush recomputeDistrict skipped per district above.
        \App\Services\GeojsonDurableCache::flushLegislature((string) $legislature_id);

        // Final unthrottled beat so the scope's completed timing record lands
        // before the worker releases the claim — a throttled beat here could
        // be swallowed and the whole measurement lost.
        $this->publishMassProgress($legislature_id, [
            'phase'       => 'inserted',
            'phase_label' => sprintf('Inserted %d districts', $districtsCreated),
        ]);

        return ['districts_created' => $districtsCreated, 'error' => null];
    }

    /**
     * Compute the non-giant quota for a scope.
     *
     * When giants lock in integer seats (via computeSeatBudget() or round(frac)), the
     * remaining non-giant pool is apportioned over exactly (seatBudget − giantSeats) seats.
     * ngQuota = nonGiantPop / (seatBudget − giantSeats) guarantees SUM(non-giant fracs) is
     * exactly (seatBudget − giantSeats).  This mirrors what runAutoCompositeForScope() does
     * via $binQuota.  Returns $fullQuota unchanged when no giants are present.
     *
     * @param array  $allChildren     stdClass rows with ->population, ->fractional_seats
     *                                (full-quota), and optionally ->type_a_apportioned.
     * @param float  $fullQuota       effectivePop / seatBudget
     * @param int    $seatBudget      Total seat budget at this scope
     * @param int    $effectivePop    SUM(all direct children pops)
     * @param float  $giantThreshold  fractional ≥ this is a giant (ceiling + 0.5)
     * @param int    $floor           seat floor (composite minimum, e.g. 5)
     */
    public function computeNonGiantQuota(
        array $allChildren,
        float $fullQuota,
        int   $seatBudget,
        int   $effectivePop,
        float $giantThreshold,
        int   $floor
    ): float {
        $giantSeatsTotal = 0;
        $giantPopTotal   = 0;
        foreach ($allChildren as $c) {
            $frac = (float) ($c->fractional_seats ?? ((float) $c->population / max($fullQuota, 1)));
            if ($frac >= $giantThreshold) {
                $lockedSeats = isset($c->type_a_apportioned) && $c->type_a_apportioned !== null
                    ? (int) $c->type_a_apportioned
                    : max($floor, (int) round($frac));
                $giantSeatsTotal += $lockedSeats;
                $giantPopTotal   += (int) $c->population;
            }
        }
        if ($giantSeatsTotal === 0) return $fullQuota;
        $ngBudget = $seatBudget - $giantSeatsTotal;
        $ngPop    = $effectivePop - $giantPopTotal;
        if ($ngBudget <= 0 || $ngPop <= 0) {
            // ALL-GIANT SCOPE (2026-07-24): no non-giant pool exists, so there
            // is nothing to normalize — the old max(0,1)/max(0,1) degenerated
            // to quota 1, rendering 'Quota: 1 pop/seat' and garbage Rep/Dev%
            // on every single-child-chain and all-giant root (Nunavut,
            // Perpignan-3 class). The full quota is the honest basis.
            return $fullQuota;
        }
        return $ngPop / $ngBudget;
    }

    /**
     * SEAT-SUM REPAIR BY MOVES (operator ruling 2026-07-26: drift is always
     * wrong). Closes the gap between the bins' nearest-rounded seat total and
     * the pool budget WITHOUT enumerating partitions, so it scales to the
     * 20-90-child scopes where drift actually lives.
     *
     * Each step considers moving ONE child from a donor bin to a receiver bin
     * that touches it (adjacency preferred — a move across the map would buy
     * exactness with a scattered district), recomputes both bins' rounded
     * seats, and keeps the move that reduces |total - budget| the most while
     * leaving every bin non-empty and inside the band (1-seat safety floor,
     * ceiling clamp — the dominant-atom arithmetic). Deterministic
     * throughout: ties break on the lowest bin index, then the lowest child id.
     *
     * @param  array  $binData  [['jids'=>[], 'pop'=>int, 'seats'=>int, ...], ...]
     * @return array  the repaired bins (unchanged when no move helps)
     */
    private function repairSeatSumByMoves(
        array $binData,
        array $childById,
        array $adj,
        float $binQuota,
        int $effectiveBudget,
        int $floor,
        int $ceiling
    ): array {
        // $minSeat retired by the dominant-atom fix (2026-08-26): nearest
        // rounding with a 1-seat safety floor, ceiling-clamped — mirrors Step 11.
        // (The parameter itself removed 2026-08-29 — the retirement left it in
        // the signature while the caller's definition was deleted, so PHP's
        // undefined-variable error killed every >10-child drift repair.)
        $seatsOf = function (int $pop) use ($binQuota, $ceiling): int {
            return min($ceiling, max(1, (int) round($pop / max($binQuota, 1))));
        };
        // Hashed membership, not a linear scan: this fires in the innermost
        // loop (donor bin × every member × receiver bin), so an in_array over a
        // 300-member bin was most of the repair's cost. array_flip on UUIDs
        // gives string keys — never numeric, so no key coercion — which makes
        // isset() exactly in_array(..., true).
        $touches = function (array $binSet, string $jid) use ($adj): bool {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (isset($binSet[$nb])) {
                    return true;
                }
            }
            return false;
        };

        $n = count($binData);
        for ($pass = 0; $pass < 200; $pass++) {
            $sum = 0;
            foreach ($binData as $b) {
                $sum += $seatsOf((int) $b['pop']);
            }
            $gap = $sum - $effectiveBudget;
            if ($gap === 0) {
                break;
            }

            // One flip per pass serves every adjacency test in it — $binData is
            // only mutated at the END of a pass, below.
            $binSets = [];
            foreach ($binData as $bi => $b) {
                $binSets[$bi] = array_flip($b['jids']);
            }

            $best = null;   // ['from'=>i,'to'=>j,'jid'=>x,'gain'=>int,'adjacent'=>bool]
            for ($i = 0; $i < $n; $i++) {
                if (count($binData[$i]['jids']) < 2) {
                    continue;   // never empty a bin — the district must survive
                }
                foreach ($binData[$i]['jids'] as $jid) {
                    $cp = (int) $childById[$jid]->population;
                    for ($j = 0; $j < $n; $j++) {
                        if ($i === $j) {
                            continue;
                        }
                        $newI = $seatsOf((int) $binData[$i]['pop'] - $cp);
                        $newJ = $seatsOf((int) $binData[$j]['pop'] + $cp);
                        $delta = ($newI + $newJ) - ($seatsOf((int) $binData[$i]['pop']) + $seatsOf((int) $binData[$j]['pop']));
                        $gain = abs($gap) - abs($gap + $delta);
                        if ($gain <= 0) {
                            continue;
                        }
                        $adjacent = $touches($binSets[$j], $jid);
                        $cand = ['from' => $i, 'to' => $j, 'jid' => $jid, 'gain' => $gain, 'adjacent' => $adjacent];
                        if ($best === null
                            || $cand['gain'] > $best['gain']
                            || ($cand['gain'] === $best['gain'] && $cand['adjacent'] && ! $best['adjacent'])) {
                            $best = $cand;
                        }
                    }
                }
            }
            if ($best === null) {
                break;   // no single move helps — the caller records it honestly
            }

            $cp = (int) $childById[$best['jid']]->population;
            $binData[$best['from']]['jids'] = array_values(array_filter(
                $binData[$best['from']]['jids'],
                fn ($x) => $x !== $best['jid']
            ));
            $binData[$best['from']]['pop'] -= $cp;
            $binData[$best['to']]['jids'][] = $best['jid'];
            $binData[$best['to']]['pop'] += $cp;
        }

        // Re-seat every bin under the same Step 11 arithmetic — INCLUDING
        // the override badge (operator hand-check 2026-08-30, the Seoul
        // 3-seat district): the walk-2 law says floor_override = seats
        // below the floor, and a repaired bin's seats changed, so the flag
        // must re-stamp. Before this, a lawful sub-floor landing left the
        // repair UNFLAGGED and the completeness band check rightly refused
        // the whole map into review.
        foreach ($binData as &$b) {
            $b['fractional'] = $b['pop'] / max($binQuota, 1);
            $b['seats'] = $seatsOf((int) $b['pop']);
            $b['floor_override'] = $b['seats'] < $floor;
        }
        unset($b);

        return $binData;
    }

    /**
     * INERT CHILD LAYER (operator ruling 2026-07-23): a child layer whose
     * stored populations sum to ZERO under a scope that holds people cannot
     * apportion anything — border-off-raster ingestion left phantom or
     * empty children (Foammulah's polygon sits 9 km offshore of its parent
     * with 0% overlap while the parent's own geometry measures its stored
     * population exactly). Such a layer is inert for districting: the scope
     * is EFFECTIVELY CHILDLESS and draws itself over its own geometry and
     * raster (the root-leaf / leaf-giant law). The children remain as
     * territory records — they hold nobody, so no representation is lost.
     */
    public function childLayerIsInert(string $scopeId): bool
    {
        // THE LEVEL LAW (2026-08-30): inertness reads the children's own
        // rows, the same frame every split reads.
        $scopePop = (int) DB::table('jurisdictions')
            ->where('id', $scopeId)->value('population');
        if ($scopePop <= 0) {
            return false;
        }
        $rows = $this->levelRows($scopeId);

        return $rows !== [] && array_sum($rows) === 0;
    }

    /**
     * MAP-LEVEL ZERO-POP ABSORPTION (2026-07-23, rotten-borough class).
     *
     * Step 10b absorbs zero-pop bins inside one scope frame, but a
     * '(Scattered Remainder)' child whose siblings are ALL giants has no
     * live bin in-frame — its 1-seat district can only be healed once the
     * whole map is filed. This pass runs at finalize: every seated district
     * measuring zero people merges its members into the nearest live
     * district ON THE MAP (member-centroid distance, district_number ties —
     * deterministic), moving zero population and zero seats; the emptied
     * row soft-deletes via recomputeDistrict. No live district anywhere, or
     * a zero-pop root jurisdiction → nothing absorbs, and the completeness
     * gate reviews the map honestly. Each absorption appends to the audit
     * chain.
     *
     * @return int districts absorbed
     */
    public function absorbZeroPopDistricts(string $legislatureId, object $leg, string $mapId): int
    {
        $rootPop = (int) DB::table('jurisdictions')
            ->where('id', $leg->jurisdiction_id)->value('population');
        if ($rootPop <= 0) {
            return 0;
        }

        // Zero-pop rows AND entitlement-zero CRUMBS (2026-07-25, De'an
        // class): a composite district whose fractional rounds to zero
        // (fractional_seats < 0.5) holds unearned seats over a handful of
        // people — its own scope frame has no live sibling (all giants), so
        // only this map-level pass can merge it. The people transfer with
        // the members (the conservation arm below adds their stored pops to
        // the target). Drawn pieces are never crumbs (their fracs are
        // seat-scale); the selector keeps them out via subdivision links.
        $candidates = DB::table('legislature_districts as d')
            ->where('d.map_id', $mapId)->whereNull('d.deleted_at')
            ->where('d.seats', '>', 0)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('legislature_district_jurisdictions as ldx')
                    ->whereColumn('ldx.district_id', 'd.id')
                    ->whereNotNull('ldx.subdivision_id');
            })
            ->orderBy('d.district_number')
            ->get(['d.id', 'd.district_number', 'd.seats', 'd.actual_population', 'd.jurisdiction_id']);

        // Entitlement is recomputed from FIRST PRINCIPLES — the stored
        // fractional cannot be trusted for crumbs (De'an's 445-person
        // 1-seat district stored fractional 1.000000, computed against the
        // degenerate pool-of-1 quota). Crumb iff its people are under HALF
        // a seat's worth at its own scope's quota (scope pop / cascade
        // budget; legislature root quota as the fallback frame).
        // A populated crumb's seats are only unlawful when they are EXCESS:
        // in a floor-infeasible pool (distribute-what-is-available, 1-seat
        // minimum) sub-half fracs are the lawful norm and must stay. Guard:
        // absorb a populated crumb only while the map OVER-seats and the
        // absorption moves the total toward the budget (each absorption
        // strictly improves drift; De'an 66/65 -> 65/65). Zero-pop rows
        // absorb unconditionally — nobody loses representation.
        $rootQuota = $rootPop / max((int) $leg->type_a_seats, 1);
        $seatExcess = (int) DB::table('legislature_districts')
                ->where('map_id', $mapId)->whereNull('deleted_at')->sum('seats')
            - (int) $leg->type_a_seats;
        $zeroRows = collect();
        foreach ($candidates as $d) {
            $pop = (int) $d->actual_population;
            if ($pop === 0) {
                $zeroRows->push($d);
                continue;
            }
            $quota = $rootQuota;
            if ($d->jurisdiction_id !== null) {
                $scopePop = (int) DB::table('jurisdictions')
                    ->where('id', $d->jurisdiction_id)->value('population');
                $scopeBudget = $this->computeSeatBudget((string) $d->jurisdiction_id, $legislatureId);
                if ($scopePop > 0 && $scopeBudget !== null && $scopeBudget > 0) {
                    $quota = $scopePop / $scopeBudget;
                }
            }
            if ($quota > 0 && $pop < 0.5 * $quota && (int) $d->seats <= $seatExcess) {
                $zeroRows->push($d);
                $seatExcess -= (int) $d->seats;
            }
        }
        $zeroRows = $zeroRows->values();
        if ($zeroRows->isEmpty()) {
            return 0;
        }

        $absorbed = 0;
        foreach ($zeroRows as $z) {
            $target = DB::selectOne('
                WITH zc AS (
                    SELECT ST_Centroid(ST_Collect(ST_Centroid(j.geom))) AS g
                      FROM legislature_district_jurisdictions ldj
                      JOIN jurisdictions j ON j.id = ldj.jurisdiction_id
                     WHERE ldj.district_id = ? AND j.geom IS NOT NULL
                )
                SELECT ld.id
                  FROM legislature_districts ld
                  JOIN legislature_district_jurisdictions ldj ON ldj.district_id = ld.id
                  JOIN jurisdictions j ON j.id = ldj.jurisdiction_id, zc
                 WHERE ld.map_id = ? AND ld.deleted_at IS NULL
                   AND ld.id <> ? AND ld.actual_population > 0
                   AND j.geom IS NOT NULL
                 GROUP BY ld.id, ld.district_number, zc.g
                 ORDER BY ST_Distance(ST_Centroid(ST_Collect(ST_Centroid(j.geom))), zc.g) ASC,
                          ld.district_number ASC
                 LIMIT 1
            ', [$z->id, $mapId, $z->id]);
            if ($target === null) {
                // Geometry-blind fallback: nearness is a preference, not an
                // eligibility rule (drawn-piece districts carry geomless
                // members — Perpignan-3 class). The largest live district
                // absorbs with the least relative distortion; ties resolve
                // by district_number (determinism is a settled property).
                $target = DB::table('legislature_districts')
                    ->where('map_id', $mapId)->whereNull('deleted_at')
                    ->where('id', '<>', $z->id)
                    ->where('actual_population', '>', 0)
                    ->orderByDesc('actual_population')
                    ->orderBy('district_number')
                    ->first(['id']);
            }
            if ($target === null) {
                continue;   // no live district anywhere — honest review instead
            }

            $memberIds = DB::table('legislature_district_jurisdictions')
                ->where('district_id', $z->id)->pluck('jurisdiction_id')->all();
            $preTarget = DB::table('legislature_districts')
                ->where('id', $target->id)->first(['actual_population', 'fractional_seats']);
            $movedStored = $memberIds === [] ? 0
                : (int) DB::table('jurisdictions')->whereIn('id', $memberIds)->sum('population');
            DB::table('legislature_district_jurisdictions')
                ->where('district_id', $z->id)
                ->update(['district_id' => $target->id]);

            // Target keeps its Step-11 seats (zero people moved); spatial
            // stats recompute. The emptied zero-pop district soft-deletes
            // itself inside recomputeDistrict.
            $this->recomputeDistrict((string) $target->id, $legislatureId, $leg, true);
            $this->recomputeDistrict((string) $z->id, $legislatureId, $leg, true);

            // POPULATION CONSERVATION (Perpignan-3 class): recomputeDistrict
            // re-derives population from member STORED pops — a drawn-piece
            // target (geomless / zero-stored members) would be clobbered to
            // 0, minting a NEW rotten borough. The target's measured
            // population is not a function of the members it absorbs: it
            // keeps its own value plus the stored people it actually gained.
            DB::table('legislature_districts')->where('id', $target->id)->update([
                'actual_population' => (int) ($preTarget->actual_population ?? 0) + $movedStored,
                'fractional_seats'  => $preTarget->fractional_seats,
                'updated_at'        => now(),
            ]);

            app(\App\Services\AuditService::class)->append(
                module: 'elections',
                event: 'district_map.zero_pop_absorbed',
                payload: [
                    'map_id'            => $mapId,
                    'legislature_id'    => $legislatureId,
                    'absorbed_district' => (string) $z->id,
                    'district_number'   => (int) $z->district_number,
                    'seats_removed'     => (int) $z->seats,
                    'into_district'     => (string) $target->id,
                    'member_count'      => count($memberIds),
                ],
                ref: 'WF-ELE-02',
                jurisdictionId: (string) $leg->jurisdiction_id,
            );
            $absorbed++;
        }

        return $absorbed;
    }

    /**
     * Recompute seats + geometry for a district based on its current members.
     * If the district has no remaining members, soft-delete it.
     *
     * $poolAdj (2026-09-02, the composite planner cost): the caller's sibling
     * adjacency — Step 7's $adj, jid => neighbour jids over the scope's
     * AVAILABLE children (non-giant, geometry-bearing, unassigned). When it
     * is given, the contiguity walk and the avoidability test read it and
     * the two pairwise ST_Intersects queries per district do not run; with
     * $skipSeatsUpdate the seat frame (scope budget, sibling quotas, share
     * base) is not loaded either, because nothing in it is written. A pool
     * neighbour is an available sibling by construction, so an orphan with
     * any pool neighbour marks an avoidable break and one with none (it
     * borders giants or nothing) is the lawful island exemption — the same
     * two outcomes the queries produced. Callers without the adjacency (the
     * manual draw, the backfill, the residue plane) pass null and run as
     * before.
     */
    public function recomputeDistrict(
        string $districtId,
        string $legislatureId,
        object $leg,
        bool   $skipSeatsUpdate = false,  // true when called from auto-composite: preserve Step-11 seats
        ?array $poolAdj = null
    ): void
    {
        $jids = DB::table('legislature_district_jurisdictions as ldj')
            ->where('ldj.district_id', $districtId)
            ->pluck('ldj.jurisdiction_id')
            ->toArray();

        if (empty($jids)) {
            DB::table('legislature_districts')
                ->where('id', $districtId)
                ->update(['deleted_at' => now()]);
            return;
        }

        $totalPop = (int) DB::table('jurisdictions')->whereIn('id', $jids)->sum('population');

        // THE SEAT FRAME (2026-09-02, the composite planner cost): scope
        // budget, sibling quotas and the giant-sibling set. Loaded to WRITE
        // seats (the manual path) and, when the caller brought no adjacency,
        // to name the giant siblings for the avoidability test. The autoseed
        // path with $poolAdj needs neither and skips the whole frame. The
        // unused scope-row read and the unused share-base read that sat in
        // the scope branch are gone; shareBase is read once, on the
        // scope-less branch that uses it. The frame body keeps its
        // indentation on purpose: a re-indent would bury the change.
        $needFrame       = ! $skipSeatsUpdate || $poolAdj === null;
        $giantSiblingIds = [];
        if ($needFrame) {
        ['giant' => $giantThreshold, 'floor' => $floorBoundary] = $this->thresholds($leg->jurisdiction_id);
        $floor   = ConstitutionalDefaults::floor($leg->jurisdiction_id);
        $ceiling = ConstitutionalDefaults::ceiling($leg->jurisdiction_id);

        // Use local quota from the district's scope rather than the root quota.
        $distScopeId = DB::table('legislature_districts')->where('id', $districtId)->value('jurisdiction_id');
        if ($distScopeId) {
            $scopeChildrenPop = (int) DB::table('jurisdictions')
                ->where('parent_id', $distScopeId)
                ->whereNull('deleted_at')
                ->sum('population');
            // Seat budget via the gated cascade. Falls back to proportional
            // approximation only in degenerate cases.
            // Refusal, not approximation (the Bayern 70/71 verdict,
            // operator order 2026-08-30): the repair/recompute plane minted
            // through this same silent path — it now fails loudly instead.
            $distSeatBudget = $this->computeSeatBudget($distScopeId, $legislatureId);
            if ($distSeatBudget === null) {
                throw new \RuntimeException(
                    'Seat budget resolver returned null for scope '.$distScopeId
                    .' — refusing to approximate (operator ruling 2026-08-30).'
                );
            }
            $fullQuota = $scopeChildrenPop / max($distSeatBudget, 1);
            // Adjust to non-giant quota so stored fractional is comparable to
            // sibling fracs. `type_a_apportioned` here is the legacy property
            // name carried into computeNonGiantQuota() — populated via the
            // gated cascade.
            $distChildren = DB::table('jurisdictions')
                ->where('parent_id', $distScopeId)
                ->whereNull('deleted_at')
                ->get(['id', 'population']);
            $distChildStd = $distChildren->map(function ($c) use ($fullQuota, $legislatureId) {
                $obj = new \stdClass();
                $obj->id                 = $c->id;
                $obj->population         = $c->population;
                $obj->fractional_seats   = (float) $c->population / max($fullQuota, 1);
                $obj->type_a_apportioned = $this->computeSeatBudget($c->id, $legislatureId);
                return $obj;
            })->all();

            // Giant siblings at this scope — never available to the composite pool,
            // so a border to one of them cannot make a district "fixable"
            // (round-8 gbr ruling: flag non-contiguity only when contiguity was
            // possible among the AVAILABLE siblings).
            $giantSiblingIds = [];
            foreach ($distChildStd as $c) {
                if ((float) $c->fractional_seats >= $giantThreshold) {
                    $giantSiblingIds[$c->id] = true;
                }
            }
            $quota = $this->computeNonGiantQuota($distChildStd, $fullQuota, $distSeatBudget, $scopeChildrenPop, $giantThreshold, $floor);

            // Quota cap: when giants consume most of the seat budget, the remaining
            // non-giant pool may be < floor. effectiveFloor = min(floor, nonGiantBudget) so
            // that the constitutional floor yields to the quota cap (not the reverse).
            $giantSeatsForFloor = 0;
            foreach ($distChildStd as $c) {
                if ((float) $c->fractional_seats >= $giantThreshold) {
                    $giantSeatsForFloor += $c->type_a_apportioned !== null
                        ? (int) $c->type_a_apportioned
                        : max($floor, (int) round((float) $c->fractional_seats));
                }
            }
            $effectiveFloor = min($floor, max(1, $distSeatBudget - $giantSeatsForFloor));
        } else {
            // Children-sum share base (Kentucky ruling 2026-07-18) — the
            // fallback denominator must match the cascade's own base.
            $reRootPop = \App\Services\Districting\LeafGiantResolver::shareBase((string) $leg->jurisdiction_id);
            $quota = $reRootPop / max((int) $leg->type_a_seats, 1);
            $effectiveFloor = $floor;   // no scope context — cannot determine quota cap
            $giantSiblingIds = [];      // no scope context — treat every sibling as available
        }
        $fractional = $totalPop / max($quota, 1);
        // Dominant-atom fix (2026-08-26): nearest, ceiling-clamped — the
        // manual/recompute plane mirrors Step 11 exactly; sub-floor is the
        // marked floor_override posture, never inflated seats. The ceiling
        // exception (2026-08-28) then lifts any forced sub-2 landing to
        // exactly 2 via bonus seats added to the legislature.
        $lawfulSeats   = min($ceiling, max(0, (int) round($fractional)));
        $bonusSeats    = $this->ceilingExceptionBonus($lawfulSeats, (int) round((float) $totalPop));
        $seats         = $lawfulSeats + $bonusSeats;
        $floorOverride = $lawfulSeats < $floor;
        }   // end of the seat frame

        // Pre-compute spatial stats from member jurisdiction geometries.
        // Running per-district at write time (create/update) is fast — typically
        // 1–40 member jurisdictions per district.  This avoids the O(n) ST_Union
        // fan-out that timed out when computed for all 274 Earth districts on page load.
        // Compactness: convex hull ratio + centroid spread.
        // Both metrics are better suited than Polsby-Popper for admin-unit districting
        // because they do not penalise natural coastlines or water bodies.
        //
        // convex_hull_ratio = ST_Area(union) / ST_Area(ST_ConvexHull(union))  [0–1, higher=better]
        // Union first so shared borders cancel cleanly before deriving metrics.
        // Two-tier conditional simplify on huge geoms — same pattern as the
        // adjacency queries. ST_Union over multiple multipart polygons is
        // super-linear in total vertex count, so a Canadian district holding
        // Nunavut (5.4M verts) + Ontario (3.7M) + Quebec (2.2M) at raw
        // resolution can spend 5-10 min in this one call. Simplified inputs
        // make Union seconds. Compactness (area-ratio) and component count
        // are insensitive to ~110m boundary precision; the metric is robust.
        // SHAPE RECALL (operator order 2026-08-30): the three numbers below
        // are pure functions of the member set. A store hit skips the
        // fusion and the contiguity walk entirely; a miss computes exactly
        // as before and remembers the result as a kept winner.
        $shapeFp = $this->shapeFingerprint($jids);
        $cachedShape = $this->shapeStatsLookup($shapeFp);
        if ($cachedShape !== null && $cachedShape->is_contiguous !== null) {
            $spatialRow = (object) [
                'convex_hull_ratio' => $cachedShape->convex_hull_ratio,
                'num_geom_parts'    => $cachedShape->num_geom_parts,
            ];
            $isContiguous = (bool) $cachedShape->is_contiguous;
        } else {
        $jidPlaceholders = implode(',', array_fill(0, count($jids), '?'));
        // Pull-engine read path (2026-07-19, mechanics only): the simplify
        // cache holds the EXACT tier expression for >50k-vertex rows —
        // ST_Simplify is deterministic, so COALESCE preserves identical
        // outputs while skipping the expensive per-call simplify (Nunavut's
        // tier-1 pass alone is ~55 s, paid once at precompute).
        $this->stepBegin('step12.geometry');
        $spatialRow = DB::selectOne("
            WITH g AS (
                SELECT COALESCE(s.geom,
                           CASE
                               WHEN ST_NPoints(j.geom) > 1000000
                                    THEN ST_MakeValid(ST_Simplify(j.geom, 0.01))
                               WHEN ST_NPoints(j.geom) > 50000
                                    THEN ST_MakeValid(ST_Simplify(j.geom, 0.001))
                               ELSE ST_MakeValid(j.geom)
                           END
                       ) AS geom
                FROM jurisdictions j
                LEFT JOIN jurisdiction_simplified s ON s.jurisdiction_id = j.id
                WHERE j.id IN ({$jidPlaceholders})
                  AND j.geom IS NOT NULL AND j.deleted_at IS NULL
            ),
            union_cte AS (
                SELECT ST_MakeValid(ST_Union(g.geom)) AS geom FROM g
            )
            SELECT
                ST_Area(geom) / NULLIF(ST_Area(ST_ConvexHull(geom)), 0) AS convex_hull_ratio,
                ST_NumGeometries(geom)                                   AS num_geom_parts
            FROM union_cte
        ", $jids);
        $this->stepEnd('step12.geometry');

        // Contiguity: graph connectivity check via ST_Intersects adjacency + BFS.
        // Single-member districts are always contiguous by definition — their
        // internal island geography (Michigan UP, Hawaiian islands, etc.) is irrelevant.
        //
        // Multi-member districts: two members are "adjacent" if their geometries
        // actually intersect (share at least one point — i.e., a real land border).
        // We use the GiST index bbox operator && as a fast pre-filter, then confirm
        // with ST_Intersects.  This prevents coastal jurisdictions separated by water
        // (harbors, straits, bays) from being falsely declared adjacent; the old
        // approach used ST_Expand(geom, 1.35) which created ~150 km false adjacencies.
        //
        // BFS from the first member; if all N members are reachable the district is
        // contiguous.  FALSE means ≥1 member is isolated (not reachable via real borders).
        if (count($jids) <= 1) {
            $isContiguous = true;
        } else {
            // Two-tier conditional simplify — same pattern as Step 7. Tier 1
            // (>1M verts) at 0.01° (~1.1km) for Nunavut-class outliers; Tier 2
            // (>50k verts) at 0.001° (~110m) for normal large geoms.
            // ST_MakeValid handles self-intersections that simplification can
            // introduce on complex coastlines.
            $adj       = [];
            $adjCounts = [];
            if ($poolAdj !== null) {
                // Caller adjacency (Step 7's edges among available siblings),
                // restricted to this district's members. Degree = the number
                // of member neighbours, the same count the pair rows gave.
                $inDistrict = array_flip(array_map('strval', $jids));
                foreach ($jids as $ja) {
                    foreach ($poolAdj[$ja] ?? [] as $nb) {
                        if (isset($inDistrict[$nb])) {
                            $adj[$ja][] = $nb;
                            $adjCounts[$ja] = ($adjCounts[$ja] ?? 0) + 1;
                        }
                    }
                }
            } else {
            $jidPh = implode(',', array_fill(0, count($jids), '?'));
            // Pull-engine read path (2026-07-19, mechanics only): same
            // simplify-cache COALESCE as the union CTE above — identical
            // outputs, simplify paid once.
            $adjPairs = DB::select("
                WITH g AS (
                    SELECT j.id,
                           COALESCE(s.geom,
                               CASE
                                   WHEN ST_NPoints(j.geom) > 1000000
                                        THEN ST_MakeValid(ST_Simplify(j.geom, 0.01))
                                   WHEN ST_NPoints(j.geom) > 50000
                                        THEN ST_MakeValid(ST_Simplify(j.geom, 0.001))
                                   ELSE j.geom
                               END
                           ) AS geom
                    FROM jurisdictions j
                    LEFT JOIN jurisdiction_simplified s ON s.jurisdiction_id = j.id
                    WHERE j.id IN ({$jidPh})
                      AND j.geom IS NOT NULL
                      AND j.deleted_at IS NULL
                )
                SELECT a.id AS a_id, b.id AS b_id
                FROM g a
                JOIN g b ON b.id > a.id
                    AND a.geom && b.geom
                    AND ST_Intersects(a.geom, b.geom)
            ", $jids);

            foreach ($adjPairs as $p) {
                $adj[$p->a_id][] = $p->b_id;
                $adj[$p->b_id][] = $p->a_id;
                $adjCounts[$p->a_id] = ($adjCounts[$p->a_id] ?? 0) + 1;
                $adjCounts[$p->b_id] = ($adjCounts[$p->b_id] ?? 0) + 1;
            }
            }   // end of the query path

            // Start BFS from the most-connected member (highest adjacency count).
            // This prevents the case where $jids[0] is a geographic island with zero
            // land borders (e.g. Nanaoxian in Guangzhou Province): if BFS starts at
            // the island it visits only 1 node, wrongly orphaning all mainland members
            // and causing the island-exemption loop to check mainland nodes (which all
            // have sibling borders), so the exemption never fires.
            // Starting from the most-connected node guarantees BFS finds the largest
            // mainland cluster first, leaving only true islands as orphans.
            $startNode = $jids[0];
            if (!empty($adjCounts)) {
                arsort($adjCounts);
                $startNode = (string) array_key_first($adjCounts);
            }

            $visited = [];
            $queue   = [$startNode];
            $qh      = 0;
            while (isset($queue[$qh])) {
                $node = $queue[$qh++];
                if (isset($visited[$node])) continue;
                $visited[$node] = true;
                foreach ($adj[$node] ?? [] as $nb) {
                    if (!isset($visited[$nb])) $queue[] = $nb;
                }
            }
            $isContiguous = count($visited) === count($jids);

            // If non-contiguous, check whether contiguity was even achievable.
            // Island jurisdictions (Hawaii, Puerto Rico, Guam…) can never be made
            // contiguous with mainland members — no map drawing can fix it.
            //
            // For each orphaned (BFS-unreachable) member, ask: does it share any
            // land border with ANY sibling jurisdiction (same parent_id)?
            // The GiST bbox pre-filter makes this near-instant for true islands —
            // Hawaii's bbox has zero overlap with any other US state → 0 candidates.
            // If ANY orphaned member has no sibling border at all, the non-contiguity
            // is geographic/unavoidable → override to contiguous (no flag).
            if (!$isContiguous) {
                // Round-8 (operator ruling, the gbr case): flag non-contiguity ONLY
                // when contiguity was POSSIBLE among the AVAILABLE siblings. A border
                // to a GIANT sibling doesn't count — the giant was never in the
                // composite pool (Scotland and Wales border only England, which is a
                // giant, so {Scotland, Wales, NI} is exempt). Exemption now requires
                // EVERY orphaned piece to be unavoidable, which also removes the old
                // start-node lottery (the exempt piece being the BFS start used to
                // flip the flag between otherwise-identical districts).
                $allUnavoidable = true;
                $orphanedJids = array_values(array_filter($jids, fn($j) => !isset($visited[$j])));
                foreach ($orphanedJids as $oj) {
                    if ($poolAdj !== null) {
                        // Caller adjacency: any pool neighbour is an available
                        // sibling, so the break was avoidable; none means the
                        // piece borders only giants or nothing (unavoidable).
                        if (! empty($poolAdj[$oj])) {
                            $allUnavoidable = false;
                            break;
                        }
                        continue;
                    }
                    // Ask: does this orphaned member share any spatial border with
                    // any sibling (same parent_id) jurisdiction at all?
                    // Uses ST_Intersects (not ST_Touches or ST_Dimension) because:
                    //   • Simplified geoBoundaries polygons sometimes share only a vertex
                    //     (dim=0) rather than a full edge; ST_Intersects still returns TRUE.
                    //   • The BFS start-node fix (most-connected node) is what correctly
                    //     orphans true islands. Once Nanaoxian-style islands ARE orphaned,
                    //     they have NO bbox-overlapping siblings at all → this query returns
                    //     nothing → $hasSiblingBorder = null → exemption fires correctly.
                    //   • ST_Intersects only fails for containment artifacts (coastal polygon
                    //     geometrically containing an island), but those islands have no bbox
                    //     overlap with any sibling anyway, so this query never reaches them.
                    $borderSiblings = DB::select("
                        SELECT b.id
                        FROM jurisdictions a
                        JOIN jurisdictions b
                            ON b.parent_id = a.parent_id
                            AND b.id != a.id
                            AND b.deleted_at IS NULL
                            AND b.geom IS NOT NULL
                            AND a.geom && b.geom
                            AND ST_Intersects(a.geom, b.geom)
                        WHERE a.id = ?
                          AND a.deleted_at IS NULL
                    ", [$oj]);
                    foreach ($borderSiblings as $bs) {
                        if (!isset($giantSiblingIds[$bs->id])) {
                            // This piece borders an AVAILABLE sibling — a better
                            // grouping existed, so the break was avoidable.
                            $allUnavoidable = false;
                            break 2;
                        }
                    }
                }
                if ($allUnavoidable) {
                    $isContiguous = true;
                }
            }
        }

        $this->shapeStatsStore(
            $shapeFp,
            $spatialRow?->convex_hull_ratio !== null ? (float) $spatialRow->convex_hull_ratio : null,
            $spatialRow?->num_geom_parts !== null ? (int) $spatialRow->num_geom_parts : null,
            $isContiguous,
            kept: true,
        );
        }

        // No geometry stored on the district record itself —
        // the revealed layer renders member jurisdiction polygons directly.
        //
        // When $skipSeatsUpdate is true (called from auto-composite), Step 11 already seated
        // the district by nearest rounding against the SCOPE's pool quota — do NOT re-derive
        // seats here, where the quota context (this district's members alone) differs and
        // would shift the fractional. Only spatial stats are refreshed. Both paths obey the
        // same law: nearest rounding, no total-forcing (operator ruling 2026-07-13).
        // NOTE: polsby_popper column was dropped by migration
        // 2026_04_23_000003_drop_unused_district_and_jurisdiction_columns —
        // superseded by convex_hull_ratio. Do NOT add it back here.
        $distUpdate = [
            'actual_population' => $totalPop,
            'num_geom_parts'    => $spatialRow?->num_geom_parts !== null ? (int) $spatialRow->num_geom_parts : null,
            'convex_hull_ratio' => $spatialRow?->convex_hull_ratio !== null ? round((float) $spatialRow->convex_hull_ratio, 6) : null,
            'is_contiguous'     => $isContiguous,
            'updated_at'        => now(),
        ];
        if (!$skipSeatsUpdate) {
            $distUpdate['seats']            = $seats;
            $distUpdate['bonus_seats']      = $bonusSeats;
            $distUpdate['fractional_seats'] = $fractional;
            $distUpdate['floor_override']   = $floorOverride;
        }
        DB::table('legislature_districts')
            ->where('id', $districtId)
            ->update($distUpdate);

        // Flush all revealed GeoJSON caches for this legislature.
        // The broad tag "revealed.{$legislatureId}" was added to every revealedGeoJson()
        // cache entry, so one flush here invalidates every scope × map × zoom combination.
        //
        // NOT on the autoseed path ($skipSeatsUpdate): there this runs once per
        // district, and flushing the same tag N times leaves exactly the state
        // one flush leaves. runAutoCompositeForScope flushes once after Step 12
        // instead. The manual create/update path passes false and is untouched.
        if (! $skipSeatsUpdate) {
            \App\Services\GeojsonDurableCache::flushLegislature((string) $legislatureId);
        }
    }

    /**
     * Build k seeds via greedy farthest-point from a given first seed.
     * Seeds 2..k are chosen iteratively as the jurisdiction whose minimum distance
     * to any already-chosen seed is maximised (maximises inter-seed spread).
     * Used by the Phase-A exhaustive scan to generate diverse BFS starting configurations
     * from every possible first seed.
     */
    private function farPointSeeds(string $firstSeed, int $k, array $jids, array $centroids): array
    {
        $seeds   = [$firstSeed];
        $seedSet = [$firstSeed => true];
        while (count($seeds) < $k) {
            $farthest   = null;
            $maxMinDist = -1.0;
            foreach ($jids as $jid) {
                if (isset($seedSet[$jid])) continue;
                $minDist = PHP_FLOAT_MAX;
                foreach ($seeds as $seed) {
                    $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$seed]['x'] ?? 0.0);
                    $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$seed]['y'] ?? 0.0);
                    $d  = $dx * $dx + $dy * $dy;
                    if ($d < $minDist) $minDist = $d;
                }
                if ($minDist > $maxMinDist) { $maxMinDist = $minDist; $farthest = $jid; }
            }
            if ($farthest === null) break;
            $seeds[]            = $farthest;
            $seedSet[$farthest] = true;
        }
        return $seeds;
    }

    /**
     * Partition a connected component into geographically compact, contiguous districts
     * using distance-filtered BFS expansion from pre-selected starting jurisdictions.
     *
     * The adjacency table may contain false-positive long-distance edges (data artefacts).
     * All adjacency traversals in this function filter out edges longer than 4× the
     * 90th-percentile edge length for the component.  This prevents false edges from
     * pulling distant jids into a bin during BFS (root cause of geometric non-contiguity)
     * and from fooling the per-swap contiguity guard or post-swap full-revert check.
     *
     * The multi-attempt loop in runAutoCompositeForScope() calls this once per seed
     * set (every member as first seed + a population-anchor set) per k value and
     * keeps the best-scoring configuration.
     *
     * Algorithm:
     *  1. Distance threshold: compute p90 × 16 of adjacency edge lengths for the component
     *  2. BFS expansion (distance-filtered): round-robin from k seeds
     *  3. Isolated-jid assignment: adjacency-aware, distance-filtered, standalone fallback
     *  4. Population balance swaps: border transfers chasing per-bin INTEGER seat targets
     *     (minimax, dynamic retargeting — see optimalIntegerTargets)
     *  5. Post-swap contiguity validation: full revert if any swap broke contiguity
     *  6. Post-repair merge: merge undersized bins (< floor frac) into adjacent absorbers
     *
     * @param  array $seeds    Pre-computed seed jurisdiction IDs (one per desired district)
     * @param  array $jids     Jurisdiction IDs in this component
     * @param  array $childById Jurisdiction data keyed by ID (population, fractional_seats, …)
     * @param  array $adj      Adjacency map [jid => [neighbor_jid, …]]
     * @param  array $centroids ['x' => lon, 'y' => lat] keyed by jurisdiction ID
     * @return array           Array of bins; each bin = array of jurisdiction IDs
     */
    /**
     * The component's false-positive-edge cap: p90 of the squared centroid
     * distance over its adjacency edges, ×16 (= 4²). Any edge longer than 4×
     * the "typical longest real edge" is ignored in BFS queuing, isolated-jid
     * lookup, swap guards and the post-swap revert check — without it a single
     * bad adjacency row pulls a distant jurisdiction into a bin and the result
     * looks contiguous in the graph while being split on the ground.
     *
     * Extracted verbatim from geographicSeedExpansion (2026-08-09) so a k's
     * seed sets pay it once between them instead of once each.
     */
    private function componentEdgeCapSq(array $jids, array $adj, array $centroids): float
    {
        $jidSet     = array_flip($jids);
        $adjDistsSq = [];
        foreach ($jids as $jid) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($jidSet[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                $adjDistsSq[] = $dx * $dx + $dy * $dy;
            }
        }
        sort($adjDistsSq);
        $p90Idx = max(0, (int) floor(count($adjDistsSq) * 0.90) - 1);

        return !empty($adjDistsSq) ? $adjDistsSq[$p90Idx] * 16.0 : PHP_FLOAT_MAX;
    }

    private function geographicSeedExpansion(
        array $jids,
        array $childById,
        array $adj,
        array $centroids,
        array $seeds,
        float $giantThreshold,
        float $floorBoundary,
        bool  $bfsOnly = false, // when true: return after BFS expansion, skip balance/compact passes
        int   $compBudget = 0,  // component seat budget — enables integer-quota targeting in the passes
        ?array $presetBins = null, // round-7: refine these bins through the passes, skipping seed+BFS
        ?float $edgeCapSq = null   // caller-hoisted componentEdgeCapSq() — identical value, computed once
    ): array {
        // Pre-compute the "BFS full" threshold (slightly below giant) used to gate
        // expansion. With default 5/9 this is 9.49 (giant=9.5 minus epsilon).
        $bfsFullThreshold = $giantThreshold - 0.01;
        if (empty($jids)) return [];

        // Degenerate: caller provided no seeds — return everything as one bin
        $k = $presetBins !== null ? count($presetBins) : count($seeds);
        if ($k < 1) return [$jids];

        $jidSet    = array_flip($jids); // O(1) membership test
        $totalPop  = array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $jids));
        $targetPop = $totalPop / $k;

        // Integer-quota targeting (operator doctrine): when the caller supplies the
        // component's seat budget, the refinement passes measure each bin against its own
        // whole-seat target (s_i × quota, Σs_i = budget, re-derived every iteration —
        // dynamic retargeting) instead of the uniform pop/k. Districts should land ON
        // whole seat multiples: that is what nearest-rounded seating rewards.
        // BFS itself still coarse-fills toward pop/k; only the passes chase integers.
        $quotaPop      = $compBudget > 0 ? $totalPop / $compBudget : 0.0;
        $intFloor      = (int) round($floorBoundary);
        $intCeiling    = (int) round($giantThreshold - 0.5);
        $useIntTargets = $quotaPop > 0.0;

        // ── Distance filter — computed once, used throughout all phases ──────────────
        // BFS expansion is the root cause of non-contiguous districts: when the adjacency
        // table contains a false-positive long-distance edge, BFS traverses it during
        // expansion and pulls a geographically distant jid into a bin.  The resulting bin
        // looks contiguous in the adjacency graph (reachable via the false edge) but is
        // geometrically non-contiguous.
        //
        // Fix: compute the 90th-percentile squared distance of all adjacency edges in this
        // component, multiply by 16 (= 4²).  Any edge longer than 4× the "typical longest
        // real edge" is ignored in BFS queuing, isolated-jid lookup, swap guards, and the
        // post-swap full-revert check.
        //
        // Hoisted (2026-08-09): this depends only on the component, the
        // adjacency map and the centroids — none of which change across a k's
        // seed sets — yet it was rebuilt and re-sorted on every one of the 639
        // Phase-A calls. The caller computes it once per component and passes
        // it in; the fallback keeps every other caller (and the reflection-
        // driven pins) on the original path with the identical value.
        $maxEdgeDistSq = $edgeCapSq ?? $this->componentEdgeCapSq($jids, $adj, $centroids);

        // ── Preset mode (round-7, the operator's five stringiness flags) ─────────
        // The sequential builder's winners never met the compact/smoothing passes —
        // their remainder district arrived as a crescent wrapped around the built
        // cores (Turkey's C, Yunnan's horseshoe, São Paulo's coastal band). Preset
        // mode drops caller-supplied bins straight into the full refinement
        // pipeline below — balance minimax, compact exchanges, border smoothing,
        // post-compact minimax — under the same integer-target deviation caps that
        // protect the equality wins.
        if ($presetBins !== null) {
            $bins     = array_map(fn($b) => array_values($b), array_values($presetBins));
            $binFracs = array_map(
                fn($b) => (float) array_sum(array_map(fn($jid) => (float) $childById[$jid]->fractional_seats, $b)),
                $bins
            );
            $assigned = [];
            foreach ($bins as $bi => $b) {
                foreach ($b as $jid) {
                    $assigned[$jid] = $bi;
                }
            }
        } else {
        // --- Initialize BFS bins ---
        $bins     = array_fill(0, $k, []);
        $binPops  = array_fill(0, $k, 0.0);
        $binFracs = array_fill(0, $k, 0.0);
        $assigned = [];
        $queues   = array_fill(0, $k, []);
        $qHead    = array_fill(0, $k, 0);

        foreach ($seeds as $i => $seed) {
            $bins[$i][]      = $seed;
            $binPops[$i]     = (float) $childById[$seed]->population;
            $binFracs[$i]    = (float) $childById[$seed]->fractional_seats;
            $assigned[$seed] = $i;
            foreach ($adj[$seed] ?? [] as $n) {
                if (!isset($jidSet[$n]) || isset($assigned[$n])) continue;
                $dx = ($centroids[$seed]['x'] ?? 0.0) - ($centroids[$n]['x'] ?? 0.0);
                $dy = ($centroids[$seed]['y'] ?? 0.0) - ($centroids[$n]['y'] ?? 0.0);
                if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                $queues[$i][] = $n;
            }
        }

        // --- BFS round-robin expansion (distance-filtered) ---
        // A bin is "full" when it exceeds the population target OR is at/near the 9.5
        // fractional cap.  Each iteration each bin BFS-grows by one adjacent jurisdiction.
        // Edges longer than $maxEdgeDistSq are skipped to prevent false-positive entries
        // from assigning geographically distant jids to the same bin.
        $maxIter = count($jids) * $k * 3;
        for ($iter = 0; $iter < $maxIter; $iter++) {
            $anyProgress = false;

            for ($i = 0; $i < $k; $i++) {
                $popFull  = $binPops[$i]  >= $targetPop  * 1.1;
                $fracFull = $binFracs[$i] >= $bfsFullThreshold;
                $binFull  = $popFull || $fracFull;

                $activeBins = 0;
                for ($j = 0; $j < $k; $j++) {
                    if ($binPops[$j] < $targetPop * 1.1 && $binFracs[$j] < $bfsFullThreshold) $activeBins++;
                }

                if ($binFull && $activeBins > 0) continue;

                while (isset($queues[$i][$qHead[$i]])) {
                    $next = $queues[$i][$qHead[$i]++];
                    if (isset($assigned[$next]) || !isset($jidSet[$next])) continue;

                    $nextFrac = (float) $childById[$next]->fractional_seats;

                    if ($binFracs[$i] + $nextFrac >= $giantThreshold) {
                        foreach ($adj[$next] ?? [] as $nbOfNext) {
                            if (!isset($assigned[$nbOfNext])) continue;
                            $adjJ = $assigned[$nbOfNext];
                            if ($adjJ !== $i && $binFracs[$adjJ] + $nextFrac < $giantThreshold) {
                                $queues[$adjJ][] = $next;
                            }
                        }
                        continue;
                    }

                    $bins[$i][]      = $next;
                    $binPops[$i]    += (float) $childById[$next]->population;
                    $binFracs[$i]   += $nextFrac;
                    $assigned[$next]  = $i;

                    foreach ($adj[$next] ?? [] as $n) {
                        if (!isset($jidSet[$n]) || isset($assigned[$n])) continue;
                        $dx = ($centroids[$next]['x'] ?? 0.0) - ($centroids[$n]['x'] ?? 0.0);
                        $dy = ($centroids[$next]['y'] ?? 0.0) - ($centroids[$n]['y'] ?? 0.0);
                        if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                        $queues[$i][] = $n;
                    }
                    $anyProgress = true;
                    break;
                }
            }

            if (!$anyProgress) break;
        }

        // --- Assign isolated jurisdictions ---
        // Jids not reached by BFS (their only adjacency paths exceeded the distance
        // threshold, or all neighbouring bins were full).  Distance filter applied here
        // too — prevents the same false edges from pulling them into non-adjacent bins.
        foreach ($jids as $jid) {
            if (isset($assigned[$jid])) continue;

            $jFrac      = (float) $childById[$jid]->fractional_seats;
            $nearestBin = -1;
            $minDist    = PHP_FLOAT_MAX;

            $adjacentBins = [];
            foreach ($adj[$jid] ?? [] as $neighbor) {
                if (!isset($assigned[$neighbor])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$neighbor]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$neighbor]['y'] ?? 0.0);
                if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                $adjacentBins[$assigned[$neighbor]] = true;
            }

            if (!empty($adjacentBins)) {
                foreach (array_keys($adjacentBins) as $i) {
                    if (!isset($binFracs[$i])) continue;
                    if ($binFracs[$i] + $jFrac >= $giantThreshold) continue;
                    $d = $this->closestApproachSq([$jid], $bins[$i], $centroids);
                    if ($d < $minDist) { $minDist = $d; $nearestBin = $i; }
                }
            } else {
                // No real adjacency or all filtered — nearest centroid fallback
                foreach (range(0, $k - 1) as $i) {
                    if (!isset($binFracs[$i])) continue;
                    if ($binFracs[$i] + $jFrac >= $giantThreshold) continue;
                    $d = $this->closestApproachSq([$jid], $bins[$i], $centroids);
                    if ($d < $minDist) { $minDist = $d; $nearestBin = $i; }
                }
            }

            if ($nearestBin >= 0) {
                $bins[$nearestBin][] = $jid;
                $binFracs[$nearestBin] += $jFrac;
                $assigned[$jid]       = $nearestBin;
            } else {
                $bins[]     = [$jid];
                $binFracs[] = $jFrac;
                $k++;
                $assigned[$jid] = $k - 1;
            }
        }
        } // end seed + BFS + isolated assignment (preset mode skips straight here)

        // --- Border swap refinement: improve population balance after BFS ---
        // Iteratively moves border jurisdictions between adjacent bins to minimise
        // population imbalance (sum of |binPop − targetPop| across all bins).
        // Each move must: (a) strictly reduce total imbalance, (b) keep the donor bin
        // at ≥ 5.0 fractional (constitutional floor), (c) keep the receiver bin
        // below 9.5 fractional (constitutional ceiling).
        //
        // The per-swap BFS contiguity guard and the post-swap full-revert both use
        // $maxEdgeDistSq (computed before BFS above) so false-positive edges cannot
        // trick them into allowing or missing a contiguity break.
        //
        // Runs at most count($jids) improvements (typically converges in much fewer).

        // Recompute $binPops — the isolated-jid section above does not update it.
        $binPops = array_map(
            fn($b) => (float) array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $b)),
            $bins
        );

        // BFS-only mode: return raw partition without running balance/compact passes.
        // Used by the Phase A exhaustive-seed scan in runAutoCompositeForScope() to
        // cheaply evaluate all N first-seed candidates before committing to the full pipeline.
        if ($bfsOnly) {
            return array_values(array_filter($bins, fn($b) => !empty($b)));
        }

        // Save pre-swap state so we can fully revert if the post-swap validation
        // detects that swaps created non-contiguous bins despite the per-swap guard.
        $preSwapBins  = array_map(fn($b) => array_values($b), $bins);
        $preSwapFracs = $binFracs;

        // Per-bin moment-of-inertia statistics for O(1) incremental Rg² computation.
        // Identity: Rg²_i = (Sx2_i + Sy2_i)/M_i − (Sx_i²+Sy_i²)/M_i²
        // Updated in O(1) after every swap by adding/subtracting the moved jid's contribution.
        $binSx  = array_fill(0, $k, 0.0); // sum(pop × lon)
        $binSy  = array_fill(0, $k, 0.0); // sum(pop × lat)
        $binSx2 = array_fill(0, $k, 0.0); // sum(pop × lon²)
        $binSy2 = array_fill(0, $k, 0.0); // sum(pop × lat²)
        for ($i = 0; $i < $k; $i++) {
            foreach ($bins[$i] as $sid) {
                $sp  = (float) $childById[$sid]->population;
                $sx  = $centroids[$sid]['x'] ?? 0.0;
                $sy  = $centroids[$sid]['y'] ?? 0.0;
                $binSx[$i]  += $sp * $sx;
                $binSy[$i]  += $sp * $sy;
                $binSx2[$i] += $sp * $sx * $sx;
                $binSy2[$i] += $sp * $sy * $sy;
            }
        }

        // --- Balance swap refinement: "best improvement" minimax steepest-descent ---
        // Each pass scans border-jid candidates and applies the single swap that most reduces
        // the MAXIMUM per-district deviation (Chebyshev / minimax norm), directly targeting
        // the user's goal of sub-2% deviation per district rather than sub-2% on average.
        //
        // Fast-skip: only swaps involving the current max-deviation bin can reduce the max.
        // New max is recomputed in O(k) per candidate (k ≤ 12 — negligible cost).
        // Constitutional constraints: donor bin stays ≥ 5.0 frac; receiver stays < 9.5 frac.
        $swapIter = 0;
        $swapMax  = count($jids) * 3;
        do {
            // Dynamic integer retargeting (operator doctrine): re-derive each bin's
            // whole-seat target every iteration — a bin drifting from 6.55 toward 8.12
            // retargets to the 8 ("I'm taking the 8.12 if an 8 is closer").
            $targets1 = $useIntTargets
                ? $this->optimalIntegerTargets($binPops, $quotaPop, $compBudget, $intFloor, $intCeiling)
                : null;
            $tpops1 = [];
            for ($ti = 0; $ti < $k; $ti++) {
                $tpops1[$ti] = $targets1 !== null ? max($targets1[$ti] * $quotaPop, 1.0) : max($targetPop, 1.0);
            }

            // Precompute current maximum deviation (normalized per-bin) — once per iteration, O(k)
            $currentMaxDev = 0.0;
            foreach ($binPops as $bi => $bp) {
                $d = abs($bp - $tpops1[$bi]) / $tpops1[$bi];
                if ($d > $currentMaxDev) $currentMaxDev = $d;
            }

            $bestImprovement = 0.0;
            $bestBI = -1; $bestBJ = -1;
            $bestBJid = null; $bestBRemainingI = null;
            $bestBJPop = 0.0; $bestBJFrac = 0.0;

            for ($i = 0; $i < $k; $i++) {
                if (empty($bins[$i])) continue;
                foreach ($bins[$i] as $jid) {
                    $jFrac = (float) $childById[$jid]->fractional_seats;
                    if ($binFracs[$i] - $jFrac < $floorBoundary) continue; // donor floor

                    $adjBins = [];
                    foreach ($adj[$jid] ?? [] as $nb) {
                        if (isset($assigned[$nb]) && $assigned[$nb] !== $i) {
                            $adjBins[$assigned[$nb]] = true;
                        }
                    }
                    if (empty($adjBins)) continue;

                    $jPop = (float) $childById[$jid]->population;
                    foreach (array_keys($adjBins) as $j) {
                        if ($binFracs[$j] + $jFrac >= $giantThreshold) continue;

                        // Fast skip: if neither bin i nor bin j holds the current max deviation,
                        // no swap between them can reduce the maximum.
                        $devI = abs($binPops[$i] - $tpops1[$i]) / $tpops1[$i];
                        $devJ = abs($binPops[$j] - $tpops1[$j]) / $tpops1[$j];
                        if ($devI < $currentMaxDev && $devJ < $currentMaxDev) continue;

                        // Compute new maximum if this swap were applied — O(k)
                        $newMaxDev = 0.0;
                        foreach ($binPops as $bi => $bp) {
                            $newPop = $bp;
                            if ($bi === $i) $newPop -= $jPop;
                            if ($bi === $j) $newPop += $jPop;
                            $d = abs($newPop - $tpops1[$bi]) / $tpops1[$bi];
                            if ($d > $newMaxDev) $newMaxDev = $d;
                        }
                        $improvement = $currentMaxDev - $newMaxDev;
                        if ($improvement <= $bestImprovement) continue; // not the global best yet

                        // Contiguity guard — only run BFS for genuinely better candidates
                        $remainingI = array_values(array_filter($bins[$i], fn($x) => $x !== $jid));
                        if (count($remainingI) >= 2) {
                            $remSet = array_flip($remainingI);
                            $vis    = [$remainingI[0] => true];
                            $bfsQ   = [$remainingI[0]];
                            $bfsQh  = 0;
                            while (isset($bfsQ[$bfsQh])) {
                                $cur = $bfsQ[$bfsQh++];
                                foreach ($adj[$cur] ?? [] as $nb) {
                                    if (!isset($remSet[$nb]) || isset($vis[$nb])) continue;
                                    $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                                    $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                                    if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                                    $vis[$nb] = true;
                                    $bfsQ[]   = $nb;
                                }
                            }
                            if (count($vis) < count($remainingI)) continue;
                        }

                        $bestImprovement  = $improvement;
                        $bestBI = $i; $bestBJ = $j; $bestBJid = $jid;
                        $bestBRemainingI  = $remainingI;
                        $bestBJPop = $jPop; $bestBJFrac = $jFrac;
                    }
                }
            }

            $swapMade = false;
            if ($bestBI >= 0) {
                $bx = $centroids[$bestBJid]['x'] ?? 0.0;
                $by = $centroids[$bestBJid]['y'] ?? 0.0;
                $bins[$bestBJ][]     = $bestBJid;
                $binPops[$bestBJ]   += $bestBJPop;
                $binFracs[$bestBJ]  += $bestBJFrac;
                $binSx[$bestBJ]     += $bestBJPop * $bx;
                $binSy[$bestBJ]     += $bestBJPop * $by;
                $binSx2[$bestBJ]    += $bestBJPop * $bx * $bx;
                $binSy2[$bestBJ]    += $bestBJPop * $by * $by;
                $bins[$bestBI]       = $bestBRemainingI;
                $binPops[$bestBI]   -= $bestBJPop;
                $binFracs[$bestBI]  -= $bestBJFrac;
                $binSx[$bestBI]     -= $bestBJPop * $bx;
                $binSy[$bestBI]     -= $bestBJPop * $by;
                $binSx2[$bestBI]    -= $bestBJPop * $bx * $bx;
                $binSy2[$bestBI]    -= $bestBJPop * $by * $by;
                $assigned[$bestBJid] = $bestBJ;
                $swapMade = true;
            }
            $swapIter++;
        } while ($swapMade && $swapIter < $swapMax);

        // --- Compactness refinement pass ---
        // After population balance converges, reshape bins toward compact forms by moving
        // border jids that reduce the sum of per-bin radius-of-gyration² (Rg²) across the
        // two affected bins, subject to:
        //   (a) constitutional floor/ceiling (≥5.0 frac donor; <9.5 frac receiver),
        //   (b) neither bin's population deviation worsens by more than $compactTol %pts,
        //   (c) donor bin remains contiguous after the move.
        // Uses the O(1) per-bin Sx/Sy/Sx2/Sy2 statistics maintained above.
        // Rg² formula: (Sx2+Sy2)/M − Sx²/M² − Sy²/M²   (in geographic degree² units)
        $compactTol  = 0.025; // absolute cap (2.5%) — leaves margin for post-compact minimax pass to reach sub-2%
        $compactIter = 0;
        $compactMax  = min(count($jids) * 2, 300);   // bounded for São Paulo-class scopes (637 children)
        do {
            // Integer targets for the deviation caps below (dynamic retargeting).
            $targetsC = $useIntTargets
                ? $this->optimalIntegerTargets($binPops, $quotaPop, $compBudget, $intFloor, $intCeiling)
                : null;

            $bestCGain = 0.0;
            $bestCI = -1; $bestCJ = -1;
            $bestCJid = null; $bestCRemainingI = null;
            $bestCJPop = 0.0; $bestCJFrac = 0.0;

            for ($i = 0; $i < $k; $i++) {
                if (count($bins[$i]) <= 1) continue;

                $iM  = $binPops[$i];
                $iRg = $iM > 0
                    ? ($binSx2[$i] + $binSy2[$i]) / $iM
                      - ($binSx[$i] * $binSx[$i] + $binSy[$i] * $binSy[$i]) / ($iM * $iM)
                    : 0.0;

                foreach ($bins[$i] as $jid) {
                    $jFrac = (float) $childById[$jid]->fractional_seats;
                    if ($binFracs[$i] - $jFrac < $floorBoundary) continue;

                    $jPop = (float) $childById[$jid]->population;
                    $jx   = $centroids[$jid]['x'] ?? 0.0;
                    $jy   = $centroids[$jid]['y'] ?? 0.0;

                    // Absolute deviation cap for donor bin i after removal.
                    // Using an absolute cap (not a per-swap delta) prevents successive compactness
                    // swaps from accumulating large deviations in a single bin.
                    $newIM = $iM - $jPop;
                    if ($newIM <= 0) continue;
                    $tpopCI = $targetsC !== null ? max($targetsC[$i] * $quotaPop, 1.0) : max($targetPop, 1.0);
                    $devIAfter = abs($newIM - $tpopCI) / $tpopCI;
                    if ($devIAfter > $compactTol) continue;

                    // Incremental Rg² for bin i after removing jid (O(1) via statistics)
                    $nISx  = $binSx[$i]  - $jPop * $jx;
                    $nISy  = $binSy[$i]  - $jPop * $jy;
                    $nISx2 = $binSx2[$i] - $jPop * $jx * $jx;
                    $nISy2 = $binSy2[$i] - $jPop * $jy * $jy;
                    $nIRg  = ($nISx2 + $nISy2) / $newIM
                           - ($nISx * $nISx + $nISy * $nISy) / ($newIM * $newIM);

                    $adjBins = [];
                    foreach ($adj[$jid] ?? [] as $nb) {
                        if (isset($assigned[$nb]) && $assigned[$nb] !== $i) {
                            $adjBins[$assigned[$nb]] = true;
                        }
                    }
                    if (empty($adjBins)) continue;

                    foreach (array_keys($adjBins) as $j) {
                        if ($binFracs[$j] + $jFrac >= $giantThreshold) continue;

                        $jM  = $binPops[$j];
                        $jRg = $jM > 0
                            ? ($binSx2[$j] + $binSy2[$j]) / $jM
                              - ($binSx[$j] * $binSx[$j] + $binSy[$j] * $binSy[$j]) / ($jM * $jM)
                            : 0.0;

                        // Absolute deviation cap for receiver bin j after addition.
                        $newJM = $jM + $jPop;
                        $tpopCJ = $targetsC !== null ? max($targetsC[$j] * $quotaPop, 1.0) : max($targetPop, 1.0);
                        $devJAfter = abs($newJM - $tpopCJ) / $tpopCJ;
                        if ($devJAfter > $compactTol) continue;

                        // Incremental Rg² for bin j after adding jid (O(1))
                        $nJSx  = $binSx[$j]  + $jPop * $jx;
                        $nJSy  = $binSy[$j]  + $jPop * $jy;
                        $nJSx2 = $binSx2[$j] + $jPop * $jx * $jx;
                        $nJSy2 = $binSy2[$j] + $jPop * $jy * $jy;
                        $nJRg  = ($nJSx2 + $nJSy2) / $newJM
                               - ($nJSx * $nJSx + $nJSy * $nJSy) / ($newJM * $newJM);

                        $cGain = ($iRg + $jRg) - ($nIRg + $nJRg); // positive = more compact
                        if ($cGain <= $bestCGain) continue;

                        // Contiguity guard for donor bin i
                        $remainingI = array_values(array_filter($bins[$i], fn($x) => $x !== $jid));
                        if (count($remainingI) >= 2) {
                            $remSet = array_flip($remainingI);
                            $vis    = [$remainingI[0] => true];
                            $bfsQ   = [$remainingI[0]];
                            $bfsQh  = 0;
                            while (isset($bfsQ[$bfsQh])) {
                                $cur = $bfsQ[$bfsQh++];
                                foreach ($adj[$cur] ?? [] as $nb) {
                                    if (!isset($remSet[$nb]) || isset($vis[$nb])) continue;
                                    $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                                    $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                                    if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                                    $vis[$nb] = true; $bfsQ[] = $nb;
                                }
                            }
                            if (count($vis) < count($remainingI)) continue;
                        }

                        $bestCGain = $cGain;
                        $bestCI = $i; $bestCJ = $j; $bestCJid = $jid;
                        $bestCRemainingI = $remainingI;
                        $bestCJPop = $jPop; $bestCJFrac = $jFrac;
                    }
                }
            }

            // Pairwise exchange scan (c∈i ↔ d∈j): reshapes at near-constant population.
            // Single moves cannot compact coarse-grained scopes — when each child is a
            // double-digit share of its bin's target, ANY single move breaches the
            // deviation cap (the São Paulo snake class). An exchange moves ~equal
            // population both ways, so it passes the caps and can straighten shapes.
            // Guards: same frac window, same deviation caps (vs integer targets), and
            // BOTH bins must remain contiguous after the exchange.
            $bestX = null;
            for ($i = 0; $i < $k; $i++) {
                if (count($bins[$i]) <= 1) continue;
                $iM = $binPops[$i];
                if ($iM <= 0) continue;
                $iRg = ($binSx2[$i] + $binSy2[$i]) / $iM
                     - ($binSx[$i] * $binSx[$i] + $binSy[$i] * $binSy[$i]) / ($iM * $iM);
                for ($j = $i + 1; $j < $k; $j++) {
                    if (count($bins[$j]) <= 1) continue;
                    $jM = $binPops[$j];
                    if ($jM <= 0) continue;
                    $jRg = ($binSx2[$j] + $binSy2[$j]) / $jM
                         - ($binSx[$j] * $binSx[$j] + $binSy[$j] * $binSy[$j]) / ($jM * $jM);

                    // Border cells only: c must touch bin j, d must touch bin i.
                    $iBorder = [];
                    foreach ($bins[$i] as $bc) {
                        foreach ($adj[$bc] ?? [] as $nb) {
                            if (($assigned[$nb] ?? -1) === $j) { $iBorder[] = $bc; break; }
                        }
                    }
                    $jBorder = [];
                    foreach ($bins[$j] as $bd) {
                        foreach ($adj[$bd] ?? [] as $nb) {
                            if (($assigned[$nb] ?? -1) === $i) { $jBorder[] = $bd; break; }
                        }
                    }
                    if (empty($iBorder) || empty($jBorder)) continue;
                    // Bound the pair scan for fine-grained scopes (São Paulo: 637
                    // children → borders in the hundreds; 64×64 is plenty).
                    $iBorder = array_slice($iBorder, 0, 64);
                    $jBorder = array_slice($jBorder, 0, 64);

                    $tpopXI = $targetsC !== null ? max($targetsC[$i] * $quotaPop, 1.0) : max($targetPop, 1.0);
                    $tpopXJ = $targetsC !== null ? max($targetsC[$j] * $quotaPop, 1.0) : max($targetPop, 1.0);

                    foreach ($iBorder as $cJid) {
                        $cPop  = (float) $childById[$cJid]->population;
                        $cFrac = (float) $childById[$cJid]->fractional_seats;
                        $cx = $centroids[$cJid]['x'] ?? 0.0;
                        $cy = $centroids[$cJid]['y'] ?? 0.0;
                        foreach ($jBorder as $dJid) {
                            $dPop  = (float) $childById[$dJid]->population;
                            $dFrac = (float) $childById[$dJid]->fractional_seats;

                            $newFracI = $binFracs[$i] - $cFrac + $dFrac;
                            $newFracJ = $binFracs[$j] - $dFrac + $cFrac;
                            if ($newFracI < $floorBoundary || $newFracI >= $giantThreshold) continue;
                            if ($newFracJ < $floorBoundary || $newFracJ >= $giantThreshold) continue;

                            $newIM = $iM - $cPop + $dPop;
                            $newJM = $jM - $dPop + $cPop;
                            if ($newIM <= 0 || $newJM <= 0) continue;
                            if (abs($newIM - $tpopXI) / $tpopXI > $compactTol) continue;
                            if (abs($newJM - $tpopXJ) / $tpopXJ > $compactTol) continue;

                            $dcx = $centroids[$dJid]['x'] ?? 0.0;
                            $dcy = $centroids[$dJid]['y'] ?? 0.0;

                            $nISx  = $binSx[$i]  - $cPop * $cx       + $dPop * $dcx;
                            $nISy  = $binSy[$i]  - $cPop * $cy       + $dPop * $dcy;
                            $nISx2 = $binSx2[$i] - $cPop * $cx * $cx + $dPop * $dcx * $dcx;
                            $nISy2 = $binSy2[$i] - $cPop * $cy * $cy + $dPop * $dcy * $dcy;
                            $nIRg  = ($nISx2 + $nISy2) / $newIM
                                   - ($nISx * $nISx + $nISy * $nISy) / ($newIM * $newIM);

                            $nJSx  = $binSx[$j]  + $cPop * $cx       - $dPop * $dcx;
                            $nJSy  = $binSy[$j]  + $cPop * $cy       - $dPop * $dcy;
                            $nJSx2 = $binSx2[$j] + $cPop * $cx * $cx - $dPop * $dcx * $dcx;
                            $nJSy2 = $binSy2[$j] + $cPop * $cy * $cy - $dPop * $dcy * $dcy;
                            $nJRg  = ($nJSx2 + $nJSy2) / $newJM
                                   - ($nJSx * $nJSx + $nJSy * $nJSy) / ($newJM * $newJM);

                            $xGain = ($iRg + $jRg) - ($nIRg + $nJRg);
                            if ($xGain <= $bestCGain || ($bestX !== null && $xGain <= $bestX['gain'])) continue;

                            // Contiguity guard: BOTH bins must stay connected post-exchange.
                            $setI   = array_values(array_filter($bins[$i], fn($x) => $x !== $cJid));
                            $setI[] = $dJid;
                            $setJ   = array_values(array_filter($bins[$j], fn($x) => $x !== $dJid));
                            $setJ[] = $cJid;
                            if (!$this->connectedSet($setI, $adj, $centroids, $maxEdgeDistSq)) continue;
                            if (!$this->connectedSet($setJ, $adj, $centroids, $maxEdgeDistSq)) continue;

                            $bestX = ['gain' => $xGain, 'i' => $i, 'j' => $j, 'c' => $cJid, 'd' => $dJid];
                        }
                    }
                }
            }

            $compactSwapMade = false;
            if ($bestX !== null && $bestX['gain'] > $bestCGain) {
                // Apply the exchange: c leaves i for j, d leaves j for i.
                foreach ([[$bestX['c'], $bestX['i'], $bestX['j']], [$bestX['d'], $bestX['j'], $bestX['i']]] as [$mJid, $from, $to]) {
                    $mPop  = (float) $childById[$mJid]->population;
                    $mFrac = (float) $childById[$mJid]->fractional_seats;
                    $mx = $centroids[$mJid]['x'] ?? 0.0;
                    $my = $centroids[$mJid]['y'] ?? 0.0;
                    $bins[$from]      = array_values(array_filter($bins[$from], fn($x) => $x !== $mJid));
                    $bins[$to][]      = $mJid;
                    $binPops[$from]  -= $mPop;            $binPops[$to]  += $mPop;
                    $binFracs[$from] -= $mFrac;           $binFracs[$to] += $mFrac;
                    $binSx[$from]  -= $mPop * $mx;        $binSx[$to]  += $mPop * $mx;
                    $binSy[$from]  -= $mPop * $my;        $binSy[$to]  += $mPop * $my;
                    $binSx2[$from] -= $mPop * $mx * $mx;  $binSx2[$to] += $mPop * $mx * $mx;
                    $binSy2[$from] -= $mPop * $my * $my;  $binSy2[$to] += $mPop * $my * $my;
                    $assigned[$mJid] = $to;
                }
                $compactSwapMade = true;
            } elseif ($bestCI >= 0) {
                $cx = $centroids[$bestCJid]['x'] ?? 0.0;
                $cy = $centroids[$bestCJid]['y'] ?? 0.0;
                $bins[$bestCJ][]     = $bestCJid;
                $binPops[$bestCJ]   += $bestCJPop;
                $binFracs[$bestCJ]  += $bestCJFrac;
                $binSx[$bestCJ]     += $bestCJPop * $cx;
                $binSy[$bestCJ]     += $bestCJPop * $cy;
                $binSx2[$bestCJ]    += $bestCJPop * $cx * $cx;
                $binSy2[$bestCJ]    += $bestCJPop * $cy * $cy;
                $bins[$bestCI]       = $bestCRemainingI;
                $binPops[$bestCI]   -= $bestCJPop;
                $binFracs[$bestCI]  -= $bestCJFrac;
                $binSx[$bestCI]     -= $bestCJPop * $cx;
                $binSy[$bestCI]     -= $bestCJPop * $cy;
                $binSx2[$bestCI]    -= $bestCJPop * $cx * $cx;
                $binSy2[$bestCI]    -= $bestCJPop * $cy * $cy;
                $assigned[$bestCJid] = $bestCJ;
                $compactSwapMade = true;
            }
            $compactIter++;
        } while ($compactSwapMade && $compactIter < $compactMax);

        // --- Border smoothing pass (round-3: Yunnan's interdigitated borders) ---
        // Rg² barely moves when adjacent border cells swap sides, so the passes
        // above converge with jagged, interlocking district lines on fine-grained
        // scopes. Cut edges — adjacency edges whose endpoints sit in different
        // bins, a discrete perimeter — see exactly that. Accept border single
        // moves that strictly REDUCE cut edges under the compact pass's guards
        // (dev caps vs integer targets, frac window, donor contiguity) plus an
        // Rg² non-worsening tolerance (2%), so smoothing never re-stretches a
        // district the compact pass just tightened.
        $degIn = function (string $jid, array $set) use ($adj, $centroids, $maxEdgeDistSq): int {
            $flip = array_flip($set);
            $n = 0;
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($flip[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                $n++;
            }
            return $n;
        };
        $smoothIter = 0;
        $smoothMax  = min(count($jids), 200);
        do {
            $targetsS = $useIntTargets
                ? $this->optimalIntegerTargets($binPops, $quotaPop, $compBudget, $intFloor, $intCeiling)
                : null;

            $bestSGain = 0;
            $bestS     = null;
            for ($i = 0; $i < $k; $i++) {
                if (count($bins[$i]) <= 1) continue;
                $iM = $binPops[$i];
                if ($iM <= 0) continue;
                $iRg = ($binSx2[$i] + $binSy2[$i]) / $iM
                     - ($binSx[$i] * $binSx[$i] + $binSy[$i] * $binSy[$i]) / ($iM * $iM);
                for ($j = 0; $j < $k; $j++) {
                    if ($j === $i || $binPops[$j] <= 0) continue;

                    $iBorder = [];
                    foreach ($bins[$i] as $bc) {
                        foreach ($adj[$bc] ?? [] as $nb) {
                            if (($assigned[$nb] ?? -1) === $j) { $iBorder[] = $bc; break; }
                        }
                    }
                    if (empty($iBorder)) continue;
                    $iBorder = array_slice($iBorder, 0, 64);

                    $tpopSI = $targetsS !== null ? max($targetsS[$i] * $quotaPop, 1.0) : max($targetPop, 1.0);
                    $tpopSJ = $targetsS !== null ? max($targetsS[$j] * $quotaPop, 1.0) : max($targetPop, 1.0);

                    $jM  = $binPops[$j];
                    $jRg = ($binSx2[$j] + $binSy2[$j]) / $jM
                         - ($binSx[$j] * $binSx[$j] + $binSy[$j] * $binSy[$j]) / ($jM * $jM);

                    foreach ($iBorder as $cJid) {
                        // Cut-edge gain: c's cross-edges to j become internal, its
                        // internal edges in i become cross.
                        $sGain = $degIn($cJid, $bins[$j]) - $degIn($cJid, $bins[$i]);
                        if ($sGain <= $bestSGain) continue;

                        $cPop  = (float) $childById[$cJid]->population;
                        $cFrac = (float) $childById[$cJid]->fractional_seats;
                        if ($binFracs[$i] - $cFrac < $floorBoundary) continue;
                        if ($binFracs[$j] + $cFrac >= $giantThreshold) continue;
                        $newIM = $iM - $cPop;
                        $newJM = $jM + $cPop;
                        if ($newIM <= 0) continue;
                        if (abs($newIM - $tpopSI) / $tpopSI > $compactTol) continue;
                        if (abs($newJM - $tpopSJ) / $tpopSJ > $compactTol) continue;

                        $cx = $centroids[$cJid]['x'] ?? 0.0;
                        $cy = $centroids[$cJid]['y'] ?? 0.0;
                        $nISx  = $binSx[$i]  - $cPop * $cx;
                        $nISy  = $binSy[$i]  - $cPop * $cy;
                        $nISx2 = $binSx2[$i] - $cPop * $cx * $cx;
                        $nISy2 = $binSy2[$i] - $cPop * $cy * $cy;
                        $nIRg  = ($nISx2 + $nISy2) / $newIM
                               - ($nISx * $nISx + $nISy * $nISy) / ($newIM * $newIM);
                        $nJSx  = $binSx[$j]  + $cPop * $cx;
                        $nJSy  = $binSy[$j]  + $cPop * $cy;
                        $nJSx2 = $binSx2[$j] + $cPop * $cx * $cx;
                        $nJSy2 = $binSy2[$j] + $cPop * $cy * $cy;
                        $nJRg  = ($nJSx2 + $nJSy2) / $newJM
                               - ($nJSx * $nJSx + $nJSy * $nJSy) / ($newJM * $newJM);
                        if (($nIRg + $nJRg) > ($iRg + $jRg) * 1.02 + 1e-12) continue;

                        $remainingI = array_values(array_filter($bins[$i], fn($x) => $x !== $cJid));
                        if (!$this->connectedSet($remainingI, $adj, $centroids, $maxEdgeDistSq)) continue;

                        $bestSGain = $sGain;
                        $bestS     = ['c' => $cJid, 'i' => $i, 'j' => $j, 'remI' => $remainingI,
                                      'pop' => $cPop, 'frac' => $cFrac, 'x' => $cx, 'y' => $cy];
                    }
                }
            }

            $smoothMade = false;
            if ($bestS !== null) {
                $si = $bestS['i']; $sj = $bestS['j'];
                $bins[$sj][]    = $bestS['c'];
                $binPops[$sj]  += $bestS['pop'];
                $binFracs[$sj] += $bestS['frac'];
                $binSx[$sj]    += $bestS['pop'] * $bestS['x'];
                $binSy[$sj]    += $bestS['pop'] * $bestS['y'];
                $binSx2[$sj]   += $bestS['pop'] * $bestS['x'] * $bestS['x'];
                $binSy2[$sj]   += $bestS['pop'] * $bestS['y'] * $bestS['y'];
                $bins[$si]      = $bestS['remI'];
                $binPops[$si]  -= $bestS['pop'];
                $binFracs[$si] -= $bestS['frac'];
                $binSx[$si]    -= $bestS['pop'] * $bestS['x'];
                $binSy[$si]    -= $bestS['pop'] * $bestS['y'];
                $binSx2[$si]   -= $bestS['pop'] * $bestS['x'] * $bestS['x'];
                $binSy2[$si]   -= $bestS['pop'] * $bestS['y'] * $bestS['y'];
                $assigned[$bestS['c']] = $sj;
                $smoothMade = true;
            }
            $smoothIter++;
        } while ($smoothMade && $smoothIter < $smoothMax);

        // --- Post-compact balance pass (minimax) ---
        // Re-optimises population equality after the compactness reshaping phase.
        // Uses the same minimax (Chebyshev) objective as the initial balance pass:
        // minimises max|dev| rather than sum|dev|, directly targeting sub-2% per district.
        // The $binSx/Sy/Sx2/Sy2 statistics are already up-to-date from the compact phase.
        $swapIter2 = 0;
        $swapMax2  = count($jids) * 2;
        do {
            // Dynamic integer retargeting — same treatment as the first balance pass.
            $targets2 = $useIntTargets
                ? $this->optimalIntegerTargets($binPops, $quotaPop, $compBudget, $intFloor, $intCeiling)
                : null;
            $tpops2 = [];
            for ($ti = 0; $ti < $k; $ti++) {
                $tpops2[$ti] = $targets2 !== null ? max($targets2[$ti] * $quotaPop, 1.0) : max($targetPop, 1.0);
            }

            // Precompute current maximum deviation (normalized per-bin) — once per iteration, O(k)
            $currentMaxDev2 = 0.0;
            foreach ($binPops as $bi => $bp) {
                $d = abs($bp - $tpops2[$bi]) / $tpops2[$bi];
                if ($d > $currentMaxDev2) $currentMaxDev2 = $d;
            }

            $bestImprovement2  = 0.0;
            $bestBI2 = -1; $bestBJ2 = -1;
            $bestBJid2 = null; $bestBRemainingI2 = null;
            $bestBJPop2 = 0.0; $bestBJFrac2 = 0.0;

            for ($i = 0; $i < $k; $i++) {
                if (empty($bins[$i])) continue;
                foreach ($bins[$i] as $jid) {
                    $jFrac = (float) $childById[$jid]->fractional_seats;
                    if ($binFracs[$i] - $jFrac < $floorBoundary) continue;

                    $adjBins = [];
                    foreach ($adj[$jid] ?? [] as $nb) {
                        if (isset($assigned[$nb]) && $assigned[$nb] !== $i) {
                            $adjBins[$assigned[$nb]] = true;
                        }
                    }
                    if (empty($adjBins)) continue;

                    $jPop = (float) $childById[$jid]->population;
                    foreach (array_keys($adjBins) as $j) {
                        if ($binFracs[$j] + $jFrac >= $giantThreshold) continue;

                        // Fast skip: neither bin involved = cannot reduce the max
                        $devI2 = abs($binPops[$i] - $tpops2[$i]) / $tpops2[$i];
                        $devJ2 = abs($binPops[$j] - $tpops2[$j]) / $tpops2[$j];
                        if ($devI2 < $currentMaxDev2 && $devJ2 < $currentMaxDev2) continue;

                        // Compute new maximum — O(k)
                        $newMaxDev2 = 0.0;
                        foreach ($binPops as $bi2 => $bp2) {
                            $newPop2 = $bp2;
                            if ($bi2 === $i) $newPop2 -= $jPop;
                            if ($bi2 === $j) $newPop2 += $jPop;
                            $d2 = abs($newPop2 - $tpops2[$bi2]) / $tpops2[$bi2];
                            if ($d2 > $newMaxDev2) $newMaxDev2 = $d2;
                        }
                        $improvement = $currentMaxDev2 - $newMaxDev2;
                        if ($improvement <= $bestImprovement2) continue;

                        // Contiguity guard — only run BFS for genuinely better candidates
                        $remainingI = array_values(array_filter($bins[$i], fn($x) => $x !== $jid));
                        if (count($remainingI) >= 2) {
                            $remSet = array_flip($remainingI);
                            $vis    = [$remainingI[0] => true];
                            $bfsQ   = [$remainingI[0]];
                            $bfsQh  = 0;
                            while (isset($bfsQ[$bfsQh])) {
                                $cur = $bfsQ[$bfsQh++];
                                foreach ($adj[$cur] ?? [] as $nb) {
                                    if (!isset($remSet[$nb]) || isset($vis[$nb])) continue;
                                    $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                                    $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                                    if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                                    $vis[$nb] = true;
                                    $bfsQ[]   = $nb;
                                }
                            }
                            if (count($vis) < count($remainingI)) continue;
                        }

                        $bestImprovement2 = $improvement;
                        $bestBI2 = $i; $bestBJ2 = $j; $bestBJid2 = $jid;
                        $bestBRemainingI2 = $remainingI;
                        $bestBJPop2 = $jPop; $bestBJFrac2 = $jFrac;
                    }
                }
            }

            $swapMade2 = false;
            if ($bestBI2 >= 0) {
                $bx = $centroids[$bestBJid2]['x'] ?? 0.0;
                $by = $centroids[$bestBJid2]['y'] ?? 0.0;
                $bins[$bestBJ2][]     = $bestBJid2;
                $binPops[$bestBJ2]   += $bestBJPop2;
                $binFracs[$bestBJ2]  += $bestBJFrac2;
                $binSx[$bestBJ2]     += $bestBJPop2 * $bx;
                $binSy[$bestBJ2]     += $bestBJPop2 * $by;
                $binSx2[$bestBJ2]    += $bestBJPop2 * $bx * $bx;
                $binSy2[$bestBJ2]    += $bestBJPop2 * $by * $by;
                $bins[$bestBI2]       = $bestBRemainingI2;
                $binPops[$bestBI2]   -= $bestBJPop2;
                $binFracs[$bestBI2]  -= $bestBJFrac2;
                $binSx[$bestBI2]     -= $bestBJPop2 * $bx;
                $binSy[$bestBI2]     -= $bestBJPop2 * $by;
                $binSx2[$bestBI2]    -= $bestBJPop2 * $bx * $bx;
                $binSy2[$bestBI2]    -= $bestBJPop2 * $by * $by;
                $assigned[$bestBJid2] = $bestBJ2;
                $swapMade2 = true;
            }
            $swapIter2++;
        } while ($swapMade2 && $swapIter2 < $swapMax2);

        // --- Post-swap full contiguity validation ---
        // Even with the per-swap BFS guard, a false-positive adjacency edge can trick
        // the guard into allowing a bridge-removal swap.  After ALL swaps settle, run
        // a second distance-filtered BFS over every bin.  If ANY bin fails the check,
        // revert the entire swap phase — the clean BFS layout is always contiguous.
        $swapValid = true;
        foreach ($bins as $checkBin) {
            if (count($checkBin) <= 1) continue;
            $cs = array_flip($checkBin);
            $cv = [$checkBin[0] => true];
            $cq = [$checkBin[0]];
            $cqh = 0;
            while (isset($cq[$cqh])) {
                $cur = $cq[$cqh++];
                foreach ($adj[$cur] ?? [] as $nb) {
                    if (!isset($cs[$nb]) || isset($cv[$nb])) continue;
                    $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                    $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                    if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                    $cv[$nb] = true;
                    $cq[]    = $nb;
                }
            }
            if (count($cv) < count($checkBin)) { $swapValid = false; break; }
        }
        if (!$swapValid) {
            // Revert bins and fracs; rebuild assigned map so post-repair uses correct data
            $bins     = $preSwapBins;
            $binFracs = $preSwapFracs;
            $assigned = [];
            foreach ($bins as $bi => $binJids) {
                foreach ($binJids as $bj) {
                    $assigned[$bj] = $bi;
                }
            }
        }

        // --- Cut-length descent (Good Maps retune, 2026-08-23) ---
        // scoreRank ranks real cut LENGTH (the round-10 stringiness currency)
        // but no pass above optimizes it: the compact exchanges climb Rg² and
        // the smoothing pass counts discrete cut EDGES. The Ohio specimen sat
        // one 2-for-1 exchange from the standard's cut (7.59 vs 8.94) with no
        // pass able to reach it. Descend the summed border length between bins
        // directly — border single moves, 1:1 exchanges, and 2:1 exchanges —
        // each accepted only on a strict cut-length decrease under the same
        // guards as the passes above (frac window, dev caps vs integer
        // targets, affected bins stay connected, no bin emptied). Same
        // borderLen the scorer sums, so the descent moves the ranked number
        // itself. Deterministic: stable scan order, strict improvement,
        // best-candidate-per-iteration. Empty borderLen (reflection-driven
        // tests) → the pass is inert.
        if (!empty($this->borderLen) && $k > 1) {
            $blOf = function (string $a, string $b): float {
                return $this->borderLen[$a . '|' . $b] ?? $this->borderLen[$b . '|' . $a] ?? 0.0;
            };
            // Δ cut length for reassigning $moves (jid => newBin): only edges
            // incident to a moved member can flip; count each pair once.
            $cutDelta = function (array $moves) use (&$assigned, $adj, $blOf): float {
                $delta = 0.0;
                $seenPair = [];
                foreach ($moves as $jid => $to) {
                    foreach ($adj[$jid] ?? [] as $nb) {
                        if (!isset($assigned[$nb])) continue;
                        $pk = strcmp((string) $jid, (string) $nb) < 0 ? $jid . '|' . $nb : $nb . '|' . $jid;
                        if (isset($seenPair[$pk])) continue;
                        $seenPair[$pk] = true;
                        $len = $blOf((string) $jid, (string) $nb);
                        if ($len <= 0.0) continue;
                        $oldCut = $assigned[$jid] !== $assigned[$nb];
                        $newCut = $to !== ($moves[$nb] ?? $assigned[$nb]);
                        if ($oldCut !== $newCut) $delta += $newCut ? $len : -$len;
                    }
                }
                return $delta;
            };
            // Full validity check for a candidate move set; returns false when
            // any guard fails. Bounded: at most 3 moved members per candidate.
            // No Rg² guard here (tried in iter-4, REVERTED): it cost Ohio's
            // better-than-standard cut (.890 → .824) while its justification —
            // the Pennsylvania hull regression — turned out to predate the
            // descent entirely. Cut length is the ranked currency; the
            // comparator, not this pass, arbitrates cut against Rg².
            $movesValid = function (array $moves, array $tpops) use (
                &$bins, &$binPops, &$binFracs, &$assigned, $childById, $adj, $centroids,
                $maxEdgeDistSq, $compactTol, $floorBoundary, $giantThreshold
            ): bool {
                $dPop = []; $dFrac = []; $affected = [];
                foreach ($moves as $jid => $to) {
                    $from = $assigned[$jid];
                    $p = (float) $childById[$jid]->population;
                    $f = (float) $childById[$jid]->fractional_seats;
                    $dPop[$from] = ($dPop[$from] ?? 0.0) - $p; $dPop[$to] = ($dPop[$to] ?? 0.0) + $p;
                    $dFrac[$from] = ($dFrac[$from] ?? 0.0) - $f; $dFrac[$to] = ($dFrac[$to] ?? 0.0) + $f;
                    $affected[$from] = true; $affected[$to] = true;
                }
                foreach (array_keys($affected) as $b) {
                    $newFrac = $binFracs[$b] + ($dFrac[$b] ?? 0.0);
                    if ($newFrac < $floorBoundary || $newFrac >= $giantThreshold) return false;
                    $newPop = $binPops[$b] + ($dPop[$b] ?? 0.0);
                    if ($newPop <= 0) return false;
                    if (abs($newPop - $tpops[$b]) / $tpops[$b] > $compactTol) return false;
                }
                foreach (array_keys($affected) as $b) {
                    $set = [];
                    foreach ($bins[$b] as $m) { if (!isset($moves[$m])) $set[] = $m; }
                    foreach ($moves as $jid => $to) { if ($to === $b) $set[] = $jid; }
                    if (empty($set)) return false;
                    if (!$this->connectedSet($set, $adj, $centroids, $maxEdgeDistSq)) return false;
                }
                return true;
            };

            $tpopsNow = function () use (&$binPops, $useIntTargets, $quotaPop, $compBudget, $intFloor, $intCeiling, $targetPop, $k): array {
                $targetsL = $useIntTargets
                    ? $this->optimalIntegerTargets($binPops, $quotaPop, $compBudget, $intFloor, $intCeiling)
                    : null;
                $tpopsL = [];
                for ($ti = 0; $ti < $k; $ti++) {
                    $tpopsL[$ti] = $targetsL !== null ? max($targetsL[$ti] * $quotaPop, 1.0) : max($targetPop, 1.0);
                }
                return $tpopsL;
            };
            $applyMoves = function (array $moves) use (
                &$bins, &$binPops, &$binFracs, &$binSx, &$binSy, &$binSx2, &$binSy2,
                &$assigned, $childById, $centroids
            ): void {
                foreach ($moves as $mJid => $to) {
                    $from = $assigned[$mJid];
                    $mPop  = (float) $childById[$mJid]->population;
                    $mFrac = (float) $childById[$mJid]->fractional_seats;
                    $mx = $centroids[$mJid]['x'] ?? 0.0;
                    $my = $centroids[$mJid]['y'] ?? 0.0;
                    $bins[$from]      = array_values(array_filter($bins[$from], fn($x) => $x !== $mJid));
                    $bins[$to][]      = $mJid;
                    $binPops[$from]  -= $mPop;            $binPops[$to]  += $mPop;
                    $binFracs[$from] -= $mFrac;           $binFracs[$to] += $mFrac;
                    $binSx[$from]  -= $mPop * $mx;        $binSx[$to]  += $mPop * $mx;
                    $binSy[$from]  -= $mPop * $my;        $binSy[$to]  += $mPop * $my;
                    $binSx2[$from] -= $mPop * $mx * $mx;  $binSx2[$to] += $mPop * $mx * $mx;
                    $binSy2[$from] -= $mPop * $my * $my;  $binSy2[$to] += $mPop * $my * $my;
                    $assigned[$mJid] = $to;
                }
            };
            // One scan over the move vocabulary; $bigTier=false → border
            // singles + 1:1 exchanges, true → 2:0 chains + 2:1 exchanges.
            $scanMoves = function (bool $bigTier, array $tpopsL) use (
                &$bins, &$binPops, &$assigned, $adj, $cutDelta, $movesValid, $k
            ): ?array {
                $bestDelta = -1e-12;
                $bestMoves = null;
                for ($i = 0; $i < $k; $i++) {
                    if (count($bins[$i]) <= 1) continue;
                    for ($j = 0; $j < $k; $j++) {
                        if ($j === $i || $binPops[$j] <= 0) continue;
                        $iBorder = [];
                        foreach ($bins[$i] as $bc) {
                            foreach ($adj[$bc] ?? [] as $nb) {
                                if (($assigned[$nb] ?? -1) === $j) { $iBorder[] = $bc; break; }
                            }
                        }
                        if (empty($iBorder)) continue;
                        $iBorder = array_slice($iBorder, 0, 48);

                        if (!$bigTier) {
                            // Border single moves i → j.
                            foreach ($iBorder as $c) {
                                $moves = [$c => $j];
                                $d = $cutDelta($moves);
                                if ($d >= $bestDelta) continue;
                                if (!$movesValid($moves, $tpopsL)) continue;
                                $bestDelta = $d; $bestMoves = $moves;
                            }
                        } else {
                            // 2:0 chain moves i → j: an adjacent border pair
                            // leaves together — crosses basins no single move
                            // or exchange spans.
                            foreach (array_slice($iBorder, 0, 24) as $c1) {
                                $mates20 = 0;
                                foreach ($adj[$c1] ?? [] as $c2) {
                                    if (($assigned[$c2] ?? -1) !== $i || $c2 === $c1) continue;
                                    if (++$mates20 > 8) break;
                                    $moves = [$c1 => $j, $c2 => $j];
                                    $d = $cutDelta($moves);
                                    if ($d >= $bestDelta) continue;
                                    if (!$movesValid($moves, $tpopsL)) continue;
                                    $bestDelta = $d; $bestMoves = $moves;
                                }
                            }
                        }

                        if ($j < $i) continue; // exchanges are symmetric — scan each pair once
                        $jBorder = [];
                        foreach ($bins[$j] as $bd) {
                            foreach ($adj[$bd] ?? [] as $nb) {
                                if (($assigned[$nb] ?? -1) === $i) { $jBorder[] = $bd; break; }
                            }
                        }
                        if (empty($jBorder)) continue;
                        $jBorder = array_slice($jBorder, 0, 48);

                        if (!$bigTier) {
                            // 1:1 exchanges.
                            foreach ($iBorder as $c) {
                                foreach ($jBorder as $dJ) {
                                    $moves = [$c => $j, $dJ => $i];
                                    $d = $cutDelta($moves);
                                    if ($d >= $bestDelta) continue;
                                    if (!$movesValid($moves, $tpopsL)) continue;
                                    $bestDelta = $d; $bestMoves = $moves;
                                }
                            }
                        } else {
                            // 2:1 exchanges (the Ohio move), both directions,
                            // second donor limited to in-bin neighbors of the first.
                            $twoForOne = function (array $fromBorder, int $from, int $to, array $toBorder) use (
                                &$assigned, $adj, $cutDelta, $movesValid, $tpopsL, &$bestDelta, &$bestMoves
                            ): void {
                                foreach (array_slice($fromBorder, 0, 24) as $c1) {
                                    $mates = 0;
                                    foreach ($adj[$c1] ?? [] as $c2) {
                                        if (($assigned[$c2] ?? -1) !== $from || $c2 === $c1) continue;
                                        if (++$mates > 8) break;
                                        foreach (array_slice($toBorder, 0, 24) as $dX) {
                                            if ($dX === $c1 || $dX === $c2) continue;
                                            $moves = [$c1 => $to, $c2 => $to, $dX => $from];
                                            $d = $cutDelta($moves);
                                            if ($d >= $bestDelta) continue;
                                            if (!$movesValid($moves, $tpopsL)) continue;
                                            $bestDelta = $d; $bestMoves = $moves;
                                        }
                                    }
                                }
                            };
                            $twoForOne($iBorder, $i, $j, $jBorder);
                            $twoForOne($jBorder, $j, $i, $iBorder);
                        }
                    }
                }
                return $bestMoves;
            };

            // TIERED convergence (iter-5 restructure): small moves to a fixed
            // point FIRST, then one big move, then small again. A flat scan let
            // a greedy big move divert a trajectory small moves would have
            // finished better (suspected in Ohio's iter-4 slip) — tiering makes
            // added vocabulary strictly additive.
            $cutApplied = 0;
            $cutMax     = min(count($jids) * 2, 240);
            do {
                do {
                    $mv = $scanMoves(false, $tpopsNow());
                    if ($mv !== null) { $applyMoves($mv); $cutApplied++; }
                } while ($mv !== null && $cutApplied < $cutMax);

                $big = $cutApplied < $cutMax ? $scanMoves(true, $tpopsNow()) : null;
                if ($big !== null) { $applyMoves($big); $cutApplied++; }
            } while ($big !== null && $cutApplied < $cutMax);

            // --- Pair re-bisection (Good Maps, 2026-08-23): the LARGE move ---
            // Local exchanges cannot cross regional basins (Texas stalled at
            // cut 28.6 against the standard's 24.1). The operator draws the
            // BORDER first — so re-draw each touching pair of districts from
            // scratch: the 12-direction bisection sweep over the pair's union
            // at the pair's canonical 2-part budget, adopted only when it
            // strictly shortens the pair's internal cut under the standing
            // guards (the union's outer boundary is fixed, so total cut moves
            // by exactly the internal delta). Canonicalizing a pair never
            // widens the plan's seat mix. Bounded: 3 stability rounds, unions
            // capped at 240 members.
            for ($pairRound = 0; $pairRound < 3; $pairRound++) {
                $pairImproved = false;
                $targetsP = $useIntTargets
                    ? $this->optimalIntegerTargets($binPops, $quotaPop, $compBudget, $intFloor, $intCeiling)
                    : null;
                for ($i = 0; $i < $k; $i++) {
                    for ($j = $i + 1; $j < $k; $j++) {
                        if (empty($bins[$i]) || empty($bins[$j])) continue;
                        $touching = false;
                        foreach ($bins[$i] as $m) {
                            foreach ($adj[$m] ?? [] as $nb) {
                                if (($assigned[$nb] ?? -1) === $j) { $touching = true; break 2; }
                            }
                        }
                        if (!$touching) continue;
                        $union = array_merge($bins[$i], $bins[$j]);
                        if (count($union) < 4 || count($union) > 240) continue;
                        $pairBudget = $targetsP !== null
                            ? (int) ($targetsP[$i] + $targetsP[$j])
                            : (int) round(($binPops[$i] + $binPops[$j]) / max($quotaPop, 1.0));
                        $parts2 = $this->canonicalPartition($pairBudget, 2, $intFloor, $intCeiling);
                        if ($parts2 === null) continue;

                        $curInternal = 0.0;
                        foreach ($bins[$i] as $a) {
                            foreach ($adj[$a] ?? [] as $nb) {
                                if (($assigned[$nb] ?? -1) === $j) $curInternal += $blOf((string) $a, (string) $nb);
                            }
                        }

                        $bestHalves   = null;
                        $bestInternal = $curInternal - 1e-12;
                        foreach ($this->bisectionCandidates($union, $childById, $adj, $centroids, $pairBudget, 2, $quotaPop, $intFloor, $intCeiling) as $halves) {
                            if (count($halves) !== 2) continue;
                            [$hA, $hB] = $halves;
                            if (empty($hA) || empty($hB)) continue;
                            $bSet = array_flip($hB);
                            $int = 0.0;
                            foreach ($hA as $a) {
                                foreach ($adj[$a] ?? [] as $nb) {
                                    if (isset($bSet[$nb])) $int += $blOf((string) $a, (string) $nb);
                                }
                            }
                            if ($int >= $bestInternal) continue;
                            $popA = 0.0; $fracA = 0.0;
                            foreach ($hA as $a) { $popA += (float) $childById[$a]->population; $fracA += (float) $childById[$a]->fractional_seats; }
                            $popB = 0.0; $fracB = 0.0;
                            foreach ($hB as $b) { $popB += (float) $childById[$b]->population; $fracB += (float) $childById[$b]->fractional_seats; }
                            if ($fracA < $floorBoundary || $fracA >= $giantThreshold) continue;
                            if ($fracB < $floorBoundary || $fracB >= $giantThreshold) continue;
                            // Larger half answers to the larger canonical part.
                            $pBig = max($parts2) * $quotaPop; $pSmall = min($parts2) * $quotaPop;
                            $tA = $popA >= $popB ? $pBig : $pSmall;
                            $tB = $popA >= $popB ? $pSmall : $pBig;
                            if (abs($popA - $tA) / max($tA, 1.0) > $compactTol) continue;
                            if (abs($popB - $tB) / max($tB, 1.0) > $compactTol) continue;
                            if (!$this->connectedSet($hA, $adj, $centroids, $maxEdgeDistSq)) continue;
                            if (!$this->connectedSet($hB, $adj, $centroids, $maxEdgeDistSq)) continue;
                            $bestInternal = $int;
                            $bestHalves   = [$hA, $hB];
                        }

                        if ($bestHalves !== null) {
                            foreach ([[$i, $bestHalves[0]], [$j, $bestHalves[1]]] as [$bIdx, $members]) {
                                $bins[$bIdx] = array_values($members);
                                $p = 0.0; $f = 0.0; $sx = 0.0; $sy = 0.0; $sx2 = 0.0; $sy2 = 0.0;
                                foreach ($members as $m) {
                                    $mp = (float) $childById[$m]->population;
                                    $mx = $centroids[$m]['x'] ?? 0.0;
                                    $my = $centroids[$m]['y'] ?? 0.0;
                                    $p += $mp; $f += (float) $childById[$m]->fractional_seats;
                                    $sx += $mp * $mx; $sy += $mp * $my;
                                    $sx2 += $mp * $mx * $mx; $sy2 += $mp * $my * $my;
                                    $assigned[$m] = $bIdx;
                                }
                                $binPops[$bIdx] = $p; $binFracs[$bIdx] = $f;
                                $binSx[$bIdx] = $sx; $binSy[$bIdx] = $sy;
                                $binSx2[$bIdx] = $sx2; $binSy2[$bIdx] = $sy2;
                            }
                            $pairImproved = true;
                        }
                    }
                }
                if (!$pairImproved) break;
            }
        }

        // --- Post-repair: merge bins that cannot round to the floor ---
        // $binFracs is already live-tracked throughout BFS — no need to recompute.
        // After swap refinement this path is rare (standalone isolated-jid bins only).
        // Trigger is the OVERRIDE boundary (floor − 0.5), not the floor: a 4.6-frac
        // bin rounds to the floor legally, and satellite-light components (round-9
        // budget accounting: the host's bins run light by their islands' share
        // until attachment) must not be force-collapsed back into one bin.
        //
        // Priority: merge into an ADJACENT absorber (shares a border in $adj) to preserve
        // contiguity.  Only fall back to nearest absorber when no adjacent one exists
        // (truly isolated jids with no adjacency data — unavoidable non-contiguity).
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($binFracs as $i => $t) {
                if ($t >= $floorBoundary - 0.5 || empty($bins[$i])) continue;

                // Collect bins that share at least one adjacency edge with bin i
                $adjBorderBins = [];
                foreach ($bins[$i] as $myJid) {
                    foreach ($adj[$myJid] ?? [] as $nb) {
                        if (isset($assigned[$nb])) {
                            $bj = $assigned[$nb];
                            if ($bj !== $i && !empty($bins[$bj])) {
                                $adjBorderBins[$bj] = true;
                            }
                        }
                    }
                }

                $bestJ    = -1;
                $bestDist = PHP_FLOAT_MAX;

                // Phase 1: adjacent absorbers only (contiguity-safe merge)
                foreach (array_keys($adjBorderBins) as $j) {
                    if ($binFracs[$j] + $t >= $giantThreshold) continue;
                    $d = $this->closestApproachSq($bins[$i], $bins[$j], $centroids);
                    if ($d < $bestDist) { $bestDist = $d; $bestJ = $j; }
                }

                // Phase 2: fallback to any absorber by closest approach (truly isolated jids only)
                if ($bestJ < 0) {
                    foreach ($binFracs as $j => $tj) {
                        if ($j === $i || empty($bins[$j])) continue;
                        if ($tj + $t >= $giantThreshold) continue;
                        $d = $this->closestApproachSq($bins[$i], $bins[$j], $centroids);
                        if ($d < $bestDist) { $bestDist = $d; $bestJ = $j; }
                    }
                }

                if ($bestJ >= 0) {
                    $bins[$bestJ]     = array_merge($bins[$bestJ], $bins[$i]);
                    $binFracs[$bestJ] += $binFracs[$i];
                    $bins[$i]         = [];
                    $binFracs[$i]     = 0.0;
                    $changed          = true;
                    break;
                }
            }
        }

        return array_values(array_filter($bins, fn($b) => !empty($b)));
    }

    /**
     * Score a candidate bin configuration against the operator's doctrine criteria
     * (ruling 2026-07-08). Fields feed scoreRank()/scoreBeats() for lexicographic
     * comparison (lower = better for all fields):
     *
     *   1. seat_drift         (|Σseats − budget|)          — budget exactness: drifted drawings excluded
     *   2. avg_deviation_pct  (acceptability threshold 4%) — balance leads, coarsely
     *   3. max_deviation_pct  (acceptability threshold 10%) — worst-district extreme
     *   4. non_contiguous_count                            — contiguity breaks
     *   5. fragment_gap                                    — broken pieces kept CLOSE
     *   6. cut_length                                      — REAL border length (stringy = bad)
     *   7. neck_count                                      — pinch points (barely-legal contiguity)
     *   8. avg_rg_sq                                       — compactness fallback (centroid proxy)
     *   9. avg_droop_threshold                             — seat-mix/UPD, abandoned first
     *
     * The banding means a fraction-of-a-band equality gain can never buy a snake
     * district or a pointless contiguity break; a full band (0.5pp avg) can. This
     * inverts the previous contiguity-first order per the operator's sacrifice
     * hierarchy: "Population balance last [to be given up]. Contiguity I'd give up
     * to make population balance work and to remain above the floor and below the
     * ceiling."  fragment_gap operationalizes "Even when I can't be contiguous I
     * try to keep the non-contiguous pieces as close together as I can."
     *
     * Simulates the nearest-rounding seating law in-memory (operator ruling
     * 2026-07-13, mirrors Step 11) to compute accurate per-district deviations.
     * Zero DB queries — uses the adjacency graph and the shared-border lengths
     * ($this->borderLen) already loaded in runAutoCompositeForScope().
     *
     * Note: hull-ratio compactness (convex_hull_ratio) requires ST_Union geometry —
     * scored post-insert by recomputeDistrict() for display. The IN-LOOP shape
     * signal is cut_length (round 10): real shared-border length between districts,
     * free at score time from the Step-7 edge query. Community integrity is
     * determined at classification time (giants pre-separated) — not scored here.
     */
    /**
     * ── OVERRIDE-ELIMINATION REPAIR (operator walk 2, 2026-08-27) ──
     *
     * "Floor exceptions are a last resort and occur when the budget is
     * otherwise exhausted." A landed configuration may carry a sub-floor
     * district ONLY when no lawful re-partition of the same pool removes
     * it. The generators respect adjacency, so they never propose the two
     * moves the operator's own maps use to kill avoidable exceptions:
     *
     *   MEMBER PULL — lift a sub-floor bin above the satellite boundary
     *   by pulling one member across the pool (his New Valley: one
     *   2.87-share member crosses the oasis/valley divide and
     *   (7.44 | 2.56) becomes (4.57 | 5.43) → (5,5), exact, zero
     *   exceptions).
     *
     *   DISSOLUTION — a sub-floor LONER whose plane neighbors were all
     *   promoted as giants merges wholesale into the nearest lawful
     *   host, and compensating single-member moves elsewhere restore the
     *   exact landing (his Matrouh: the loner joins the Sinai group and
     *   South Sinai shifts to Damietta; the plane lands exactly with one
     *   district fewer).
     *
     * Trials may cross adjacency — the comparator already ranks
     * floor_override_count above non_contiguous_count, and nearest-first
     * ordering keeps the spread law (pieces sit near hosts). Acceptance
     * is THE LAW plus the comparator: exact landing under Step-11
     * arithmetic, no illegal composite (frac ≥ ceiling + 0.5), every
     * district inside the 10% max band, STRICTLY fewer sub-floor bins,
     * and scoreBeats over the incumbent. Forced exceptions
     * (dominant-atom dust, sub-floor pools beside locked giants) refuse
     * every trial here and stand — that is their lawful posture.
     */
    private function overrideRepairPass(
        array $bins,
        array $childById,
        array $adj,
        array $centroids,
        int   $budget,
        int   $floor,
        int   $ceiling,
        float $giantThreshold,
        float $floorBoundary
    ): array {
        $bins = array_values(array_filter($bins, fn ($b) => !empty($b)));
        $k = count($bins);
        if ($k < 2 || $budget <= 0) return $bins;

        $members  = array_merge(...$bins);
        $totalPop = array_sum(array_map(fn ($j) => (float) $childById[$j]->population, $members));
        if ($totalPop <= 0) return $bins;
        $quotaPop = $totalPop / $budget;

        $popOf = fn (array $b) => array_sum(array_map(fn ($j) => (float) $childById[$j]->population, $b));
        $seatVectorOf = function (array $trialBins) use ($popOf, $quotaPop, $budget, $floor, $ceiling): ?array {
            $pops = [];
            foreach ($trialBins as $tb) {
                if (empty($tb)) return null;
                $pops[] = $popOf($tb);
            }
            return $this->nearestSeatsWithSubFloorLifts($pops, $quotaPop, $budget, $floor, $ceiling);
        };
        $subFloorOf = function (array $theBins) use ($seatVectorOf, $floor): int {
            $sv = $seatVectorOf($theBins);
            return $sv === null ? PHP_INT_MAX : count(array_filter($sv, fn ($x) => $x < $floor));
        };
        $lawOk = function (array $trialBins) use ($seatVectorOf, $popOf, $quotaPop, $budget, $ceiling): bool {
            $seats = $seatVectorOf($trialBins);
            if ($seats === null || array_sum($seats) !== $budget) return false; // drift is always wrong
            foreach ($trialBins as $ti => $tb) {
                $p = $popOf($tb);
                if ($seats[$ti] <= 0) return false;
                if (abs($p / $seats[$ti] - $quotaPop) / $quotaPop > 0.10) return false; // max band
                if ($quotaPop > 0 && $p / $quotaPop >= $ceiling + 0.5) return false;   // illegal composite
            }
            return true;
        };

        $startSub = $subFloorOf($bins);
        if ($startSub === 0 || $startSub === PHP_INT_MAX) return $bins;

        $scoreOf = fn (array $b) => $this->scoreConfiguration($b, $childById, $adj, $totalPop, $budget, $floor, $ceiling, $floorBoundary);

        // Greedy exactness compensator on plain bins (the Damietta move):
        // single member moves that shrink |landing − budget|, adjacency
        // preferred on ties, never emptying a bin. Intermediate states may
        // hold an over-ceiling composite mid-flight; lawOk vets the END
        // shape and refuses any trial that keeps one.
        $compensate = function (array $trialBins) use ($childById, $adj, $quotaPop, $budget, $ceiling, $popOf): array {
            $seatsOf = fn (float $pop) => min($ceiling, max(1, (int) round($pop / max($quotaPop, 1))));
            for ($pass = 0; $pass < 50; $pass++) {
                $pops = array_map($popOf, $trialBins);
                $sum  = array_sum(array_map($seatsOf, $pops));
                $gap  = $sum - $budget;
                if ($gap === 0) break;
                $sets = array_map('array_flip', $trialBins);
                $best = null;
                foreach ($trialBins as $i => $bi) {
                    if (count($bi) < 2) continue; // never empty a bin
                    foreach ($bi as $jid) {
                        $cp = (float) $childById[$jid]->population;
                        foreach ($trialBins as $j => $bj) {
                            if ($i === $j) continue;
                            $delta = ($seatsOf($pops[$i] - $cp) + $seatsOf($pops[$j] + $cp))
                                   - ($seatsOf($pops[$i]) + $seatsOf($pops[$j]));
                            $gain = abs($gap) - abs($gap + $delta);
                            if ($gain <= 0) continue;
                            $adjacent = false;
                            foreach ($adj[$jid] ?? [] as $nb) {
                                if (isset($sets[$j][$nb])) { $adjacent = true; break; }
                            }
                            $cand = ['from' => $i, 'to' => $j, 'jid' => $jid, 'gain' => $gain, 'adjacent' => $adjacent];
                            if ($best === null
                                || $cand['gain'] > $best['gain']
                                || ($cand['gain'] === $best['gain'] && $cand['adjacent'] && !$best['adjacent'])) {
                                $best = $cand;
                            }
                        }
                    }
                }
                if ($best === null) break;
                $trialBins[$best['from']] = array_values(array_filter(
                    $trialBins[$best['from']], fn ($x) => $x !== $best['jid']
                ));
                $trialBins[$best['to']][] = $best['jid'];
            }
            return $trialBins;
        };

        for ($round = 0; $round < $k; $round++) {
            $sv = $seatVectorOf($bins);
            if ($sv === null) break;
            $ovrIdx = array_keys(array_filter($sv, fn ($s) => $s < $floor));
            if (empty($ovrIdx)) break;
            $curScore = $scoreOf($bins);
            $curSub   = $subFloorOf($bins);

            $bestTrial = null; $bestScore = null;
            $consider = function (array $trial) use (&$bestTrial, &$bestScore, $lawOk, $subFloorOf, $curSub, $scoreOf, $curScore, $compensate): void {
                // Drop emptied bins BEFORE compensating: an empty bin's
                // 1-seat safety clamp fakes an exact landing and starves
                // the compensator (the Matrouh relay never fired).
                $trial = array_values(array_filter($trial, fn ($b) => !empty($b)));
                if (empty($trial)) return;
                $trial = $compensate($trial);
                if (!$lawOk($trial)) return;
                if ($subFloorOf($trial) >= $curSub) return;   // must strictly reduce
                $s = $scoreOf($trial);
                if (!$this->scoreBeats($s, $curScore)) return; // the comparator is the judge
                if ($bestScore === null || $this->scoreBeats($s, $bestScore)) {
                    $bestTrial = $trial; $bestScore = $s;
                }
            };

            foreach ($ovrIdx as $o) {
                // Family A: MEMBER PULL into the sub-floor bin, nearest members
                // first (the spread law), bounded search width.
                $pulls = [];
                foreach ($bins as $d => $donor) {
                    if ($d === $o || count($donor) < 2) continue; // never empty the donor
                    foreach ($donor as $m) {
                        $pulls[] = [$d, $m, $this->closestApproachSq([$m], $bins[$o], $centroids)];
                    }
                }
                usort($pulls, fn ($a, $b) => $a[2] <=> $b[2]);
                foreach (array_slice($pulls, 0, 24) as [$d, $m, $_]) {
                    $trial = $bins;
                    $trial[$d] = array_values(array_filter($trial[$d], fn ($x) => $x !== $m));
                    $trial[$o][] = $m;
                    $consider($trial);
                }

                // Family B: DISSOLUTION into a host — every host, nearest first
                // (the pool's k is small; geometric top-3 hid the operator's
                // Matrouh→Sinai shape behind two closer hosts whose merges
                // breach, and the comparator is the judge anyway).
                $hosts = [];
                foreach ($bins as $h => $hb) {
                    if ($h === $o) continue;
                    $hosts[] = [$h, $this->closestApproachSq($bins[$o], $hb, $centroids)];
                }
                usort($hosts, fn ($a, $b) => $a[1] <=> $b[1]);
                foreach ($hosts as [$h, $_]) {
                    $trial = $bins;
                    $trial[$h] = array_merge($trial[$h], $trial[$o]);
                    $trial[$o] = [];
                    $consider($trial);
                }
            }

            if ($bestTrial === null) break; // remaining exceptions are genuinely forced
            $bins = array_values(array_filter($bestTrial, fn ($b) => !empty($b)));
            $k = count($bins);
        }

        return $bins;
    }

    /**
     * Break repair on the final drawing (Good Maps, 2026-08-23; iter-8).
     * The reported is_contiguous flags a district only when its break was
     * AVOIDABLE — an orphaned piece bordering an AVAILABLE sibling (true
     * islands and giant-locked remainders are exempt, the Round-8 law).
     * Auto's residue against the standard was exactly avoidable structure:
     * balance variants split mainlands the standard keeps whole (Spain,
     * Viet Nam), and scattered detached pieces spread across many districts
     * where the standard concentrates them in ONE (China: three flagged
     * pairs — Jilin+Tibet among them — against the standard's single
     * three-province district). Contiguity outranks compactness, so this
     * runs before hullRepairPass.
     *
     *   Pass A — CONSOLIDATION: move whole avoidable fragments between bins
     *   so the number of FLAGGED bins strictly drops (the operator's China
     *   shape: all the loose pieces ride one district).
     *   Pass B — MAINLAND RE-SPLIT: for a bin still flagged, re-bisect it
     *   with each touching neighbor (satellite-aware, as hullRepairPass)
     *   and adopt a split that reduces the pair's flagged count; among
     *   flag-equal candidates the lower pair Rg² wins (no geometry calls).
     *
     * Acceptance is THE LAW itself, not proxy caps (the iter-8 lesson — a
     * flat 4%-of-target cap fired zero adoptions; the standard pays 6.1%
     * avg in Spain for a whole mainland): a trial must land the budget
     * EXACTLY under Step 11's own rounding arithmetic, keep every district
     * within the 10% max-deviation band, create no NEW sub-floor bin
     * (already-override bins — the China remainder class — may reshuffle),
     * and strictly reduce the flagged count. The avg-deviation band is
     * deliberately not enforced on break-eliminating adoptions:
     * contiguity outranks deviation in the operator's order.
     */
    private function breakRepairPass(
        array $bins,
        array $childById,
        array $adj,
        array $centroids,
        string $legislatureId,
        int   $budget,
        int   $floor,
        int   $ceiling,
        float $giantThreshold,
        float $floorBoundary
    ): array {
        $bins = array_values(array_filter($bins, fn ($b) => !empty($b)));
        $k = count($bins);
        if ($k < 2 || $budget <= 0) return $bins;

        $binPops  = array_map(fn ($b) => array_sum(array_map(fn ($j) => (int) $childById[$j]->population, $b)), $bins);
        $totalPop = array_sum($binPops);
        if ($totalPop <= 0) return $bins;
        $quotaPop = $totalPop / $budget;

        $assigned = [];
        foreach ($bins as $bi => $bj) { foreach ($bj as $jm) { $assigned[$jm] = $bi; } }

        // p90×16 edge cap, same recipe as everywhere else in the pipeline.
        $dists = [];
        foreach ($assigned as $jid => $_) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($assigned[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                $dists[] = $dx * $dx + $dy * $dy;
            }
        }
        sort($dists);
        $p90 = max(0, (int) floor(count($dists) * 0.90) - 1);
        $maxEdgeDistSq = !empty($dists) ? $dists[$p90] * 16.0 : PHP_FLOAT_MAX;

        // Distance-filtered fragments of one bin's member set.
        $fragmentsOf = function (array $members) use ($adj, $centroids, $maxEdgeDistSq): array {
            $set = array_flip($members);
            $seen = []; $frags = [];
            foreach ($members as $start) {
                if (isset($seen[$start])) continue;
                $frag = []; $queue = [$start]; $qh = 0; $seen[$start] = true;
                while (isset($queue[$qh])) {
                    $cur = $queue[$qh++];
                    $frag[] = $cur;
                    foreach ($adj[$cur] ?? [] as $nb) {
                        if (!isset($set[$nb]) || isset($seen[$nb])) continue;
                        $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                        $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                        if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                        $seen[$nb] = true;
                        $queue[] = $nb;
                    }
                }
                $frags[] = $frag;
            }
            usort($frags, fn ($a, $b) => count($b) <=> count($a));
            return $frags;
        };
        // Avoidable fragments: everything beyond the largest fragment that has
        // at least one adjacency edge anywhere in the pool (an edge-less piece
        // is a true island — the Round-8 exemption; a piece with an edge had a
        // better grouping available).
        $avoidableFrags = function (array $members) use ($fragmentsOf, $adj, &$assigned): array {
            $frags = $fragmentsOf($members);
            $out = [];
            for ($f = 1, $fc = count($frags); $f < $fc; $f++) {
                $hasEdge = false;
                foreach ($frags[$f] as $m) {
                    foreach ($adj[$m] ?? [] as $nb) {
                        if (isset($assigned[$nb])) { $hasEdge = true; break 2; }
                    }
                }
                if ($hasEdge) $out[] = $frags[$f];
            }
            return $out;
        };
        $flaggedCount = function () use (&$bins, $avoidableFrags): int {
            $n = 0;
            foreach ($bins as $b) { if (!empty($avoidableFrags($b))) $n++; }
            return $n;
        };

        $low = ($budget >= $k * $floor) ? $floor : 1;
        // Acceptance = THE LAW, not proxy caps (iter-8 fired zero adoptions:
        // a flat 4%-of-target per-bin cap rejected every repair — the standard
        // itself pays 6.1% avg in Spain for a whole mainland, and exactness
        // comes from target re-derivation + Step-11 arithmetic, not from tight
        // caps). A trial configuration is acceptable when:
        //   • Step 11's own rounding lands the budget EXACTLY (drift is law);
        //   • no district exceeds the 10% max-deviation band;
        //   • no NEW sub-floor bin appears (bins already in the floor_override
        //     posture — the China remainder class — may reshuffle);
        //   • no bin crosses the giant threshold.
        $seatVectorOf = function (array $trialBins) use ($childById, $quotaPop, $budget, $floor, $ceiling): ?array {
            $pops = [];
            foreach ($trialBins as $tb) {
                if (empty($tb)) return null;
                $pops[] = array_sum(array_map(fn ($j) => (float) $childById[$j]->population, $tb));
            }
            $seats = $this->nearestSeatsWithSubFloorLifts($pops, $quotaPop, $budget, $floor, $ceiling);
            return $seats;
        };
        $subFloorOf = function (array $theBins) use ($seatVectorOf, $floor): int {
            $sv = $seatVectorOf($theBins);
            return $sv === null ? PHP_INT_MAX : count(array_filter($sv, fn ($x) => $x < $floor));
        };
        $lawOk = function (array $trialBins) use ($seatVectorOf, $childById, $quotaPop, $budget, $subFloorOf, &$bins, $ceiling): bool {
            $seats = $seatVectorOf($trialBins);
            if ($seats === null || array_sum($seats) !== $budget) return false; // drift is always wrong
            foreach ($trialBins as $ti => $tb) {
                $p = array_sum(array_map(fn ($j) => (float) $childById[$j]->population, $tb));
                if ($seats[$ti] <= 0) return false;
                if (abs($p / $seats[$ti] - $quotaPop) / $quotaPop > 0.10) return false; // max band
                // Illegal composite (the Giza 9.57): frac >= ceiling + 0.5
                if ($quotaPop > 0 && $p / $quotaPop >= $ceiling + 0.5) return false;
            }
            // Overrides are a LAST RESORT (operator walk 2026-08-27): no
            // repair may mint a new true-sub-floor district.
            if ($subFloorOf($trialBins) > $subFloorOf($bins)) return false;
            return true;
        };
        $binFracsL = array_map(fn ($b) => array_sum(array_map(fn ($j) => (float) $childById[$j]->fractional_seats, $b)), $bins);
        $windowOk = function (float $newFrac, float $oldFrac) use ($floorBoundary, $giantThreshold): bool {
            if ($newFrac >= $giantThreshold) return false;
            // Donors may enter the floor_override zone (down to the satellite
            // boundary, floor - 0.5): that posture is LAWFUL and the standard
            // map uses it 15 times, while forbidding it kept far pieces as
            // BALLAST - Cyprus rode 12.5 deg with the Caucasus and Mongolia
            // 29 deg from DPRK purely so their donors stayed above 4.5 (the
            // Zhoushan pin: flag with the override, never "fix" with
            // ballast). Below the override zone stays forbidden.
            $satB = $floorBoundary - 0.5;
            return $newFrac >= $satB || $oldFrac < $satB;
        };

        // ── Pass A: NEAREST-HOST redistribution (THE SPREAD LAW, operator
        // walk of iteration 12, 2026-08-23). The old consolidation pass moved
        // fragments to MINIMIZE THE FLAG COUNT — which built the grab-bags he
        // vetoed (Hawaii riding with Rhode Island, Cyprus with Georgia, the
        // EAR-25 dumping ground): fewer flagged districts, planetary spread.
        // Inverted: every detached fragment — avoidable AND island-exempt
        // alike — belongs with the bin whose MAIN landmass it sits nearest.
        // The single move with the largest spread reduction applies each
        // round, under the law (exact landing, max band, no new sub-floor).
        for ($round = 0, $roundMax = 4 * $k; $round < $roundMax; $round++) {
            $bestMove = null; $bestGain = 1e-12;
            $mains = [];
            for ($b = 0; $b < $k; $b++) {
                $fr = $fragmentsOf($bins[$b]);
                $mains[$b] = $fr[0] ?? [];
            }
            for ($b = 0; $b < $k; $b++) {
                $frs = $fragmentsOf($bins[$b]);
                for ($f = 1, $fc = count($frs); $f < $fc; $f++) {
                    $frag = $frs[$f];
                    if (count($frag) >= count($bins[$b])) continue; // never empty the donor
                    $fragFrac = array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $frag));
                    $dOwn = $this->closestApproachSq($frag, $mains[$b], $centroids);
                    // Rank ALL nearer hosts and try the closest three — Step-11
                    // rounding walls (a receiver ceiling-clipping) often block
                    // THE nearest host while the second-nearest absorbs the
                    // piece cleanly; refusing to try it froze Hawaii in place.
                    $hosts = [];
                    for ($c = 0; $c < $k; $c++) {
                        if ($c === $b || empty($mains[$c])) continue;
                        $d = $this->closestApproachSq($frag, $mains[$c], $centroids);
                        if ($d < $dOwn) $hosts[] = ['c' => $c, 'd' => $d];
                    }
                    if (empty($hosts)) continue;
                    usort($hosts, fn ($x, $y) => $x['d'] <=> $y['d']);
                    foreach (array_slice($hosts, 0, 3) as $host) {
                        $gain = sqrt(max($dOwn, 0.0)) - sqrt(max($host['d'], 0.0));
                        if ($gain <= $bestGain) break; // ranked — later hosts gain less
                        if (!$windowOk($binFracsL[$b] - $fragFrac, $binFracsL[$b])) break;
                        if (!$windowOk($binFracsL[$host['c']] + $fragFrac, $binFracsL[$host['c']])) continue;
                        // Trial under the law, revert.
                        $fragSet = array_flip($frag);
                        $savedB = $bins[$b]; $savedC = $bins[$host['c']];
                        $bins[$b] = array_values(array_filter($bins[$b], fn ($x) => !isset($fragSet[$x])));
                        $bins[$host['c']] = array_merge($bins[$host['c']], $frag);
                        $ok = $lawOk($bins);
                        $bins[$b] = $savedB; $bins[$host['c']] = $savedC;
                        if ($ok) {
                            $bestGain = $gain;
                            $bestMove = ['frag' => $frag, 'from' => $b, 'to' => $host['c'],
                                         'pop'  => array_sum(array_map(fn ($m) => (float) $childById[$m]->population, $frag)),
                                         'frac' => $fragFrac];
                            break;
                        }
                        // COMPENSATED MOVE (iter-19, the operator's own chain):
                        // the plain move fails the law because the donor's
                        // remainder deviates past the band or the landing
                        // shifts — the standard fixes exactly this by moving a
                        // NEIGHBOR in alongside (his Caucasus keeps its floor by
                        // gaining Turkmenistan when Cyprus leaves for the
                        // Levant). Try pairing the move with one compensator Q
                        // (a fragment or small member of another bin within 15°
                        // of the donor's main, ≤2.5 fr, donor-of-Q stays whole)
                        // — accepted under the full law with the combined
                        // spread delta strictly positive.
                        $comp = [];
                        for ($e = 0; $e < $k && count($comp) < 12; $e++) {
                            if ($e === $b || $e === $host['c']) continue;
                            $frsE = $fragmentsOf($bins[$e]);
                            foreach ($frsE as $fe => $fragE) {
                                if ($fe === 0 && count($frsE) > 1) continue; // far pieces + whole-bin mains excluded
                                if ($fe === 0 && count($frsE) === 1) {
                                    // contiguous bin: offer its small members individually
                                    foreach ($bins[$e] as $mQ) {
                                        $qf = (float) $childById[$mQ]->fractional_seats;
                                        if ($qf > $floor / 2.0) continue;
                                        $dQ = sqrt(max($this->closestApproachSq([$mQ], $mains[$b], $centroids), 0.0));
                                        if ($dQ > 15.0) continue;
                                        $comp[] = ['m' => [$mQ], 'e' => $e, 'frac' => $qf, 'd' => $dQ, 'dOwnQ' => 0.0];
                                        if (count($comp) >= 12) break;
                                    }
                                    continue;
                                }
                                $qf = array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $fragE));
                                if ($qf > $floor / 2.0) continue;
                                $dQ = sqrt(max($this->closestApproachSq($fragE, $mains[$b], $centroids), 0.0));
                                if ($dQ > 15.0) continue;
                                $dOwnQ = sqrt(max($this->closestApproachSq($fragE, $frsE[0], $centroids), 0.0));
                                $comp[] = ['m' => $fragE, 'e' => $e, 'frac' => $qf, 'd' => $dQ, 'dOwnQ' => $dOwnQ];
                            }
                        }
                        usort($comp, fn ($x, $y) => $x['d'] <=> $y['d']);
                        foreach ($comp as $q) {
                            $totalGain = $gain + ($q['dOwnQ'] - $q['d']);
                            if ($totalGain <= $bestGain) continue;
                            $e = $q['e'];
                            $qSet = array_flip($q['m']);
                            $remE = array_values(array_filter($bins[$e], fn ($x) => !isset($qSet[$x])));
                            if (empty($remE)) continue;
                            $remEF = array_sum(array_map(fn ($x) => (float) $childById[$x]->fractional_seats, $remE));
                            if (!$windowOk($remEF, $binFracsL[$e])) continue;
                            if (!$windowOk($binFracsL[$b] - $fragFrac + $q['frac'], $binFracsL[$b])) continue;
                            $savedB2 = $bins[$b]; $savedC2 = $bins[$host['c']]; $savedE2 = $bins[$e];
                            $bins[$b] = array_merge(
                                array_values(array_filter($bins[$b], fn ($x) => !isset($fragSet[$x]))),
                                $q['m']
                            );
                            $bins[$host['c']] = array_merge($bins[$host['c']], $frag);
                            $bins[$e] = $remE;
                            $ok2 = $lawOk($bins);
                            $bins[$b] = $savedB2; $bins[$host['c']] = $savedC2; $bins[$e] = $savedE2;
                            if (!$ok2) continue;
                            $bestGain = $totalGain;
                            $bestMove = ['pair' => true,
                                         'frag' => $frag, 'from' => $b, 'to' => $host['c'],
                                         'pop'  => array_sum(array_map(fn ($m) => (float) $childById[$m]->population, $frag)),
                                         'frac' => $fragFrac,
                                         'q' => $q['m'], 'qe' => $e,
                                         'qpop' => array_sum(array_map(fn ($m) => (float) $childById[$m]->population, $q['m'])),
                                         'qfrac' => $q['frac']];
                            break;
                        }
                        if ($bestMove !== null && isset($bestMove['pair'])) break;
                    }
                }
            }
            // DISSOLUTION (iter-15, the remainder-pool class): a bin assembled
            // from far-flung sub-floor leftovers (USA #16: Hawaii + Rhode
            // Island + Guam around a lone main) traps every piece — any single
            // donation re-creates a sub-floor bin, which the window forbids.
            // The standard's structure has NO pool bin: each small rides a
            // NEARBY big district as a passenger. So try scattering the whole
            // bin — k drops by one and the seat vector re-derives. Iter-15
            // fired ZERO with first-choice-only placement: the Pacific pieces
            // (Hawaii + Guam + CNMI) all name the SAME west bin as nearest
            // host, whose combined intake breaks the giant window, and even a
            // window-legal placement can miss the exact seat landing by one.
            // Iter-16: enumerate placement COMBINATIONS — top-3 hosts per
            // fragment, bounded odometer — and take the first combination
            // that passes the windows AND lands the budget exactly. Rejection
            // reasons are logged so a silent zero-adoption run can never
            // happen again.
            for ($b = 0; $b < $k; $b++) {
                $frs = $fragmentsOf($bins[$b]);
                $nf  = count($frs);
                if ($nf < 2 || $nf > 6) continue;
                $others = [];
                for ($c = 0; $c < $k; $c++) { if ($c !== $b && !empty($mains[$c])) $others[] = $c; }
                if (count($others) < 2) continue;

                $nChoices = $nf <= 5 ? 3 : 2;
                $choices = []; $dOwnArr = []; $fragFr = []; $fragPo = [];
                foreach ($frs as $fi => $frag) {
                    $dOwnArr[$fi] = sqrt(max($this->closestApproachSq($frag, $mains[$b], $centroids), 0.0));
                    $fragFr[$fi]  = array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $frag));
                    $fragPo[$fi]  = array_sum(array_map(fn ($m) => (float) $childById[$m]->population, $frag));
                    $rank = [];
                    foreach ($others as $c) {
                        $rank[] = ['c' => $c, 'd' => sqrt(max($this->closestApproachSq($frag, $mains[$c], $centroids), 0.0))];
                    }
                    usort($rank, fn ($x, $y) => $x['d'] <=> $y['d']);
                    $choices[$fi] = array_slice($rank, 0, $nChoices);
                }

                $comboMax = (int) pow($nChoices, $nf);   // ≤ 243
                $rejWindow = 0; $rejLaw = 0; $rejGain = 0;
                for ($ci = 0; $ci < $comboMax; $ci++) {
                    $idx = $ci; $gainSum = 0.0; $delta = []; $placement = []; $valid = true;
                    for ($fi = 0; $fi < $nf; $fi++) {
                        $pick = $choices[$fi][$idx % $nChoices] ?? null;
                        $idx  = intdiv($idx, $nChoices);
                        if ($pick === null) { $valid = false; break; }
                        $placement[] = ['frag' => $frs[$fi], 'to' => $pick['c'], 'pop' => $fragPo[$fi], 'frac' => $fragFr[$fi]];
                        $delta[$pick['c']] = ($delta[$pick['c']] ?? 0.0) + $fragFr[$fi];
                        // The main fragment (fi=0) contributes no own-gap;
                        // pieces gain their (own − new) distance.
                        if ($fi > 0) $gainSum += $dOwnArr[$fi] - $pick['d'];
                    }
                    if (!$valid) continue;
                    if ($gainSum <= $bestGain) { $rejGain++; continue; }
                    $okWindows = true;
                    foreach ($delta as $c => $df) {
                        if (!$windowOk($binFracsL[$c] + $df, $binFracsL[$c])) { $okWindows = false; break; }
                    }
                    if (!$okWindows) { $rejWindow++; continue; }
                    $trial = $bins;
                    foreach ($placement as $p) { $trial[$p['to']] = array_merge($trial[$p['to']], $p['frag']); }
                    $trial[$b] = [];
                    $trialLive = array_values(array_filter($trial, fn ($tb) => !empty($tb)));
                    if (count($trialLive) < 2) continue;
                    if (!$lawOk($trialLive)) { $rejLaw++; continue; }
                    $bestGain = $gainSum;
                    $bestMove = ['dissolve' => $b, 'placement' => $placement];
                    break; // first passing combination (odometer order is deterministic)
                }
                if ($bestMove === null && ($rejWindow + $rejLaw) > 0) {
                    \Illuminate\Support\Facades\Log::info('breakRepair dissolution rejected', [
                        'legislature_id' => $legislatureId,
                        'bin' => $b, 'fragments' => $nf, 'combos' => $comboMax,
                        'rej_window' => $rejWindow, 'rej_law' => $rejLaw, 'rej_gain' => $rejGain,
                    ]);
                }
            }

            if ($bestMove === null) break;
            if (isset($bestMove['dissolve'])) {
                $b = $bestMove['dissolve'];
                foreach ($bestMove['placement'] as $p) {
                    $fp = array_sum(array_map(fn ($m) => (float) $childById[$m]->population, $p['frag']));
                    $ff = array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $p['frag']));
                    $bins[$p['to']] = array_merge($bins[$p['to']], $p['frag']);
                    foreach ($p['frag'] as $m) { $assigned[$m] = $p['to']; }
                    $binPops[$p['to']] += $fp; $binFracsL[$p['to']] += $ff;
                }
                $bins[$b] = []; $binPops[$b] = 0.0; $binFracsL[$b] = 0.0;
                // Compact away the emptied bin so indices stay dense.
                $bins = array_values(array_filter($bins, fn ($tb) => !empty($tb)));
                $k = count($bins);
                $binPops = array_map(fn ($tb) => array_sum(array_map(fn ($j2) => (int) $childById[$j2]->population, $tb)), $bins);
                $binFracsL = array_map(fn ($tb) => array_sum(array_map(fn ($j2) => (float) $childById[$j2]->fractional_seats, $tb)), $bins);
                $assigned = [];
                foreach ($bins as $bi => $bj) { foreach ($bj as $jm) { $assigned[$jm] = $bi; } }
                $this->publishMassProgress($legislatureId, [
                    'phase'       => 'break_repair',
                    'phase_label' => sprintf('Spread repair: dissolved a remainder-pool district (Δ %.1f°, now %d districts)', $bestGain, $k),
                ]);
                continue;
            }
            $fragSet = array_flip($bestMove['frag']);
            $bins[$bestMove['from']] = array_values(array_filter($bins[$bestMove['from']], fn ($x) => !isset($fragSet[$x])));
            $bins[$bestMove['to']]   = array_merge($bins[$bestMove['to']], $bestMove['frag']);
            foreach ($bestMove['frag'] as $m) { $assigned[$m] = $bestMove['to']; }
            $binPops[$bestMove['from']]  -= $bestMove['pop'];  $binPops[$bestMove['to']]  += $bestMove['pop'];
            $binFracsL[$bestMove['from']] -= $bestMove['frac']; $binFracsL[$bestMove['to']] += $bestMove['frac'];
            if (isset($bestMove['pair'])) {
                $qSet = array_flip($bestMove['q']);
                $bins[$bestMove['qe']]   = array_values(array_filter($bins[$bestMove['qe']], fn ($x) => !isset($qSet[$x])));
                $bins[$bestMove['from']] = array_merge($bins[$bestMove['from']], $bestMove['q']);
                foreach ($bestMove['q'] as $m) { $assigned[$m] = $bestMove['from']; }
                $binPops[$bestMove['qe']]   -= $bestMove['qpop'];  $binPops[$bestMove['from']]  += $bestMove['qpop'];
                $binFracsL[$bestMove['qe']] -= $bestMove['qfrac']; $binFracsL[$bestMove['from']] += $bestMove['qfrac'];
            }
            $this->publishMassProgress($legislatureId, [
                'phase'       => 'break_repair',
                'phase_label' => sprintf('Spread repair: %s (Δ %.2f°)',
                    isset($bestMove['pair']) ? 'compensated exchange toward nearest hosts' : 'moved a detached piece to its nearest host',
                    $bestGain),
            ]);
        }

        // ── Pass A2: POOL 2-CENTER SPLIT (iter-17, the answer key from the
        // operator's own root map). A pure pool of detached smalls (Hawaii +
        // Rhode Island + territories) is unfixable at fixed k: receivers
        // break the ceiling window and floor-clamped donors break the exact
        // landing. The standard RAISES k and splits the pool's neighborhood
        // into TWO tight pools — the Pacific pieces anchored by Alaska
        // (4.98 fr → 5 seats, no override) and Delaware+Rhode Island+Vermont.
        // Mechanized: for each pure-pool bin, gather its pieces plus nearby
        // helpers (far fragments of other bins within 50°, small ≤2.5-fr
        // members within 8° whose donors stay whole), 2-center the set at
        // its two mutually farthest pieces, repair fracs by moving boundary
        // pieces toward the light side, and adopt only when every donor
        // stays legal, Step-11 lands the budget exactly, and total spread
        // strictly improves. An earlier global greedy that clumped ALL far
        // pieces at once was order-fragile (dropping one pool stranded
        // another's donor) and over-swept 7-fr mains through the
        // all-singles rule — one pool bin per adoption is the robust form.
        $spreadOf = function (array $theBins) use ($fragmentsOf, $centroids): float {
            $g = 0.0;
            foreach ($theBins as $tb) {
                $frs2 = $fragmentsOf($tb);
                for ($f2 = 1, $fc2 = count($frs2); $f2 < $fc2; $f2++) {
                    $g += sqrt(max($this->closestApproachSq($frs2[$f2], $frs2[0], $centroids), 0.0));
                }
            }
            return $g;
        };
        for ($poolB = 0; $poolB < $k; $poolB++) {
            $frsP = $fragmentsOf($bins[$poolB]);
            if (count($frsP) < 3 || count($frsP) !== count($bins[$poolB])) continue; // pure pools only
            $S = [];   // each: ['m'=>members,'bin'=>src,'frac'=>f]
            foreach ($frsP as $fr) {
                $S[] = ['m' => $fr, 'bin' => $poolB,
                        'frac' => array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $fr))];
            }
            $near = function (array $mem) use ($S, $centroids): float {
                $d = PHP_FLOAT_MAX;
                foreach ($S as $p) {
                    $v = $this->closestApproachSq($mem, $p['m'], $centroids);
                    if ($v < $d) $d = $v;
                }
                return sqrt(max($d, 0.0));
            };
            for ($b = 0; $b < $k && count($S) < 12; $b++) {
                if ($b === $poolB) continue;
                $frsO = $fragmentsOf($bins[$b]);
                if (count($frsO) < 2) continue;
                for ($f = 1; $f < count($frsO); $f++) {
                    $d0 = sqrt(max($this->closestApproachSq($frsO[$f], $frsO[0], $centroids), 0.0));
                    if ($d0 < 10.0 || $near($frsO[$f]) > 50.0) continue;
                    $ff = array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $frsO[$f]));
                    $rem = array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $bins[$b])) - $ff;
                    if ($rem < $floorBoundary) continue;
                    $S[] = ['m' => $frsO[$f], 'bin' => $b, 'frac' => $ff];
                }
            }
            $inS = [];
            foreach ($S as $p) { foreach ($p['m'] as $m) { $inS[$m] = true; } }
            for ($b = 0; $b < $k && count($S) < 12; $b++) {
                if ($b === $poolB) continue;
                foreach ($bins[$b] as $m) {
                    if (isset($inS[$m])) continue;
                    $mf = (float) $childById[$m]->fractional_seats;
                    if ($mf > $floor / 2.0 || $near([$m]) > 12.0) continue;
                    $rem = array_values(array_filter($bins[$b], fn ($x) => $x !== $m));
                    if (empty($rem)) continue;
                    $remFrac = array_sum(array_map(fn ($x) => (float) $childById[$x]->fractional_seats, $rem));
                    if ($remFrac < $floorBoundary) continue;
                    if (count($fragmentsOf($rem)) > count($fragmentsOf($bins[$b]))) continue;
                    $S[] = ['m' => [$m], 'bin' => $b, 'frac' => $mf];
                    $inS[$m] = true;
                    if (count($S) >= 12) break;
                }
            }
            if (count($S) < 4) continue;
            $sa = 0; $sb = 1; $best = -1.0;
            for ($i = 0; $i < count($S); $i++) {
                for ($j = $i + 1; $j < count($S); $j++) {
                    $d = $this->closestApproachSq($S[$i]['m'], $S[$j]['m'], $centroids);
                    if ($d > $best) { $best = $d; $sa = $i; $sb = $j; }
                }
            }
            $A = []; $B = [];
            foreach ($S as $idx => $p) {
                $da = $this->closestApproachSq($p['m'], $S[$sa]['m'], $centroids);
                $db = $this->closestApproachSq($p['m'], $S[$sb]['m'], $centroids);
                if ($da <= $db) { $A[] = $idx; } else { $B[] = $idx; }
            }
            $fracSum = fn (array $side) => array_sum(array_map(fn ($i2) => $S[$i2]['frac'], $side));
            for ($iter = 0; $iter < count($S); $iter++) {
                $fa = $fracSum($A); $fb = $fracSum($B);
                if ($fa >= $floorBoundary && $fb >= $floorBoundary) break;
                $lightIsA = $fa < $fb;
                $heavy = $lightIsA ? $B : $A;
                $lightSeed = $lightIsA ? $sa : $sb;
                if (count($heavy) <= 1) break;
                $bestI = null; $bestD = PHP_FLOAT_MAX;
                foreach ($heavy as $hi2) {
                    if ($hi2 === $sa || $hi2 === $sb) continue;
                    $d = $this->closestApproachSq($S[$hi2]['m'], $S[$lightSeed]['m'], $centroids);
                    if ($d < $bestD) { $bestD = $d; $bestI = $hi2; }
                }
                if ($bestI === null) break;
                if ($lightIsA) {
                    $B = array_values(array_diff($B, [$bestI]));
                    $A[] = $bestI;
                } else {
                    $A = array_values(array_diff($A, [$bestI]));
                    $B[] = $bestI;
                }
            }
            // Evaluate a candidate (A,B) split fully; null on any guard.
            $tryVariant = function (array $Av, array $Bv) use (
                &$bins, &$binFracsL, $S, $fracSum, $childById, $floorBoundary, $giantThreshold, $k, $lawOk, $spreadOf
            ): ?array {
                $fav = $fracSum($Av); $fbv = $fracSum($Bv);
                if ($fav < $floorBoundary || $fav >= $giantThreshold) return null;
                if ($fbv < $floorBoundary || $fbv >= $giantThreshold) return null;
                $stripV = [];
                foreach (array_merge($Av, $Bv) as $i2) {
                    foreach ($S[$i2]['m'] as $m) { $stripV[$m] = true; }
                }
                $trialV = [];
                for ($b2 = 0; $b2 < $k; $b2++) {
                    $rem = array_values(array_filter($bins[$b2], fn ($m) => !isset($stripV[$m])));
                    if (empty($rem)) continue;
                    $remFrac = array_sum(array_map(fn ($m) => (float) $childById[$m]->fractional_seats, $rem));
                    if ($remFrac < $floorBoundary && $binFracsL[$b2] >= $floorBoundary) return null;
                    $trialV[] = $rem;
                }
                $mk = function (array $side) use ($S): array {
                    $nb = [];
                    foreach ($side as $i2) { $nb = array_merge($nb, $S[$i2]['m']); }
                    return $nb;
                };
                $trialV[] = $mk($Av);
                $trialV[] = $mk($Bv);
                if (!$lawOk($trialV)) return null;
                return [$trialV, $spreadOf($trialV)];
            };

            // Variant search: the base split, then single boundary-piece swaps,
            // then helper drop-backs (a helper returns to its donor; pool
            // pieces cannot stay — their bin is being dissolved). The exact
            // Step-11 landing turns on rounding decimals, so one small frac
            // shift usually lands what the base split misses by one.
            $spreadBefore = $spreadOf($bins);
            $adopted = null;
            $variants = [[$A, $B]];
            foreach (array_merge($A, $B) as $vi) {
                if ($vi === $sa || $vi === $sb) continue;
                if (in_array($vi, $A, true)) {
                    $variants[] = [array_values(array_diff($A, [$vi])), array_merge($B, [$vi])];
                } else {
                    $variants[] = [array_merge($A, [$vi]), array_values(array_diff($B, [$vi]))];
                }
                if ($S[$vi]['bin'] !== $poolB) {
                    $variants[] = [array_values(array_diff($A, [$vi])), array_values(array_diff($B, [$vi]))];
                }
            }
            $lawFails = 0;
            foreach ($variants as [$Av, $Bv]) {
                if (empty($Av) || empty($Bv)) continue;
                $res = $tryVariant($Av, $Bv);
                if ($res === null) { $lawFails++; continue; }
                if ($res[1] >= $spreadBefore - 1e-9) continue;
                $adopted = $res;
                break;
            }
            if ($adopted === null) {
                \Illuminate\Support\Facades\Log::info('breakRepair pool-split rejected', [
                    'legislature_id' => $legislatureId, 'pool_bin' => $poolB,
                    'variants' => count($variants), 'guard_fails' => $lawFails, 'reason' => 'no_variant']);
                continue;
            }
            $bins = $adopted[0];
            $k = count($bins);
            $binPops   = array_map(fn ($tb) => array_sum(array_map(fn ($j2) => (int) $childById[$j2]->population, $tb)), $bins);
            $binFracsL = array_map(fn ($tb) => array_sum(array_map(fn ($j2) => (float) $childById[$j2]->fractional_seats, $tb)), $bins);
            $assigned = [];
            foreach ($bins as $bi => $bj) { foreach ($bj as $jm) { $assigned[$jm] = $bi; } }
            $this->publishMassProgress($legislatureId, [
                'phase'       => 'break_repair',
                'phase_label' => sprintf('Spread repair: split a remainder pool into two tight pools (%.1f° → %.1f°, now %d districts)',
                    $spreadBefore, $adopted[1], $k),
            ]);
            break; // one restructure per scope pass
        }

        // ── Pass B: mainland re-split of still-flagged pairs ───────────────
        for ($round = 0; $round < 2; $round++) {
            $targets = $this->optimalIntegerTargets($binPops, $quotaPop, $budget, $low, $ceiling);
            if (count($targets) !== $k) break;
            $improved = false;
            for ($i = 0; $i < $k; $i++) {
                // Any multi-fragment bin qualifies for spread work — not only
                // avoidable-flagged ones (the spread law covers island-exempt
                // pieces too).
                if (count($fragmentsOf($bins[$i])) <= 1) continue;
                for ($j = 0; $j < $k; $j++) {
                    if ($j === $i || empty($bins[$j])) continue;
                    $touching = false;
                    foreach ($bins[$i] as $m) {
                        foreach ($adj[$m] ?? [] as $nb) {
                            if (($assigned[$nb] ?? -1) === $j) { $touching = true; break 2; }
                        }
                    }
                    if (!$touching) continue;
                    $union = array_merge($bins[$i], $bins[$j]);
                    if (count($union) < 4 || count($union) > 240) continue;
                    $pairBudget = (int) (($targets[$i] ?? 0) + ($targets[$j] ?? 0));
                    $parts2 = $this->canonicalPartition($pairBudget, 2, $floor, $ceiling);
                    if ($parts2 === null) continue;

                    $gapOf = function (array $members) use ($fragmentsOf, $centroids): float {
                        $frs = $fragmentsOf($members);
                        $g = 0.0;
                        for ($f = 1, $fc = count($frs); $f < $fc; $f++) {
                            $g += sqrt(max($this->closestApproachSq($frs[$f], $frs[0], $centroids), 0.0));
                        }
                        return $g;
                    };
                    $pairFlagged = (empty($avoidableFrags($bins[$i])) ? 0 : 1) + (empty($avoidableFrags($bins[$j])) ? 0 : 1);
                    $pairGapCur  = $gapOf($bins[$i]) + $gapOf($bins[$j]);
                    $comps = $fragmentsOf($union);
                    $mainland = $comps[0];
                    $satellites = array_slice($comps, 1);
                    if (count($mainland) < 4) continue;

                    $bestSplit = null; $bestFlag = $pairFlagged; $bestGapV = $pairGapCur; $bestRgV = PHP_FLOAT_MAX;
                    foreach ($this->bisectionCandidates($mainland, $childById, $adj, $centroids, $pairBudget, 2, $quotaPop, $floor, $ceiling) as $halves) {
                        if (count($halves) !== 2 || empty($halves[0]) || empty($halves[1])) continue;
                        [$hA, $hB] = $halves;
                        // Closest-approach satellite attachment (as hullRepairPass).
                        foreach ($satellites as $sc) {
                            $bestD = PHP_FLOAT_MAX; $toA = true;
                            foreach ($sc as $sm) {
                                $sx = $centroids[$sm]['x'] ?? 0.0; $sy = $centroids[$sm]['y'] ?? 0.0;
                                foreach ([[true, $hA], [false, $hB]] as [$isA, $half]) {
                                    foreach ($half as $hm) {
                                        $dx = $sx - ($centroids[$hm]['x'] ?? 0.0);
                                        $dy = $sy - ($centroids[$hm]['y'] ?? 0.0);
                                        $d = $dx * $dx + $dy * $dy;
                                        if ($d < $bestD) { $bestD = $d; $toA = $isA; }
                                    }
                                }
                            }
                            if ($toA) { $hA = array_merge($hA, $sc); } else { $hB = array_merge($hB, $sc); }
                        }
                        $fracA = 0.0;
                        foreach ($hA as $a) { $fracA += (float) $childById[$a]->fractional_seats; }
                        $fracB = 0.0;
                        foreach ($hB as $b2) { $fracB += (float) $childById[$b2]->fractional_seats; }
                        if (!$windowOk($fracA, min($binFracsL[$i], $binFracsL[$j]))) continue;
                        if (!$windowOk($fracB, min($binFracsL[$i], $binFracsL[$j]))) continue;
                        // The law, on the full trial configuration: exact landing
                        // + max band (the avg band is deliberately not enforced
                        // here — the standard pays up to ~6% avg for a whole
                        // mainland, contiguity > deviation).
                        $savedI = $bins[$i]; $savedJ = $bins[$j];
                        $bins[$i] = $hA; $bins[$j] = $hB;
                        $trialOk = $lawOk($bins);
                        $bins[$i] = $savedI; $bins[$j] = $savedJ;
                        if (!$trialOk) continue;
                        $flagA = empty($avoidableFrags($hA)) ? 0 : 1;
                        $flagB = empty($avoidableFrags($hB)) ? 0 : 1;
                        $flag  = $flagA + $flagB;
                        if ($flag > $bestFlag) continue;
                        $gap = $gapOf($hA) + $gapOf($hB);
                        $rg = 0.0;
                        foreach ([$hA, $hB] as $half) {
                            $M = 0.0; $sx = 0.0; $sy = 0.0; $sx2 = 0.0; $sy2 = 0.0;
                            foreach ($half as $hm) {
                                $p = (float) $childById[$hm]->population;
                                $x = $centroids[$hm]['x'] ?? 0.0; $y = $centroids[$hm]['y'] ?? 0.0;
                                $M += $p; $sx += $p * $x; $sy += $p * $y; $sx2 += $p * $x * $x; $sy2 += $p * $y * $y;
                            }
                            if ($M > 0) $rg += ($sx2 + $sy2) / $M - ($sx * $sx + $sy * $sy) / ($M * $M);
                        }
                        // Selection: fewest flags, then tightest spread (the
                        // 2026-08-23 spread law), then Rg².
                        if ($flag < $bestFlag
                            || ($flag === $bestFlag && $gap < $bestGapV - 1e-9)
                            || ($flag === $bestFlag && abs($gap - $bestGapV) <= 1e-9 && $bestSplit !== null && $rg < $bestRgV)) {
                            $bestFlag = $flag; $bestGapV = $gap; $bestRgV = $rg; $bestSplit = [$hA, $hB];
                        }
                    }
                    if ($bestSplit !== null
                        && ($bestFlag < $pairFlagged || $bestGapV < $pairGapCur - 1e-9)) {
                        [$hA, $hB] = $bestSplit;
                        $bins[$i] = array_values($hA);
                        $bins[$j] = array_values($hB);
                        foreach ($hA as $m) { $assigned[$m] = $i; }
                        foreach ($hB as $m) { $assigned[$m] = $j; }
                        $binPops[$i]  = array_sum(array_map(fn ($jm) => (int) $childById[$jm]->population, $hA));
                        $binPops[$j]  = array_sum(array_map(fn ($jm) => (int) $childById[$jm]->population, $hB));
                        $binFracsL[$i] = array_sum(array_map(fn ($jm) => (float) $childById[$jm]->fractional_seats, $hA));
                        $binFracsL[$j] = array_sum(array_map(fn ($jm) => (float) $childById[$jm]->fractional_seats, $hB));
                        $improved = true;
                        $this->publishMassProgress($legislatureId, [
                            'phase'       => 'break_repair',
                            'phase_label' => sprintf('Break repair: re-split districts %d+%d (pair flags %d→%d)', $i + 1, $j + 1, $pairFlagged, $bestFlag),
                        ]);
                    }
                }
            }
            if (!$improved) break;
        }

        return $bins;
    }

    /**
     * Hull repair on the final drawing (Good Maps, 2026-08-23). The in-loop
     * shape currency (cut length) anticorrelates with the REPORTED compactness
     * metric (convex hull ratio) on concave/coastal scopes — iter-5's shorter
     * cuts dropped Ukraine .738 → .662 and West Java .792 → .677. One bounded
     * round over the final bins: per touching pair, the incumbent split
     * defends against the cut-best and Rg²-best legal candidates from the
     * pair's 12-direction bisection sweep; the challengers are measured with
     * recomputeDistrict's EXACT hull formula (two-tier simplify + cache →
     * union → area/hull-area), so the pass optimizes the reported number
     * itself. Adoption needs a strictly better pair-mean hull ratio (or equal
     * hull with shorter cut) under the standing guards. 2-3 PostGIS union
     * calls per pair, final config only.
     */
    private function hullRepairPass(
        array $bins,
        array $childById,
        array $adj,
        array $centroids,
        string $legislatureId,
        int   $budget,
        int   $floor,
        int   $ceiling,
        float $giantThreshold,
        float $floorBoundary
    ): array {
        $bins = array_values(array_filter($bins, fn ($b) => !empty($b)));
        $k = count($bins);
        if ($k < 2 || $budget <= 0 || empty($this->borderLen)) return $bins;
        // THE SCOPE GATE (2026-09-02, the composite planner cost): the member
        // cap comparatorPolishPass applies. Above it the pass returns the bins
        // untouched — its per-pair cost (12 bisections, the swap grid, a
        // PostGIS union + hull per challenger) is paid on every touching
        // pair, and the standard maps' hull wins live in the small bisected
        // scopes, not in 150+ member roots.
        $memberCount = array_sum(array_map('count', $bins));
        $this->stepNote('step8c.hullrepair', ['members' => $memberCount, 'member_cap' => self::POLISH_MEMBER_CAP]);
        if ($memberCount > self::POLISH_MEMBER_CAP) return $bins;
        $swapCapMax = 0;

        $binPops  = array_map(fn ($b) => array_sum(array_map(fn ($j) => (int) $childById[$j]->population, $b)), $bins);
        $totalPop = array_sum($binPops);
        if ($totalPop <= 0) return $bins;
        $quotaPop = $totalPop / $budget;

        $assigned = [];
        foreach ($bins as $bi => $bj) { foreach ($bj as $jm) { $assigned[$jm] = $bi; } }

        $low     = ($budget >= $k * $floor) ? $floor : 1;
        $targets = $this->optimalIntegerTargets($binPops, $quotaPop, $budget, $low, $ceiling);
        if (count($targets) !== $k) return $bins;

        // p90×16 edge cap, same recipe as the expansion passes.
        $dists = [];
        foreach ($assigned as $jid => $_) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($assigned[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                $dists[] = $dx * $dx + $dy * $dy;
            }
        }
        sort($dists);
        $p90 = max(0, (int) floor(count($dists) * 0.90) - 1);
        $maxEdgeDistSq = !empty($dists) ? $dists[$p90] * 16.0 : PHP_FLOAT_MAX;

        $blOf = fn (string $a, string $b): float =>
            $this->borderLen[$a . '|' . $b] ?? $this->borderLen[$b . '|' . $a] ?? 0.0;

        $pairCut = function (array $A, array $B) use ($adj, $blOf): float {
            $bSet = array_flip($B);
            $cut  = 0.0;
            foreach ($A as $a) {
                foreach ($adj[$a] ?? [] as $nb) {
                    if (isset($bSet[$nb])) $cut += $blOf((string) $a, (string) $nb);
                }
            }
            return $cut;
        };
        $pairRg = function (array $A, array $B) use ($childById, $centroids): float {
            $rg = 0.0;
            foreach ([$A, $B] as $half) {
                $M = 0.0; $sx = 0.0; $sy = 0.0; $sx2 = 0.0; $sy2 = 0.0;
                foreach ($half as $jm) {
                    $p = (float) $childById[$jm]->population;
                    $x = $centroids[$jm]['x'] ?? 0.0;
                    $y = $centroids[$jm]['y'] ?? 0.0;
                    $M += $p; $sx += $p * $x; $sy += $p * $y;
                    $sx2 += $p * $x * $x; $sy2 += $p * $y * $y;
                }
                if ($M > 0) $rg += ($sx2 + $sy2) / $M - ($sx * $sx + $sy * $sy) / ($M * $M);
            }
            return $rg;
        };

        $pairsSeen = 0;
        for ($i = 0; $i < $k; $i++) {
            for ($j = $i + 1; $j < $k; $j++) {
                if (empty($bins[$i]) || empty($bins[$j])) continue;
                $touching = false;
                foreach ($bins[$i] as $m) {
                    foreach ($adj[$m] ?? [] as $nb) {
                        if (($assigned[$nb] ?? -1) === $j) { $touching = true; break 2; }
                    }
                }
                if (!$touching) continue;
                $union = array_merge($bins[$i], $bins[$j]);
                $n = count($union);
                if ($n < 4 || $n > 240) continue;
                $pairBudget = (int) ($targets[$i] + $targets[$j]);
                $parts2 = $this->canonicalPartition($pairBudget, 2, $floor, $ceiling);
                if ($parts2 === null) continue;

                // SATELLITE-AWARE bisection (iter-7 fix): island-carrying pairs
                // froze in iter-6 — any half holding a detached member failed
                // connectedSet, so every challenger was illegal and the
                // incumbent won by default (France, Spain, Philippines, Canada,
                // Russia, Ukraine's Crimea edge, the whole class). Mirror the
                // engine's own island doctrine (round-9 accounting, Draft-6
                // attach-after-scoring): bisect the union's MAINLAND, re-attach
                // each detached component to the closest half, and exempt
                // satellites from the connectivity test — the same exemption
                // the reported is_contiguous stat gives real islands.
                $unionSet = array_flip($union);
                $seenU    = [];
                $comps    = [];
                foreach ($union as $start) {
                    if (isset($seenU[$start])) continue;
                    $comp = []; $queue = [$start]; $qh = 0; $seenU[$start] = true;
                    while (isset($queue[$qh])) {
                        $cur = $queue[$qh++];
                        $comp[] = $cur;
                        foreach ($adj[$cur] ?? [] as $nb) {
                            if (!isset($unionSet[$nb]) || isset($seenU[$nb])) continue;
                            $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                            $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                            if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                            $seenU[$nb] = true;
                            $queue[] = $nb;
                        }
                    }
                    $comps[] = $comp;
                }
                usort($comps, fn ($a, $b) => count($b) <=> count($a));
                $mainland   = $comps[0];
                $satellites = array_slice($comps, 1);
                if (count($mainland) < 4) continue;
                $satSet = [];
                foreach ($satellites as $sc) { foreach ($sc as $sm) { $satSet[$sm] = true; } }

                $attach = function (array $hA, array $hB) use ($satellites, $centroids): array {
                    foreach ($satellites as $sc) {
                        $bestD = PHP_FLOAT_MAX; $toA = true;
                        foreach ($sc as $sm) {
                            $sx = $centroids[$sm]['x'] ?? 0.0; $sy = $centroids[$sm]['y'] ?? 0.0;
                            foreach ([[true, $hA], [false, $hB]] as [$isA, $half]) {
                                foreach ($half as $hm) {
                                    $dx = $sx - ($centroids[$hm]['x'] ?? 0.0);
                                    $dy = $sy - ($centroids[$hm]['y'] ?? 0.0);
                                    $d = $dx * $dx + $dy * $dy;
                                    if ($d < $bestD) { $bestD = $d; $toA = $isA; }
                                }
                            }
                        }
                        if ($toA) { $hA = array_merge($hA, $sc); } else { $hB = array_merge($hB, $sc); }
                    }
                    return [$hA, $hB];
                };

                $legal = function (array $A, array $B) use ($childById, $parts2, $quotaPop, $floorBoundary, $giantThreshold, $adj, $centroids, $maxEdgeDistSq, $satSet): bool {
                    $popA = 0.0; $fracA = 0.0;
                    foreach ($A as $a) { $popA += (float) $childById[$a]->population; $fracA += (float) $childById[$a]->fractional_seats; }
                    $popB = 0.0; $fracB = 0.0;
                    foreach ($B as $b) { $popB += (float) $childById[$b]->population; $fracB += (float) $childById[$b]->fractional_seats; }
                    if ($fracA < $floorBoundary || $fracA >= $giantThreshold) return false;
                    if ($fracB < $floorBoundary || $fracB >= $giantThreshold) return false;
                    $pBig = max($parts2) * $quotaPop; $pSmall = min($parts2) * $quotaPop;
                    $tA = $popA >= $popB ? $pBig : $pSmall;
                    $tB = $popA >= $popB ? $pSmall : $pBig;
                    if (abs($popA - $tA) / max($tA, 1.0) > 0.025) return false;
                    if (abs($popB - $tB) / max($tB, 1.0) > 0.025) return false;
                    // Connectivity judged on the mainland part only — attached
                    // satellites are the lawful island exemption.
                    $mA = array_values(array_filter($A, fn ($x) => !isset($satSet[$x])));
                    $mB = array_values(array_filter($B, fn ($x) => !isset($satSet[$x])));
                    if (empty($mA) || empty($mB)) return false;
                    if (!$this->connectedSet($mA, $adj, $centroids, $maxEdgeDistSq)) return false;
                    if (!$this->connectedSet($mB, $adj, $centroids, $maxEdgeDistSq)) return false;
                    return true;
                };

                // Cheap pre-rank of the sweeps: cut-best plus the top-3 by Rg²
                // (Rg² tracks hull compactness far better than cut — iter-6
                // trimmed to two challengers and dropped hull winners).
                $bestCut = null; $bestCutV = PHP_FLOAT_MAX;
                $rgRank  = [];
                foreach ($this->bisectionCandidates($mainland, $childById, $adj, $centroids, $pairBudget, 2, $quotaPop, $floor, $ceiling) as $halves) {
                    if (count($halves) !== 2 || empty($halves[0]) || empty($halves[1])) continue;
                    [$fA, $fB] = $attach($halves[0], $halves[1]);
                    if (!$legal($fA, $fB)) continue;
                    $cv = $pairCut($fA, $fB);
                    if ($cv < $bestCutV) { $bestCutV = $cv; $bestCut = [$fA, $fB]; }
                    $rgRank[] = ['rg' => $pairRg($fA, $fB), 'halves' => [$fA, $fB]];
                }

                // 1:1 swap variants of the INCUMBENT halves (the Ukraine
                // Poltava class, operator walk 2026-08-23: "could easily have
                // been swapped with Chernihiv or Cherkasy … and it wouldn't
                // force a stringy case"): straight-line sweeps never generate
                // a single-member trade, so the hull vote never saw it.
                $iBorderH = [];
                foreach ($bins[$i] as $bc) {
                    foreach ($adj[$bc] ?? [] as $nb) {
                        if (($assigned[$nb] ?? -1) === $j) { $iBorderH[] = $bc; break; }
                    }
                }
                $jBorderH = [];
                foreach ($bins[$j] as $bd) {
                    foreach ($adj[$bd] ?? [] as $nb) {
                        if (($assigned[$nb] ?? -1) === $i) { $jBorderH[] = $bd; break; }
                    }
                }
                // THE SWAP CAP (2026-09-02): the 1:1 swap grid is bounded per
                // side by min(HULL_SWAP_CAP, ceil(sqrt(n))) for the pair's n
                // members — a 16-member pair tries 4x4, a 240-member pair the
                // full 16x16. Border members keep their bin order, so the cap
                // is deterministic. The cap used is recorded beside the timers.
                $swapCap    = min(self::HULL_SWAP_CAP, (int) ceil(sqrt($n)));
                $swapCapMax = max($swapCapMax, $swapCap);
                foreach (array_slice($iBorderH, 0, $swapCap) as $sc) {
                    foreach (array_slice($jBorderH, 0, $swapCap) as $sd) {
                        $vA = array_values(array_filter($bins[$i], fn ($x) => $x !== $sc));
                        $vA[] = $sd;
                        $vB = array_values(array_filter($bins[$j], fn ($x) => $x !== $sd));
                        $vB[] = $sc;
                        if (!$legal($vA, $vB)) continue;
                        $cv = $pairCut($vA, $vB);
                        if ($cv < $bestCutV) { $bestCutV = $cv; $bestCut = [$vA, $vB]; }
                        $rgRank[] = ['rg' => $pairRg($vA, $vB), 'halves' => [$vA, $vB]];
                    }
                }
                if ($bestCut === null && empty($rgRank)) continue;
                usort($rgRank, fn ($a, $b) => $a['rg'] <=> $b['rg']);
                $challengers = [$bestCut];
                foreach (array_slice($rgRank, 0, 3) as $rr) { $challengers[] = $rr['halves']; }

                if (++$pairsSeen % 8 === 1) {
                    $this->publishMassProgress($legislatureId, [
                        'phase'       => 'hull_repair',
                        'phase_label' => sprintf('Hull repair: pair %d (districts %d+%d)', $pairsSeen, $i + 1, $j + 1),
                    ]);
                }

                $curHull = $this->pairHullMean($bins[$i], $bins[$j]);
                if ($curHull === null) continue;
                $curSig  = $this->pairSig($bins[$i], $bins[$j]);
                $best = ['halves' => null, 'hull' => $curHull, 'cut' => $pairCut($bins[$i], $bins[$j])];
                $tried = [$curSig => true];
                foreach ($challengers as $cand) {
                    if ($cand === null) continue;
                    $sig = $this->pairSig($cand[0], $cand[1]);
                    if (isset($tried[$sig])) continue;
                    $tried[$sig] = true;
                    $h = $this->pairHullMean($cand[0], $cand[1]);
                    if ($h === null) continue;
                    $cv = $pairCut($cand[0], $cand[1]);
                    if ($h > $best['hull'] + 1e-9
                        || (abs($h - $best['hull']) <= 1e-9 && $cv < $best['cut'] - 1e-12)) {
                        $best = ['halves' => $cand, 'hull' => $h, 'cut' => $cv];
                    }
                }

                if ($best['halves'] !== null) {
                    [$hA, $hB] = $best['halves'];
                    $bins[$i] = array_values($hA);
                    $bins[$j] = array_values($hB);
                    foreach ($hA as $m) { $assigned[$m] = $i; }
                    foreach ($hB as $m) { $assigned[$m] = $j; }
                    $binPops[$i] = array_sum(array_map(fn ($jm) => (int) $childById[$jm]->population, $hA));
                    $binPops[$j] = array_sum(array_map(fn ($jm) => (int) $childById[$jm]->population, $hB));
                }
            }
        }
        $this->stepNote('step8c.hullrepair', ['pairs' => $pairsSeen, 'swap_cap_max' => $swapCapMax]);

        return $bins;
    }

    /**
     * Comparator polish on the final drawing (Good Maps, 2026-08-23; the
     * closing pass). After the repair passes win contiguity and compactness,
     * deviation — the last-ranked count — often carries residue the repairs
     * spent but no longer need. Greedy ascent on scoreRank ITSELF: a border
     * single move or 1:1 exchange is adopted only when the FULL rank vector
     * strictly improves under scoreBeats — so a fit gain (raw deviation,
     * key 11) goes through only when every higher key (drift, bands, breaks,
     * fragment bands, spread excess, cut, necks, Rg²) holds or improves.
     * No new constants, no new trade rules: the comparator is the law and
     * this pass simply climbs it. Skipped on very large scopes (the Earth
     * root already lands fit BELOW the standard; the residue lives in the
     * small bisected scopes where trials are cheap).
     */
    private function comparatorPolishPass(
        array $bins,
        array $childById,
        array $adj,
        array $centroids,
        int   $budget,
        int   $floor,
        int   $ceiling,
        float $floorBoundary
    ): array {
        $bins = array_values(array_filter($bins, fn ($b) => !empty($b)));
        $k = count($bins);
        $members = array_merge(...($bins ?: [[]]));
        if ($k < 2 || $budget <= 0 || count($members) > self::POLISH_MEMBER_CAP) return $bins;

        $totalPop = array_sum(array_map(fn ($j) => (float) $childById[$j]->population, $members));
        if ($totalPop <= 0) return $bins;

        $assigned = [];
        foreach ($bins as $bi => $bj) { foreach ($bj as $jm) { $assigned[$jm] = $bi; } }

        $scoreOf = fn (array $b) => $this->scoreConfiguration($b, $childById, $adj, $totalPop, $budget, $floor, $ceiling, $floorBoundary);
        $cur = $scoreOf($bins);

        // Avoidable-flag guard (iter-11 lesson): fit moves flipped the
        // REPORTED contiguity in ways the in-memory score cannot see (Earth
        // gave back 19 → 21 clusters). Same fragment/avoidability logic the
        // break repair uses; a polish adoption may never raise it.
        $dists = [];
        foreach ($assigned as $jid => $_) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($assigned[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                $dists[] = $dx * $dx + $dy * $dy;
            }
        }
        sort($dists);
        $p90 = max(0, (int) floor(count($dists) * 0.90) - 1);
        $maxEdgeDistSq = !empty($dists) ? $dists[$p90] * 16.0 : PHP_FLOAT_MAX;
        $flaggedOf = function (array $trialBins) use ($adj, $centroids, $maxEdgeDistSq, &$assigned): int {
            $n = 0;
            foreach ($trialBins as $tb) {
                if (count($tb) <= 1) continue;
                $set = array_flip($tb);
                $seen = []; $frags = [];
                foreach ($tb as $start) {
                    if (isset($seen[$start])) continue;
                    $frag = []; $queue = [$start]; $qh = 0; $seen[$start] = true;
                    while (isset($queue[$qh])) {
                        $curN = $queue[$qh++];
                        $frag[] = $curN;
                        foreach ($adj[$curN] ?? [] as $nb) {
                            if (!isset($set[$nb]) || isset($seen[$nb])) continue;
                            $dx = ($centroids[$curN]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                            $dy = ($centroids[$curN]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                            if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                            $seen[$nb] = true;
                            $queue[] = $nb;
                        }
                    }
                    $frags[] = $frag;
                }
                if (count($frags) <= 1) continue;
                usort($frags, fn ($a, $b) => count($b) <=> count($a));
                for ($f = 1, $fc = count($frags); $f < $fc; $f++) {
                    $hasEdge = false;
                    foreach ($frags[$f] as $m) {
                        foreach ($adj[$m] ?? [] as $nb) {
                            if (isset($assigned[$nb])) { $hasEdge = true; break 2; }
                        }
                    }
                    if ($hasEdge) { $n++; break; }
                }
            }
            return $n;
        };
        $curFlagged = $flaggedOf($bins);

        $iter = 0;
        $iterMax = min(count($members) * 2, 120);
        do {
            $bestBins = null; $bestScore = null;
            for ($i = 0; $i < $k; $i++) {
                if (count($bins[$i]) <= 1) continue;
                for ($j = 0; $j < $k; $j++) {
                    if ($j === $i || empty($bins[$j])) continue;
                    $iBorder = [];
                    foreach ($bins[$i] as $bc) {
                        foreach ($adj[$bc] ?? [] as $nb) {
                            if (($assigned[$nb] ?? -1) === $j) { $iBorder[] = $bc; break; }
                        }
                    }
                    if (empty($iBorder)) continue;
                    $iBorder = array_slice($iBorder, 0, 24);

                    $trials = [];
                    foreach ($iBorder as $c) {
                        $trials[] = [[$c => $j]];
                    }
                    if ($j > $i) {
                        $jBorder = [];
                        foreach ($bins[$j] as $bd) {
                            foreach ($adj[$bd] ?? [] as $nb) {
                                if (($assigned[$nb] ?? -1) === $i) { $jBorder[] = $bd; break; }
                            }
                        }
                        foreach ($iBorder as $c) {
                            foreach (array_slice($jBorder, 0, 24) as $dJ) {
                                $trials[] = [[$c => $j, $dJ => $i]];
                            }
                        }
                    }

                    foreach ($trials as [$moves]) {
                        $trial = $bins;
                        foreach ($moves as $mJid => $to) {
                            $from = $assigned[$mJid];
                            $trial[$from] = array_values(array_filter($trial[$from], fn ($x) => $x !== $mJid));
                            $trial[$to][] = $mJid;
                        }
                        $emptied = false;
                        foreach ($moves as $mJid => $to) {
                            if (empty($trial[$assigned[$mJid]])) { $emptied = true; break; }
                        }
                        if ($emptied) continue;
                        $ts = $scoreOf($trial);
                        // FIT-RECOVERY ONLY (iter-10 lesson): unconstrained
                        // ascent kept trading deviation UP the vector for more
                        // compactness (Earth fit 40 → 53 and the contiguity
                        // edge slipped) — the comparator lawfully prefers that,
                        // but this pass exists to claw back the LAST count, not
                        // to keep spending it. Adopt only when deviation
                        // strictly improves AND the full vector does not worsen.
                        if (($ts['avg_deviation_pct'] ?? 99.0) >= ($cur['avg_deviation_pct'] ?? 99.0) - 1e-9) continue;
                        if ($this->scoreBeats($cur, $ts)) continue;
                        if ($flaggedOf($trial) > $curFlagged) continue;
                        if ($bestScore === null
                            || (($ts['avg_deviation_pct'] ?? 99.0) < ($bestScore['avg_deviation_pct'] ?? 99.0))) {
                            $bestBins = $trial; $bestScore = $ts;
                        }
                    }
                }
            }
            if ($bestBins !== null) {
                $bins = $bestBins;
                $cur  = $bestScore;
                $assigned = [];
                foreach ($bins as $bi => $bj) { foreach ($bj as $jm) { $assigned[$jm] = $bi; } }
                $curFlagged = $flaggedOf($bins);
            }
            $iter++;
        } while ($bestBins !== null && $iter < $iterMax);

        return $bins;
    }

    /** Orientation-free signature of a 2-way split (for dedupe in hullRepairPass). */
    private function pairSig(array $A, array $B): string
    {
        $a = $A; $b = $B;
        sort($a); sort($b);
        $sa = implode(',', $a);
        $sb = implode(',', $b);

        return strcmp($sa, $sb) <= 0 ? md5($sa . '||' . $sb) : md5($sb . '||' . $sa);
    }

    /**
     * Mean convex-hull ratio of two member sets, by recomputeDistrict's EXACT
     * formula (two-tier simplify + jurisdiction_simplified cache → union →
     * area / hull area) so hullRepairPass optimizes the reported stat itself.
     */
    private function pairHullMean(array $A, array $B): ?float
    {
        if (empty($A) || empty($B)) return null;

        // SHAPE RECALL (operator order 2026-08-30): each half's hull ratio
        // is a pure function of its member set. Both halves cached — zero
        // geometry work. Misses compute as before and are remembered as
        // DRAFTS (kept=false), purged at every sweep's end per the
        // operator's rule.
        $fpA = $this->shapeFingerprint($A);
        $fpB = $this->shapeFingerprint($B);
        $ca = $this->shapeStatsLookup($fpA);
        $cb = $this->shapeStatsLookup($fpB);
        if ($ca?->convex_hull_ratio !== null && $cb?->convex_hull_ratio !== null) {
            return ((float) $ca->convex_hull_ratio + (float) $cb->convex_hull_ratio) / 2.0;
        }

        $aStr = '{' . implode(',', $A) . '}';
        $bStr = '{' . implode(',', $B) . '}';
        try {
            $row = DB::selectOne("
                WITH ga AS (
                    SELECT COALESCE(s.geom,
                               CASE
                                   WHEN ST_NPoints(j.geom) > 1000000 THEN ST_MakeValid(ST_Simplify(j.geom, 0.01))
                                   WHEN ST_NPoints(j.geom) > 50000  THEN ST_MakeValid(ST_Simplify(j.geom, 0.001))
                                   ELSE ST_MakeValid(j.geom)
                               END) AS geom
                    FROM jurisdictions j
                    LEFT JOIN jurisdiction_simplified s ON s.jurisdiction_id = j.id
                    WHERE j.id = ANY(:a::uuid[]) AND j.geom IS NOT NULL AND j.deleted_at IS NULL
                ),
                ua AS (SELECT ST_MakeValid(ST_Union(geom)) AS geom FROM ga),
                gb AS (
                    SELECT COALESCE(s.geom,
                               CASE
                                   WHEN ST_NPoints(j.geom) > 1000000 THEN ST_MakeValid(ST_Simplify(j.geom, 0.01))
                                   WHEN ST_NPoints(j.geom) > 50000  THEN ST_MakeValid(ST_Simplify(j.geom, 0.001))
                                   ELSE ST_MakeValid(j.geom)
                               END) AS geom
                    FROM jurisdictions j
                    LEFT JOIN jurisdiction_simplified s ON s.jurisdiction_id = j.id
                    WHERE j.id = ANY(:b::uuid[]) AND j.geom IS NOT NULL AND j.deleted_at IS NULL
                ),
                ub AS (SELECT ST_MakeValid(ST_Union(geom)) AS geom FROM gb)
                SELECT
                    (SELECT ST_Area(geom) / NULLIF(ST_Area(ST_ConvexHull(geom)), 0) FROM ua) AS ra,
                    (SELECT ST_Area(geom) / NULLIF(ST_Area(ST_ConvexHull(geom)), 0) FROM ub) AS rb
            ", ['a' => $aStr, 'b' => $bStr]);
        } catch (\Throwable $e) {
            return null; // reflection-driven tests / degenerate geometry — pass stays inert
        }
        if ($row === null || $row->ra === null || $row->rb === null) return null;

        $this->shapeStatsStore($fpA, (float) $row->ra, null, null, kept: false);
        $this->shapeStatsStore($fpB, (float) $row->rb, null, null, kept: false);

        return ((float) $row->ra + (float) $row->rb) / 2.0;
    }

    private function scoreConfiguration(
        array $bins,
        array $childById,
        array $adj,
        float $totalBinPop,
        int   $nonGiantBudget,
        int   $floor,
        int   $ceiling,
        float $floorBoundary
    ): array {
        $binCount      = count($bins);
        $binQuota      = $totalBinPop / max($nonGiantBudget, 1);
        // Dominant-atom fix (2026-08-26): nearest everywhere, so candidates
        // whose lawful landing includes a floor_override district (9+1 on a
        // 10 budget) score drift 0 and can WIN — the old clamp made every
        // arrangement of a dominant-atom scope drift identically, blinding
        // the exactness key.

        // Simulate the SEATING LAW in-memory (operator ruling 2026-07-13,
        // mirrors Step 11 exactly): each bin rounds to NEAREST independently,
        // clamped to the constitutional floor/ceiling — no total-forcing loop.
        // Deviations below are computed against these seats, so a partition
        // whose districts miss whole multiples is punished through the balance
        // keys: the comparator itself steers the generators toward
        // whole-multiple drawing instead of a redistribution loop hiding the
        // miss ("the rounding takes place in … the district drawing phase").
        $binPops  = array_map(
            fn($b) => array_sum(array_map(fn($jid) => (int) $childById[$jid]->population, $b)),
            $bins
        );
        $binSeats = $this->nearestSeatsWithSubFloorLifts($binPops, $binQuota, $nonGiantBudget, $floor, $ceiling);

        // Seat drift: |Σ nearest-rounded seats − pool budget|. The operator's
        // exactness rule (ruling 2026-07-13, the Draft-9 undercount): "generated
        // outcomes that dont arrive at the parent seat budget are excluded …
        // another configuration needs to be considered when generating." The
        // drawing must land the budget; rounding never forces it. scoreRank()
        // ranks this FIRST, so a drifted configuration can never beat ANY
        // budget-exact one — it survives only when no exact drawing exists
        // (indivisible-atom scopes), shipping closest-possible under the
        // undercount flag.
        $seatDrift = abs(array_sum($binSeats) - $nonGiantBudget);

        // Compute per-bin deviation percentages
        $deviations = [];
        foreach ($bins as $i => $binJids) {
            $pop   = $binPops[$i];
            $seats = $binSeats[$i];
            if ($seats <= 0 || $binQuota <= 0) { $deviations[] = 0.0; continue; }
            $deviations[] = abs($pop / $seats - $binQuota) / $binQuota * 100;
        }

        // Uniform Political Diversity — average Droop entry threshold across the
        // districts (lower = more diverse). A district of s seats has a Droop
        // threshold of 1/(s+1); larger magnitudes clear at a lower threshold, so
        // more factions win representation (more proportional → more diverse).
        // Averaging per district rewards larger districts AND punishes a lone
        // small outlier — a 3-seat district sits at 1/4, dragging the mean up far
        // more than the convex curve gives back — so the single scalar captures
        // "maximise political diversity, accounting for spread". This REPLACES the
        // former seat-variance uniformity proxy: for a 61-seat budget it now
        // prefers 5×9+2×8 (avg ≈ 0.103) over 9×6+1×7 (avg ≈ 0.141) — bigger
        // districts, lower thresholds, more diversity.
        $droopSum = 0.0;
        foreach ($binSeats as $s) {
            $droopSum += 1.0 / ($s + 1);
        }
        $avgDroopThreshold = $binCount > 0 ? $droopSum / $binCount : 1.0;

        // Reps-per-district equality: the spread of the simulated seat vector.
        // 6/6/6 → 0; 7/6/5 → 2. Ranked above compactness by scoreRank().
        $seatSpread = $binCount > 0 ? max($binSeats) - min($binSeats) : 0;

        // Spread EXCESS over this k's own canonical partition (Good Maps retune,
        // operator order 2026-08-23 — "arrive as close to my maps as possible or
        // Better on all counts"). budget % k ≠ 0 makes spread 1 an arithmetic
        // NECESSITY at that k, not a quality defect — raw spread punished every
        // k whose canonical mix is uneven and short-circuited the across-k
        // choice toward thin plans (the Texas specimen: 10×5 beat the operator's
        // 9+9+8+8+8+8 on raw spread alone, against a 2.3× cut-length cost, 12
        // necks and a worse Droop threshold). Excess preserves the within-k
        // doctrine byte-intact: a non-canonical mix at the same k still carries
        // its full penalty (7/6/5 where 6/6/6 exists → excess 2). No legal
        // canonical at this k (drifted / satellite-adjusted budgets) → excess
        // falls back to the raw spread.
        $canonForSpread   = $this->canonicalPartition($nonGiantBudget, $binCount, $floor, $ceiling);
        $seatSpreadExcess = $canonForSpread !== null
            ? max(0, $seatSpread - (max($canonForSpread) - min($canonForSpread)))
            : $seatSpread;

        // In-memory contiguity: BFS reachability within each bin using the adjacency graph.
        // Apply the same distance-based false-positive filter used in geographicSeedExpansion:
        // ignore adjacency edges whose centroid distance exceeds 4× the 90th-percentile edge
        // length for this component.  Without this, a false-positive long-distance edge in the
        // adjacency table lets two disconnected halves appear "reachable" and hides the
        // non-contiguous configuration from the scorer — causing it to win the competition.
        // Centroids are available as centroid_x / centroid_y on each $childById entry.
        $allJids      = array_merge(...$bins);
        $jidInComp    = array_flip($allJids);
        $scAdjDistsSq = [];
        foreach ($allJids as $jid) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($jidInComp[$nb])) continue;
                $dx = ($childById[$jid]->centroid_x ?? 0.0) - ($childById[$nb]->centroid_x ?? 0.0);
                $dy = ($childById[$jid]->centroid_y ?? 0.0) - ($childById[$nb]->centroid_y ?? 0.0);
                $scAdjDistsSq[] = $dx * $dx + $dy * $dy;
            }
        }
        sort($scAdjDistsSq);
        $scP90Idx        = max(0, (int) floor(count($scAdjDistsSq) * 0.90) - 1);
        $scMaxEdgeDistSq = !empty($scAdjDistsSq) ? $scAdjDistsSq[$scP90Idx] * 16.0 : PHP_FLOAT_MAX;

        // Average radius of gyration² (compactness proxy, lower = more compact).
        // Computed in-memory using centroid_x/y; no PostGIS required.
        // Formula: Rg²_i = (Sx2+Sy2)/M − (Sx²+Sy²)/M²  where M=total pop, Sx=sum(pop×lon), etc.
        $totalRgSq = 0.0;
        foreach ($bins as $i => $binJids) {
            $M = (float) $binPops[$i];
            if ($M <= 0.0) continue;
            $sx = 0.0; $sy = 0.0; $sx2 = 0.0; $sy2 = 0.0;
            foreach ($binJids as $jid) {
                $p  = (float) $childById[$jid]->population;
                $x  = $childById[$jid]->centroid_x ?? 0.0;
                $y  = $childById[$jid]->centroid_y ?? 0.0;
                $sx  += $p * $x;   $sy  += $p * $y;
                $sx2 += $p * $x * $x; $sy2 += $p * $y * $y;
            }
            $totalRgSq += ($sx2 + $sy2) / $M - ($sx * $sx + $sy * $sy) / ($M * $M);
        }
        $avgRgSq = $binCount > 0 ? $totalRgSq / $binCount : 0.0;

        // Contiguity + fragment proximity. Each bin's members are decomposed into
        // connected fragments (distance-filtered BFS). A bin with >1 fragment counts as
        // non-contiguous, and every fragment beyond the largest contributes its
        // closest-approach distance to the largest fragment — the operator's "keep the
        // non-contiguous pieces as close together as I can", made scoreable.
        $nonContiguousCount = 0;
        $fragmentGap        = 0.0;
        $binFragCounts      = [];
        foreach ($bins as $bIdx => $binJids) {
            if (count($binJids) <= 1) continue; // single-member bins are trivially contiguous
            $binSet    = array_flip($binJids);
            $seen      = [];
            $fragments = [];
            foreach ($binJids as $start) {
                if (isset($seen[$start])) continue;
                $frag         = [];
                $queue        = [$start];
                $qh           = 0;
                $seen[$start] = true;
                while (isset($queue[$qh])) {
                    $curr   = $queue[$qh++];
                    $frag[] = $curr;
                    foreach ($adj[$curr] ?? [] as $nb) {
                        if (!isset($binSet[$nb]) || isset($seen[$nb])) continue;
                        $dx = ($childById[$curr]->centroid_x ?? 0.0) - ($childById[$nb]->centroid_x ?? 0.0);
                        $dy = ($childById[$curr]->centroid_y ?? 0.0) - ($childById[$nb]->centroid_y ?? 0.0);
                        if ($dx * $dx + $dy * $dy > $scMaxEdgeDistSq) continue;
                        $seen[$nb] = true;
                        $queue[]   = $nb;
                    }
                }
                $fragments[] = $frag;
            }
            $binFragCounts[$bIdx] = count($fragments);
            if (count($fragments) > 1) {
                $nonContiguousCount++;
                usort($fragments, fn($a, $b) => count($b) <=> count($a));
                $main = $fragments[0];
                for ($f = 1, $fc = count($fragments); $f < $fc; $f++) {
                    $minSq = PHP_FLOAT_MAX;
                    foreach ($fragments[$f] as $aJid) {
                        foreach ($main as $mJid) {
                            // Antimeridian-aware, as closestApproachSq (2026-08-24).
                            $dx = abs(($childById[$aJid]->centroid_x ?? 0.0) - ($childById[$mJid]->centroid_x ?? 0.0));
                            if ($dx > 180.0) $dx = 360.0 - $dx;
                            $dy = ($childById[$aJid]->centroid_y ?? 0.0) - ($childById[$mJid]->centroid_y ?? 0.0);
                            $d  = $dx * $dx + $dy * $dy;
                            if ($d < $minSq) $minSq = $d;
                        }
                    }
                    if ($minSq < PHP_FLOAT_MAX) $fragmentGap += sqrt($minSq);
                }
            }
        }

        // Neck (pinch-point) detection — operator flag class, round-2 rematch:
        // a contiguous district pinched to a single cut member whose removal splits
        // it into two SUBSTANTIAL pieces meets the letter of contiguity but not its
        // spirit, and Rg² cannot see it. Tarjan articulation points over the bin's
        // distance-filtered subgraph, O(n+edges) per bin; a member counts as a neck
        // when the second-largest piece after its removal holds ≥ max(2, 25% of the
        // remaining members). Only contiguous bins are scored — broken bins are
        // already penalized harder by non_contiguous_count.
        $neckCount = 0;
        foreach ($bins as $bIdx => $binJids) {
            $n = count($binJids);
            if ($n < 4 || ($binFragCounts[$bIdx] ?? 1) > 1) continue;

            $inBin = array_flip($binJids);
            $ladj  = [];
            foreach ($binJids as $jid) {
                $ladj[$jid] = [];
                foreach ($adj[$jid] ?? [] as $nb) {
                    if (!isset($inBin[$nb])) continue;
                    $dx = ($childById[$jid]->centroid_x ?? 0.0) - ($childById[$nb]->centroid_x ?? 0.0);
                    $dy = ($childById[$jid]->centroid_y ?? 0.0) - ($childById[$nb]->centroid_y ?? 0.0);
                    if ($dx * $dx + $dy * $dy > $scMaxEdgeDistSq) continue;
                    $ladj[$jid][] = $nb;
                }
            }

            $disc = []; $low = []; $sub = []; $timer = 0;
            $minPiece = max(2, (int) ceil(0.25 * ($n - 1)));
            $dfs = function ($u, $parent) use (&$dfs, &$disc, &$low, &$sub, &$timer, &$neckCount, $ladj, $n, $minPiece) {
                $disc[$u] = $low[$u] = ++$timer;
                $sub[$u]  = 1;
                $sepSizes   = [];
                $childCount = 0;
                foreach ($ladj[$u] as $v) {
                    if (!isset($disc[$v])) {
                        $childCount++;
                        $dfs($v, $u);
                        $sub[$u] += $sub[$v];
                        if ($low[$v] < $low[$u]) $low[$u] = $low[$v];
                        if ($parent === null || $low[$v] >= $disc[$u]) {
                            $sepSizes[] = $sub[$v];
                        }
                    } elseif ($v !== $parent && $disc[$v] < $low[$u]) {
                        $low[$u] = $disc[$v];
                    }
                }
                // Pieces if u were removed: root → its child subtrees; non-root →
                // each separated subtree plus the remainder holding the parent side.
                if ($parent === null) {
                    $pieces = $childCount > 1 ? $sepSizes : [];
                } elseif (!empty($sepSizes)) {
                    $pieces   = $sepSizes;
                    $pieces[] = $n - 1 - array_sum($sepSizes);
                } else {
                    $pieces = [];
                }
                if (count($pieces) > 1) {
                    rsort($pieces);
                    if ($pieces[1] >= $minPiece) $neckCount++;
                }
            };
            $dfs($binJids[0], null);
        }

        // Total cut length (round 10, the 5-scope stringiness probe): the summed
        // REAL border length between districts, from the Step-7 edge query. This
        // is what the operator's eye reads as stringiness — a snake or wiggly
        // border is a long internal border regardless of where the population
        // sits, which is exactly the case centroid Rg² cannot see (São Paulo's
        // snake: 7× Manual's cut length at near-equal Rg²; Sichuan: Rg² actively
        // preferred the stringy plan). Satellites virtualized into bins have no
        // edges and contribute nothing; giant-locked members are absent from the
        // owner map and skip. Empty borderLen (reflection-driven tests) → 0.0
        // for every configuration → the signal is neutral.
        $cutLength = 0.0;
        if (!empty($this->borderLen)) {
            $binOf = [];
            foreach ($bins as $i => $binJids) {
                foreach ($binJids as $jid) $binOf[$jid] = $i;
            }
            foreach ($this->borderLen as $pair => $len) {
                [$pa, $pb] = explode('|', $pair);
                if (isset($binOf[$pa], $binOf[$pb]) && $binOf[$pa] !== $binOf[$pb]) {
                    $cutLength += $len;
                }
            }
        }

        return [
            'seat_drift'           => $seatDrift,
            // Illegal composites (operator walk 2026-08-27, the Giza 9.57):
            // a bin whose fractional reaches ceiling + 0.5 would round past
            // the ceiling — mandatory-subdivision territory. The ceiling
            // clamp hid these at 9 seats; now they rank as a legality breach
            // right after drift, so any alternative wins.
            'ceiling_breach_count' => count(array_filter(
                $binPops,
                fn ($p) => $binQuota > 0 && ($p / $binQuota) >= ($ceiling + 0.5)
            )),
            'floor_override_count' => count(array_filter($binSeats, fn ($sv) => $sv < $floor)),
            'non_contiguous_count' => $nonContiguousCount,
            'fragment_gap'         => $fragmentGap,
            'neck_count'           => $neckCount,
            'seat_spread'          => $seatSpread,
            'seat_spread_excess'   => $seatSpreadExcess,
            'cut_length'           => $cutLength,
            'avg_rg_sq'            => $avgRgSq,
            'avg_droop_threshold'  => $avgDroopThreshold,
            'avg_deviation_pct'    => empty($deviations) ? 0.0 : array_sum($deviations) / count($deviations),
            'max_deviation_pct'    => empty($deviations) ? 0.0 : max($deviations),
        ];
    }


    /**
     * The sub-floor lift (the Mbwe pin, 2026-07-24, generalized 2026-08-26):
     * seats start at NEAREST per bin (min 1, ceiling-clamped — every drawn
     * district seats its own rounding, the 2026-07-13 ruling). When the sum
     * falls SHORT of the budget, the only lawful seat-level adjustment is
     * lifting SUB-FLOOR bins toward the floor, largest fractional first
     * (least distortion), never past the floor and never touching a bin
     * already at or above it — everything else is the member-repair
     * machinery's job. Sub-floor bins that remain carry floor_override.
     */
    /**
     * THE LEGISLATURE CEILING EXCEPTION (operator ruling 2026-08-28 —
     * "everyone, everywhere, all the time"): a FORCED floor exception whose
     * lawful landing is 1 or 0 seats receives bonus seats — added to the
     * legislature itself, on top of the cube-root total — raising the
     * district to exactly 2 so the runner-up is represented too. Applied at
     * every seat-WRITING plane, after all landing/repair arithmetic (which
     * stays pre-bonus: drift, scoring, and every exactness identity compare
     * seats − bonus_seats against the budget). Elimination outranks bonus:
     * the override repair runs first, and only a forced sub-2 landing is
     * lifted. The zero case is the giant-consumed residue plane (Kuala
     * Lumpur); the one case is dominant-atom dust (Cordillera [9,1]→[9,2]).
     */
    private function ceilingExceptionBonus(int $lawfulSeats, int $population): int
    {
        // THE POPULATION REALITY CAP (operator ruling 2026-08-30, refining
        // the 08-28 lift): the lift raises a forced sub-2 landing toward 2,
        // but its target bows to the residents who actually exist — one
        // person seats one representative, an empty space seats nobody.
        $target = min(2, max(0, $population));

        return $lawfulSeats < $target ? $target - $lawfulSeats : 0;
    }

    /**
     * The ceiling exception's ZERO case: the scope's locked giants consumed
     * the whole budget and residue atoms remain. One district holds all of
     * them, seated entirely by bonus (lawful 0 + 2), honest fractional.
     */
    private function insertZeroBudgetResidueDistrict(
        string $legislature_id,
        string $scopeId,
        ?string $mapId,
        bool $clearExisting,
        object $leg,
        array $nonGiantRows,
        array $giantRows,
        int $seatBudget
    ): array {
        if ($clearExisting) {
            $clearQ = DB::table('legislature_districts')
                ->where('legislature_id', $legislature_id)
                ->where('jurisdiction_id', $scopeId)
                ->whereNull('deleted_at');
            if ($mapId !== null) {
                $clearQ->where('map_id', $mapId);
            }
            foreach ($clearQ->pluck('id') as $eid) {
                DB::table('legislature_district_jurisdictions')->where('district_id', $eid)->delete();
                DB::table('legislature_districts')->where('id', $eid)->delete();
            }
        }

        $residuePop = array_sum(array_map(fn ($c) => (int) $c->population, $nonGiantRows));
        // THE ZERO RESIDUE (operator ruling 2026-09-05, zero-seat-chambers A):
        // an uninhabited residue seats nobody and is not a district — a
        // district with seats = 0 blocks the chamber's race plan. Its atoms
        // stay unassigned; the completeness assessment counts only inhabited
        // constituents (zero is zero, Class D).
        if ($residuePop < 1) {
            $this->publishMassProgress($legislature_id, [
                'phase' => 'inserted', 'phase_label' => 'Zero is zero: uninhabited residue, no district written',
            ]);

            return ['districts_created' => 0, 'error' => null];
        }
        $allPop     = $residuePop + array_sum(array_map(fn ($c) => (int) $c->population, $giantRows));
        $quota      = $allPop > 0 ? $allPop / $seatBudget : 0.0;
        // Reality-capped lift (2026-08-30): an uninhabited residue plane
        // seats nobody — the district still exists so every atom stays
        // mapped, but its seats are exactly its residents, at most 2.
        $bonus      = $this->ceilingExceptionBonus(0, $residuePop);

        $distNumQ = DB::table('legislature_districts')
            ->where('legislature_id', $legislature_id)
            ->where('jurisdiction_id', $scopeId)
            ->whereNull('deleted_at');
        if ($mapId !== null) {
            $distNumQ->where('map_id', $mapId);
        }
        $districtNumber = 1 + (int) $distNumQ->max('district_number');

        $districtId = (string) \Illuminate\Support\Str::uuid();
        DB::table('legislature_districts')->insert([
            'id'                => $districtId,
            'legislature_id'    => $legislature_id,
            'map_id'            => $mapId,
            'jurisdiction_id'   => $scopeId,
            'district_number'   => $districtNumber,
            'seats'             => $bonus,
            'bonus_seats'       => $bonus,
            'fractional_seats'  => $quota > 0 ? round($residuePop / $quota, 6) : 0.0,
            'floor_override'    => true,
            'target_population' => $residuePop,
            'actual_population' => $residuePop,
            'status'            => 'active',
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);
        DB::table('legislature_district_jurisdictions')->insert(array_map(fn ($c) => [
            'id'              => (string) \Illuminate\Support\Str::uuid(),
            'district_id'     => $districtId,
            'jurisdiction_id' => $c->id,
        ], array_values($nonGiantRows)));
        $this->recomputeDistrict($districtId, $legislature_id, $leg, true);
        \App\Services\GeojsonDurableCache::flushLegislature((string) $legislature_id);

        $this->publishMassProgress($legislature_id, [
            'phase'       => 'inserted',
            'phase_label' => "Ceiling exception: residue district seated by bonus ({$bonus})",
        ]);

        return ['districts_created' => 1, 'error' => null];
    }

    private function nearestSeatsWithSubFloorLifts(array $pops, float $quota, int $budget, int $floor, int $ceiling): array
    {
        if ($quota <= 0) return array_map(fn ($p) => 1, $pops);
        $fracs = array_map(fn ($p) => (float) $p / $quota, $pops);
        $seats = array_map(fn ($f) => min($ceiling, max(1, (int) round($f))), $fracs);
        $sum   = array_sum($seats);
        while ($sum < $budget) {
            $bestI = -1; $bestF = -1.0;
            foreach ($seats as $i => $sv) {
                if ($sv >= $floor) continue;
                if ($fracs[$i] > $bestF) { $bestF = $fracs[$i]; $bestI = $i; }
            }
            if ($bestI < 0) break;
            $seats[$bestI]++; $sum++;
        }

        // THE IN-BAND LANDING OUTRANKS THE EXCEPTION (operator ruling
        // 2026-09-02, the Milunga 6+4 on a 5+5 pool). A floor exception is
        // the last resort. When the nearest vector lands the budget with a
        // sub-floor bin and an all-in-band vector (optimalIntegerTargets,
        // floor low-bound) lands it too, the in-band vector wins unless it
        // costs a worse worst-district band. That is scoreRank's own order
        // for the same bins (max band before the override count): Milunga
        // [5.55, 4.45] lands 5 + 5 (both 11%, band 1, no exception) over
        // 6 + 4 (11.25%, band 1, one exception); Cordillera [9.27, 0.73]
        // keeps 9 + 1 (band 4) over 5 + 5 (585%, band 116); Saigang
        // [5.89, 4.11] keeps 6 + 4 (2.75%, band 0) over 5 + 5 (17.8%,
        // band 2).
        if ($sum === $budget && $seats !== [] && min($seats) < $floor && $budget >= $floor * count($pops)) {
            $inBand = $this->optimalIntegerTargets($pops, $quota, $budget, $floor, $ceiling);
            if ($inBand !== [] && array_sum($inBand) === $budget && min($inBand) >= $floor
                && $this->maxDeviationBand($pops, $inBand, $quota) <= $this->maxDeviationBand($pops, $seats, $quota)) {
                return $inBand;
            }
        }

        return $seats;
    }

    /**
     * The worst-district acceptability band of a seat vector, exactly as
     * scoreRank grades max_deviation_pct: 0 inside 10%, then one band per
     * 5pp beyond it. Used to choose between two landings of the SAME bins.
     */
    private function maxDeviationBand(array $pops, array $seats, float $quota): int
    {
        $max = 0.0;
        foreach ($pops as $i => $p) {
            $s = (int) ($seats[$i] ?? 0);
            if ($s <= 0 || $quota <= 0) continue;
            $max = max($max, abs(((float) $p) / $s - $quota) / $quota * 100.0);
        }

        return $max <= 10.0 ? 0 : 1 + (int) floor(($max - 10.0) / 5.0);
    }

    /**
     * Optimal integer seat targets for a set of bins — the operator's manual method,
     * mechanized: "What I do manually is look at the optimal breakdown of reps per
     * district first … Example 6.55 vs 8.12, I'm taking the 8.12 if an 8 is closer
     * and has the least distortion."
     *
     * Given realized bin populations, finds the integer seat vector s_i in
     * [floor, ceiling] with Σs_i = budget minimizing Σ|pop_i − s_i×quota|.
     * Greedy marginal-cost adjustment is exact here: each bin's cost |pop_i − s×quota|
     * is convex in s, so repeatedly applying the cheapest single-step correction
     * toward the budget reaches the global optimum of this separable convex program.
     *
     * When the budget cannot support the floor for every bin, the lower bound relaxes
     * to 1 (mirrors Step 11's floor_override posture). When the budget exceeds
     * ceiling×bins the vector saturates at the ceiling and the sum falls short
     * (Step 11's safety loop faces the same wall).
     *
     * @param  array $binPops float population per bin, sequential integer keys
     * @return array int seat target per bin (same order); empty when unusable input
     */
    private function optimalIntegerTargets(array $binPops, float $quota, int $budget, int $floor, int $ceiling): array
    {
        $k = count($binPops);
        if ($k === 0 || $quota <= 0) return [];
        $low = ($budget >= $floor * $k) ? $floor : 1;

        $targets = [];
        foreach ($binPops as $p) {
            $targets[] = max($low, min($ceiling, (int) round(((float) $p) / $quota)));
        }

        $cost = fn(float $p, int $s): float => abs($p - $s * $quota);
        $sum  = array_sum($targets);
        while ($sum > $budget) {
            $bestI = -1; $bestDelta = PHP_FLOAT_MAX;
            foreach ($targets as $i => $s) {
                if ($s <= $low) continue;
                $delta = $cost((float) $binPops[$i], $s - 1) - $cost((float) $binPops[$i], $s);
                if ($delta < $bestDelta) { $bestDelta = $delta; $bestI = $i; }
            }
            if ($bestI < 0) break;
            $targets[$bestI]--; $sum--;
        }
        while ($sum < $budget) {
            $bestI = -1; $bestDelta = PHP_FLOAT_MAX;
            foreach ($targets as $i => $s) {
                if ($s >= $ceiling) continue;
                $delta = $cost((float) $binPops[$i], $s + 1) - $cost((float) $binPops[$i], $s);
                if ($delta < $bestDelta) { $bestDelta = $delta; $bestI = $i; }
            }
            if ($bestI < 0) break;
            $targets[$bestI]++; $sum++;
        }
        return $targets;
    }

    /**
     * Comparator rank vector encoding the operator's sacrifice hierarchy
     * (ruling 2026-07-08): floor/ceiling are inviolable (enforced upstream by frac
     * guards and Step-11 clamps), then population balance, then contiguity (breaks are
     * purchasable; fragments kept close), then compactness, then seat-mix/UPD
     * optimality — "I'm normally quick to abandon the optimal reps per district
     * balance first. Population balance last."
     *
     * Balance leads as an ACCEPTABILITY THRESHOLD, not a fine gradient: below
     * 4% average / 10% worst-district, every configuration ties on balance and
     * contiguity + shape decide. Above the threshold, 2pp/5pp bands grade how bad
     * it is. This makes breaks a LAST RESORT exactly as practiced: a break can
     * never be bought by nudging 2.1% down to 1.5% across a band edge (the West
     * Bengal north/south teleport, round-2 rematch), only by escaping genuinely
     * unacceptable balance (Canada's ±32%, Ethiopia's 8%). Raw avg deviation
     * returns as the final tiebreak, so within-threshold equality still matters
     * once contiguity and shape are settled.
     *
     * seat_drift ranks FIRST (operator ruling 2026-07-13, the Draft-9 India
     * undercount): under the seating law each district rounds to nearest, so
     * hitting the pool budget is the DRAWING's job — "generated outcomes that
     * dont arrive at the parent seat budget are excluded … another
     * configuration needs to be considered when generating." Ranking |Σseats −
     * budget| ahead of everything implements the exclusion: a drifted drawing
     * can never beat ANY budget-exact one, on any lower key, and survives only
     * when no exact drawing exists at all (indivisible-atom scopes, which ship
     * closest-possible under the undercount flag).
     *
     * cut_length LEADS the shape cluster (round 10, the 5-scope stringiness
     * probe): the real border length between districts is what the operator's
     * eye reads as stringiness, and the prior proxies were blind or backwards
     * on exactly his flagged scopes — population-weighted Rg² cannot see a
     * snake through low-population territory (São Paulo: 7× Manual's border
     * length at near-equal Rg²; Sichuan: Rg² actively preferred the stringy
     * plan) and neck_count steered Iran to a spindly 4-district plan and
     * vetoed Yunnan's clean split over a single pinch the operator's own hand
     * had accepted. Positioned BELOW the 1pp equality band (round-4 tuning
     * stands: shape never buys a band) and below spread/contiguity — it can
     * only decide among configurations the higher doctrine keys call equal.
     *
     * neck_count rides with the SHAPE cluster (round-6 Egypt probe): a pinch
     * point — one member whose removal splits the district into two substantial
     * halves — is the operator's "meets the letter of contiguity but could be
     * more compact" flag, i.e. shape spirit, not break spirit. Ranked above it,
     * a single unavoidable Nile-chain articulation vetoed a 7+7+7+7 Egypt at
     * 0.81% in favor of a spread-4 mix at 1.40%. It still decides ahead of Rg²
     * (Rg² cannot see necks), but never ahead of reps-equality or an equality
     * band — and since round 10 never ahead of real border length either (a
     * neckless plan bought with a longer, wigglier border is the Yunnan/Iran
     * failure class).
     *
     * seat_spread (max − min seats) sits above compactness (round-3 tuning: "it
     * is giving up reps per district balance long before it has to"): within
     * acceptable balance and equal contiguity, the most-equal seat mix wins —
     * 6/6/6 at 2.6% beats 7/6/5 at 0.4%. It can never buy a break or push
     * balance past the acceptability threshold; the UPD/Droop diversity metric
     * remains the last-ranked tiebreak.
     *
     * Round-4 tuning (operator, after the full-81 review): compactness RELAXED —
     * within acceptability and at equal mix, equality gets 1pp sub-bands that
     * OUTRANK shape ("the key may be laxing the avg hull ratio a bit … to open
     * up possibilities to improve the other stats"). A configuration a full
     * point better on average deviation now beats a more compact one; within
     * the same point, compactness still decides — so a snake can still never
     * be bought with a fraction of a point, and the neck detector plus the
     * border-smoothing pass hold the shape floor that used to be compactness's
     * job alone.
     */
    private function scoreRank(array $s): array
    {
        $avgExcess = $s['avg_deviation_pct'] <= 4.0 ? 0
            : 1 + (int) floor(($s['avg_deviation_pct'] - 4.0) / 2.0);
        $maxExcess = $s['max_deviation_pct'] <= 10.0 ? 0
            : 1 + (int) floor(($s['max_deviation_pct'] - 10.0) / 5.0);
        // fragment_gap rides in DOUBLING bands (round 11.1, the Vietnam veto):
        // raw-float ordering let a 20 km shift of an already-detached piece
        // outvote a halving of deviation AND a spread win (439→459 km killed a
        // 9+8+8 at 0.57% in favor of 9+9+7 at 1.22%). Band edges sit at ~1°,
        // 3°, 7°, 15° of total detachment (~110/330/780/1650 km): pieces that
        // stay in the same distance CLASS tie and the lower rules decide;
        // jumping a class still blocks. Near pieces get fine scrutiny (the
        // first bands are narrow), far pieces are all just "far" — the same
        // proportionality the operator gave balance (1pp bands) and necks.
        // Since the 2026-08-23 spread law the gap band ranks BEFORE the break
        // count: extra breaks lose within a spread class, and the raw gap
        // still returns as the very last tiebreak.
        $gap     = max(0.0, (float) $s['fragment_gap']);
        $gapBand = (int) floor(log(1.0 + $gap) / log(2.0));

        // Good Maps retune (operator order 2026-08-23, the standard-map campaign):
        //   • key 6 is now spread EXCESS over the candidate's own canonical
        //     partition — raw spread made 5×10 beat the operator's 9+9+8+8+8+8
        //     in Texas purely because 50%10=0, an across-k artifact (the
        //     within-k mix doctrine is unchanged: non-canonical mixes at the
        //     same k carry the same penalty as before). Raw spread remains in
        //     the score array for the Phase-B gates and as the fallback when a
        //     score predates the excess field.
        //   • the former 1pp equality sub-band key is GONE: the 2026-07-08
        //     ruling makes balance an ACCEPTABILITY THRESHOLD ("within it all
        //     tie"), and the operator's standard maps spend a full band for
        //     large shape wins (South Carolina +1.08pp for −21% cut length,
        //     Pennsylvania +0.87pp for −23%). Within acceptability, shape
        //     decides; raw deviation returns as the late tiebreak (key 11).
        //     This supersedes the round-4 relaxation — pinned the new way in
        //     DistrictingDoctrineTest.
        // Dominant-atom refinement (2026-08-26): the max band ranks before
        // the average band, and the FLOOR-OVERRIDE COUNT sits between them —
        // so a floor-honoring plan wins whenever its worst district stays
        // in-band (the forced 5+5 and the France probe), while a dominant-atom
        // scope, where clamping the dust to the floor explodes the max band,
        // lawfully lands nearest with the marked override (Cordillera 9+1,
        // Ottawa 9+4, the operator's Coquimbo 8+4). Override is the last
        // resort, never a band-arbitrage tool.
        return [
            $s['seat_drift'] ?? 0,                       //  1. BUDGET EXACTNESS — drifted drawings are excluded
            $s['ceiling_breach_count'] ?? 0,             //  2. illegal composites (frac ≥ ceiling+0.5 — the Giza 9.57)
            $maxExcess,                                  //  3. worst district beyond acceptability (5pp bands)
            $s['floor_override_count'] ?? 0,             //  3. sub-floor overrides — last resort, not arbitrage
            $avgExcess,                                  //  4. balance beyond acceptability (2pp bands)
            // THE SPREAD LAW (operator walk of iteration 12, 2026-08-23):
            // "even in non-contiguity forced situations we can make them as
            // compact as possible to minimize the spread." Gap bands now rank
            // BEFORE the break count: a plan whose forced pieces sit near
            // their hosts beats one that concentrates orphans into fewer but
            // planet-spanning districts (the Hawaii+Rhode-Island / Georgia+
            // Cyprus grab-bag class). Every pre-existing pin is preserved —
            // a 0-break side carries gap 0 and still wins both orders; only
            // multi-break comparisons flip, exactly the operator's intent.
            $gapBand,                                    //  4. break spread: fragments close, in doubling bands
            $s['non_contiguous_count'],                  //  5. break count (within a spread class)
            $s['seat_spread_excess'] ?? $s['seat_spread'], //  6. reps-per-district equality beyond this k's canonical mix
            $s['cut_length'] ?? 0.0,                     //  7. compactness lead: real border length (round 10)
            $s['neck_count'],                            //  8. pinch points (shape spirit, within cut ties)
            $s['avg_rg_sq'],                             //  9. compactness fallback (centroid proxy)
            $s['avg_droop_threshold'],                   // 10. seat-mix / UPD — abandoned first
            $s['avg_deviation_pct'],                     // 11. raw equality tiebreak
            $s['fragment_gap'],                          // 12. raw proximity — the very last word
        ];
    }

    /**
     * DRIFT-GATED POOL REPLAN (operator ruling 2026-09-03, the Manjung /
     * Bhopalpattnam / Phek / Thingsulthliah drift class).
     *
     * The bin pipeline can finalize a non-giant pool with FEWER bins than the
     * budget can be seated into. The low-frac merge (Step 8) folds satellites
     * into their nearest legal host until only near-ceiling bins remain, and
     * when the survivors' count x ceiling < budget no seating can reach the
     * pool budget — Manjung's 20-seat pool collapsed to two [9,9] = 18 bins,
     * two seats short. The existing Step-11 repairs MOVE members between the
     * finalized bins (repairSeatSumByMoves) or re-partition a small pool
     * exhaustively (<= 10 children); none can RAISE the bin count, which is
     * the exact miss here.
     *
     * This is the "make the bins in advance, then draw" pass. It runs ONLY
     * when the finalized pool drifts (seat sum != pool budget), so every clean
     * scope is byte-identical to before this pass existed — zero regression by
     * construction. It re-partitions the SAME pool members (it never adds,
     * drops, or reseats a giant) into a feasible bin count
     * (>= ceil(budget / ceiling)) using the file's own trusted generators
     * (sequentialBuild — the operator's manual method; geographicSeedExpansion),
     * seats each candidate under the identical Step-11 arithmetic, and returns
     * the best candidate that lands the budget EXACTLY. It returns null when no
     * candidate lands exact — the caller then keeps the drifted result
     * unchanged (no worse than today) and the completeness gate flags it.
     *
     * A pool of a single childless atom (a giant-consumed residue that must
     * LINE-SPLIT its own geometry) has < 2 members and is out of scope here:
     * that is the Class-B line-split path, a different mechanism.
     *
     * @param  array $binData current finalized bins: [['jids'=>[...],'pop'=>int], ...]
     * @return array|null     a new bin set (list of jid lists) landing the
     *                        budget exactly, or null to keep the current bins
     */
    private function replanDriftedPool(
        array $binData,
        array $childById,
        array $adj,
        array $centroids,
        int   $budget,
        int   $floor,
        int   $ceiling,
        float $giantThreshold,
        float $floorBoundary
    ): ?array {
        // Flatten the pool members (order-stable, de-duplicated).
        $members = [];
        $seen    = [];
        foreach ($binData as $b) {
            foreach ($b['jids'] as $jid) {
                if (isset($seen[$jid])) continue;
                $seen[$jid] = true;
                $members[]  = $jid;
            }
        }
        $n = count($members);
        if ($n < 2 || $budget < $floor) return null;

        $totalPop = 0;
        foreach ($members as $jid) {
            $totalPop += (int) $childById[$jid]->population;
        }
        if ($totalPop <= 0) return null;
        $quota = $totalPop / $budget;

        // Feasible bin-count window. The lower bound is the whole point of this
        // pass: at least ceil(budget / ceiling) bins so the ceiling can hold
        // the budget. The upper bound keeps every bin able to reach the floor
        // (budget / floor) and can never exceed the member count.
        $minCount = (int) ceil($budget / $ceiling);
        if ($minCount < 2) $minCount = 2;
        $maxCount = min($n, intdiv($budget, $floor));
        if ($maxCount < $minCount) return null;   // atoms cannot hold the budget in band

        $edgeCapSq = $this->componentEdgeCapSq($members, $adj, $centroids);

        // Population-descending order for the population-anchor seed set.
        $byPop = $members;
        usort($byPop, fn ($a, $b) =>
            ((int) $childById[$b]->population <=> (int) $childById[$a]->population) ?: strcmp($a, $b)
        );

        // Seat a candidate under the exact Step-11 arithmetic; try the
        // fixed-composition landing and the canonical-vector landing before
        // giving up. Returns [bins, seats] landing the budget exactly, or null
        // when this candidate cannot land exact.
        $popOf   = fn (array $b) => (float) array_sum(array_map(fn ($jid) => (int) $childById[$jid]->population, $b));
        $seatsOf = function (array $bins) use ($popOf, $quota, $budget, $floor, $ceiling, $childById, $adj, $centroids, $giantThreshold, $floorBoundary): ?array {
            $bins = array_values(array_filter($bins, fn ($b) => !empty($b)));
            if (count($bins) < 2) return null;

            $pops  = array_map($popOf, $bins);
            $seats = $this->nearestSeatsWithSubFloorLifts($pops, $quota, $budget, $floor, $ceiling);
            if (array_sum($seats) !== $budget) {
                $opt = $this->optimalIntegerTargets($pops, $quota, $budget, $floor, $ceiling);
                if ($opt !== [] && array_sum($opt) === $budget) $seats = $opt;
            }
            if (array_sum($seats) === $budget) return [$bins, $seats];

            // Move members to hit the canonical vector, then re-seat.
            $canon = $this->canonicalPartition($budget, count($bins), $floor, $ceiling);
            if ($canon !== null) {
                $landed = $this->landSeatVector($bins, $canon, $childById, $centroids, $adj, $quota, $floor, $ceiling, $giantThreshold, $floorBoundary);
                $landed = array_values(array_filter($landed, fn ($b) => !empty($b)));
                if (count($landed) === count($bins)) {
                    $lpops  = array_map($popOf, $landed);
                    $lseats = $this->nearestSeatsWithSubFloorLifts($lpops, $quota, $budget, $floor, $ceiling);
                    if (array_sum($lseats) !== $budget) {
                        $opt = $this->optimalIntegerTargets($lpops, $quota, $budget, $floor, $ceiling);
                        if ($opt !== [] && array_sum($opt) === $budget) $lseats = $opt;
                    }
                    if (array_sum($lseats) === $budget) return [$landed, $lseats];
                }
            }
            return null;
        };

        $coversAll = function (array $bins) use ($members, $n): bool {
            $flat = [];
            foreach ($bins as $b) {
                foreach ($b as $jid) $flat[$jid] = true;
            }
            if (count($flat) !== $n) return false;
            foreach ($members as $jid) {
                if (!isset($flat[$jid])) return false;
            }
            return true;
        };

        $best = null; $bestScore = null;
        for ($k = $minCount; $k <= min($maxCount, $minCount + 3); $k++) {
            // Every generator the k-loop trusts, at the forced k.
            $candidates = [];
            $candidates[] = $this->geographicSeedExpansion(
                $members, $childById, $adj, $centroids,
                array_slice($byPop, 0, $k), $giantThreshold, $floorBoundary, false, $budget, null, $edgeCapSq
            );
            $candidates[] = $this->geographicSeedExpansion(
                $members, $childById, $adj, $centroids,
                $this->farPointSeeds($byPop[0], $k, $members, $centroids), $giantThreshold, $floorBoundary, false, $budget, null, $edgeCapSq
            );
            foreach ([[true, true], [false, true], [true, false], [false, false]] as [$bigFirst, $adaptive]) {
                $sb = $this->sequentialBuild($members, $childById, $adj, $centroids, $budget, $k, $quota, $giantThreshold, $floor, $ceiling, $bigFirst, $adaptive);
                if ($sb !== null) $candidates[] = $sb;
            }
            $sbMetro = $this->sequentialBuild($members, $childById, $adj, $centroids, $budget, $k, $quota, $giantThreshold, $floor, $ceiling, true, true, true);
            if ($sbMetro !== null) $candidates[] = $sbMetro;

            // Expand each raw partition with its canonical-landed variant. A
            // population partition can land exact yet carry a sub-floor bin
            // (Manjung's [9,8,3] on a 20 pool where [9,6,5] exists): moving
            // members toward the canonical vector opens an all-in-band drawing
            // that beats it on scoreRank's floor_override_count key. Both forms
            // compete; the comparator disposes.
            $expanded = [];
            foreach ($candidates as $bins) {
                $bins = array_values(array_filter($bins, fn ($b) => !empty($b)));
                if (count($bins) < 2) continue;
                $expanded[] = $bins;
                $canon = $this->canonicalPartition($budget, count($bins), $floor, $ceiling);
                if ($canon !== null) {
                    $landed = $this->landSeatVector($bins, $canon, $childById, $centroids, $adj, $quota, $floor, $ceiling, $giantThreshold, $floorBoundary);
                    $landed = array_values(array_filter($landed, fn ($b) => !empty($b)));
                    if (count($landed) === count($bins)) $expanded[] = $landed;
                }
            }

            foreach ($expanded as $bins) {
                if (!$coversAll($bins)) continue;
                $seated = $seatsOf($bins);
                if ($seated === null) continue;
                [$finBins] = $seated;
                if (!$coversAll($finBins)) continue;   // landSeatVector never drops members; guard anyway
                $score = $this->scoreConfiguration($finBins, $childById, $adj, (float) $totalPop, $budget, $floor, $ceiling, $floorBoundary);
                if ($best === null || $this->scoreBeats($score, $bestScore)) {
                    $best      = $finBins;
                    $bestScore = $score;
                }
            }
        }

        return $best;
    }

    /**
     * Most-equal legal partition of a seat budget into k parts (each within
     * [floor, ceiling]): rem parts of base+1, k−rem parts of base. Returns null
     * when no such partition exists at this k. The operator's "optimal breakdown
     * of reps per district", computed FIRST — exactly as he does by hand.
     */
    private function canonicalPartition(int $budget, int $k, int $floor, int $ceiling): ?array
    {
        if ($k < 1 || $budget < 1) return null;
        $base = intdiv($budget, $k);
        $rem  = $budget % $k;
        if ($base < $floor || $base > $ceiling) return null;
        if ($rem > 0 && $base + 1 > $ceiling) return null;
        return array_merge(array_fill(0, $rem, $base + 1), array_fill(0, $k - $rem, $base));
    }

    /**
     * Sequential constructive builder — the operator's manual method as a
     * generator (round-5): "look at the optimal breakdown of reps per district
     * first. Then I pick something on an edge or in a pocket or stuck in a
     * corner and connect jurisdictions compactly trying to reach close to a
     * whole number."
     *
     * Builds districts ONE AT A TIME: seed each district at the most-constrained
     * unassigned child (fewest unassigned neighbors — corners and pockets first),
     * then grow through the frontier, always taking the nearest-to-centroid child
     * that moves the bin CLOSER to its whole-seat population target, stopping at
     * the turning point. The last district absorbs the remainder — exactly where
     * the operator parks the noise by hand.
     *
     * Round-6 (Draft-4 autopsy — "the builder lost its battles"): the naive
     * last-district-absorbs rule degenerated on fat-atom geographies, so two of
     * the operator's hand habits are now mechanized:
     *   • DYNAMIC RETARGETING — each district's target is re-derived from the
     *     REMAINING budget and remaining district count ("if I find myself far
     *     off … I may try a different whole number target"): close a district at
     *     7.6 fractional and the next targets adapt to the 8 it will actually
     *     round to, instead of chasing a stale plan.
     *   • REMAINDER AWARENESS — before committing an addition, prefer the
     *     candidate that does NOT fragment the unassigned remainder (the hand
     *     never eats the junction that strands an arm); falls back softly when
     *     geography forces it.
     *
     * This reaches configurations the transfer-walking passes cannot: fat-atom
     * scopes (Egypt's 2.5-seat governorates on a Nile chain, where every walked
     * transfer overshoots) and near-ceiling districts (Russia's 9+9+9+9, where
     * round-robin growth keeps tripping the giant guard). O(n²·deg) worst case —
     * cheaper than one refinement pass over the same component.
     *
     * Returns null when construction degenerates (an empty district, or the
     * remaining budget admits no legal partition).
     */
    private function sequentialBuild(
        array $jids,
        array $childById,
        array $adj,
        array $centroids,
        int   $budget,
        int   $k,
        float $quotaPop,
        float $giantThreshold,
        int   $floor,
        int   $ceiling,
        bool  $bigFirst,
        bool  $adaptive = true, // false = round-5 flavor: fixed canonical targets,
                                // plain nearest choice (the Mexico probe: each
                                // flavor wins geographies the other loses)
        // Good Maps retune (2026-08-23): seed each district at the most
        // POPULOUS unassigned child instead of the most-constrained corner.
        // The Michigan specimen: the standard's metro district (Wayne +
        // Oakland + Macomb = exactly 7 seats) is unreachable from corner
        // seeds — every population-anchor attempt splits the metro across
        // k bins as SEEDS, and corner growth arrives with its budget spent.
        // A population seed grows outward from the metro core and closes at
        // the turning point, exactly how the operator draws a city district.
        bool  $metroSeed = false
    ): ?array {
        if ($k < 1 || $quotaPop <= 0 || count($jids) < $k) return null;

        $fixedParts = null;
        if (!$adaptive) {
            $fixedParts = $this->canonicalPartition($budget, $k, $floor, $ceiling);
            if ($fixedParts === null) return null;
            if ($bigFirst) { rsort($fixedParts); } else { sort($fixedParts); }
        }

        // Same p90×16 false-edge suppression as the rest of the pipeline.
        $jidSet = array_flip($jids);
        $dists  = [];
        foreach ($jids as $jid) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($jidSet[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                $dists[] = $dx * $dx + $dy * $dy;
            }
        }
        sort($dists);
        $p90Idx        = max(0, (int) floor(count($dists) * 0.90) - 1);
        $maxEdgeDistSq = !empty($dists) ? $dists[$p90Idx] * 16.0 : PHP_FLOAT_MAX;

        $unassigned      = array_flip($jids);
        $bins            = [];
        $remainingBudget = $budget;
        for ($ti = 0; $ti < $k; $ti++) {
            if ($ti === $k - 1) {
                $bins[] = array_keys($unassigned);
                $unassigned = [];
                break;
            }
            if (empty($unassigned)) return null;

            // Dynamic retargeting: the target is the biggest (or smallest) part
            // of the most-equal partition of what REMAINS — not a stale plan.
            // (Non-adaptive flavor: the fixed part list, in order.)
            if ($adaptive) {
                $parts = $this->canonicalPartition($remainingBudget, $k - $ti, $floor, $ceiling);
                if ($parts === null) return null;
                $t = $bigFirst ? max($parts) : min($parts);
            } else {
                $t = $fixedParts[$ti];
            }
            $T = $t * $quotaPop;

            // Most-constrained seed: fewest unassigned neighbors (corners and
            // pockets first), deterministic tie-break by id. Metro flavor:
            // the most populous unassigned child seeds instead — city cores
            // first, each district closing around its population center.
            $seed = null;
            if ($metroSeed) {
                $seedPop = -1.0;
                foreach ($unassigned as $jid => $_) {
                    $p = (float) $childById[$jid]->population;
                    if ($seed === null || $p > $seedPop
                        || ($p === $seedPop && strcmp((string) $jid, (string) $seed) < 0)) {
                        $seedPop = $p; $seed = $jid;
                    }
                }
            } else {
                $seedDeg = PHP_INT_MAX;
                foreach ($unassigned as $jid => $_) {
                    $deg = 0;
                    foreach ($adj[$jid] ?? [] as $nb) {
                        if (isset($unassigned[$nb])) $deg++;
                    }
                    if ($seed === null || $deg < $seedDeg
                        || ($deg === $seedDeg && strcmp((string) $jid, (string) $seed) < 0)) {
                        $seedDeg = $deg; $seed = $jid;
                    }
                }
            }

            $bin = [$seed];
            unset($unassigned[$seed]);
            $binPop  = (float) $childById[$seed]->population;
            $binFrac = (float) $childById[$seed]->fractional_seats;
            $sx = $centroids[$seed]['x'] ?? 0.0;
            $sy = $centroids[$seed]['y'] ?? 0.0;
            $nBin = 1;

            while (true) {
                $curErr = abs($binPop - $T);
                $cx = $sx / $nBin;
                $cy = $sy / $nBin;
                $improving = [];
                $seen      = [];
                foreach ($bin as $m) {
                    foreach ($adj[$m] ?? [] as $nb) {
                        if (!isset($unassigned[$nb]) || isset($seen[$nb])) continue;
                        $seen[$nb] = true;
                        $dx = ($centroids[$m]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                        $dy = ($centroids[$m]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                        if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                        $p = (float) $childById[$nb]->population;
                        $f = (float) $childById[$nb]->fractional_seats;
                        if ($binFrac + $f >= $giantThreshold) continue;
                        // The turning-point rule: only additions that move the
                        // bin CLOSER to its whole-seat target.
                        if (abs($binPop + $p - $T) >= $curErr) continue;
                        $ddx = ($centroids[$nb]['x'] ?? 0.0) - $cx;
                        $ddy = ($centroids[$nb]['y'] ?? 0.0) - $cy;
                        $improving[] = ['jid' => $nb, 'd' => $ddx * $ddx + $ddy * $ddy];
                    }
                }
                if (empty($improving)) break;
                usort($improving, fn($a, $b) => ($a['d'] <=> $b['d']) ?: strcmp($a['jid'], $b['jid']));

                // Remainder awareness: among the nearest candidates, prefer one
                // whose removal does not fragment the unassigned remainder — the
                // hand never eats the junction that strands an arm. Soft: when
                // every option fragments (a forced junction), take the nearest.
                // (Non-adaptive flavor: plain nearest, as in round 5.)
                $bestC = null;
                if (!$adaptive || count($improving) === 1) {
                    $bestC = $improving[0]['jid'];
                } else {
                    $remainderList = array_keys($unassigned);
                    $remFrags = $this->fragmentCount($remainderList, $adj, $centroids, $maxEdgeDistSq);
                    foreach (array_slice($improving, 0, 8) as $cand) {
                        $without = array_values(array_filter($remainderList, fn($x) => $x !== $cand['jid']));
                        if ($this->fragmentCount($without, $adj, $centroids, $maxEdgeDistSq) <= $remFrags) {
                            $bestC = $cand['jid'];
                            break;
                        }
                    }
                    if ($bestC === null) $bestC = $improving[0]['jid'];
                }

                $bin[] = $bestC;
                unset($unassigned[$bestC]);
                $binPop  += (float) $childById[$bestC]->population;
                $binFrac += (float) $childById[$bestC]->fractional_seats;
                $sx += $centroids[$bestC]['x'] ?? 0.0;
                $sy += $centroids[$bestC]['y'] ?? 0.0;
                $nBin++;
            }
            $bins[] = $bin;

            // Deduct what this district will actually round to, so the plan for
            // the remaining districts stays honest (7.6 closed → an 8 leaves).
            $seatsEst = min($ceiling, max($floor, (int) round($binPop / $quotaPop)));
            $remainingBudget -= $seatsEst;
        }

        foreach ($bins as $b) {
            if (empty($b)) return null;
        }
        return $bins;
    }

    /** True when score $a strictly beats score $b under scoreRank() lexicographic order. */
    private function scoreBeats(array $a, array $b): bool
    {
        $ra = $this->scoreRank($a);
        $rb = $this->scoreRank($b);
        foreach ($ra as $i => $v) {
            if ($v < $rb[$i]) return true;
            if ($v > $rb[$i]) return false;
        }
        return false;
    }

    /**
     * EXACT = seat_drift 0, the first scoreRank key (2026-09-02, the
     * composite planner cost). The k-loop's early exit and builder gate
     * read exactness through this one test.
     */
    private function isExactScore(array $score): bool
    {
        return ((int) ($score['seat_drift'] ?? 0)) <= 0;
    }

    /**
     * THE K ORDER (2026-09-02, the composite planner cost): the same k set,
     * visited nearest-first to the middle of the district band — budget / k
     * closest to (floor + ceiling) / 2 — ties to the lower k. Deterministic;
     * the set is never changed, only its order.
     *
     * @param  list<int> $kCandidates
     * @return list<int>
     */
    private function orderKCandidates(array $kCandidates, int $compBudget, int $floor, int $ceiling): array
    {
        $mid = ($floor + $ceiling) / 2.0;
        $ks  = array_values($kCandidates);
        usort($ks, function (int $a, int $b) use ($compBudget, $mid): int {
            $da = abs($compBudget / max($a, 1) - $mid);
            $db = abs($compBudget / max($b, 1) - $mid);

            return ($da <=> $db) ?: ($a <=> $b);
        });

        return $ks;
    }

    /**
     * THE EARLY-EXIT MISS COUNT (2026-09-02): after one k finishes, the new
     * consecutive-miss count. An improvement resets it to zero. A k that did
     * not beat the incumbent counts a miss ONLY while the incumbent is
     * exact; with no exact incumbent the count stays zero, so the loop never
     * ends on misses while no exact landing exists.
     */
    private function kLoopMisses(int $misses, ?array $incumbentScore, bool $improved): int
    {
        if ($improved || $incumbentScore === null || ! $this->isExactScore($incumbentScore)) {
            return 0;
        }

        return $misses + 1;
    }

    /**
     * Deliberate-break rebalance — the operator's last resort, mechanized:
     * "Sometimes that doesn't work either and I have to break contiguity in order
     * to be above the floor and below the ceiling … Even when I can't be contiguous
     * I try to keep the non-contiguous pieces as close together as I can."
     *
     * Transfers children between bins — single moves and pairwise exchanges
     * (exchanges cross balance humps single moves cannot, e.g. Canada's
     * Quebec↔Prairies class) — chasing the per-bin integer seat targets, re-derived
     * every step (dynamic retargeting). Breaks stay MINIMAL two ways:
     *   (a) every step PREFERS contiguity-preserving transfers — a transfer that
     *       keeps both bins connected always wins over a teleport at that step;
     *       teleports fire only when no clean transfer improves the balance;
     *   (b) the loop stops as soon as every bin is within 2% of a whole seat
     *       target — this pass exists to escape BAD balance, never to polish a
     *       decent map (the Uttar Pradesh shatter regression).
     * Among near-best gains the geographically closest transfer wins, so
     * unavoidable fragments stay tight; fragment_gap then judges the result.
     *
     * The caller scores the returned configuration against the contiguous original
     * under scoreBeats(): coarse-banded equality decides whether the break was worth
     * it (a ±32% Canada → yes; polishing 1.3% to 0.1% → no).
     *
     * Frac guards keep every bin inside the round-to-legal window: each bin
     * stays ≥ floorBoundary−0.5 (still rounds to ≥ floor) and < giantThreshold
     * (still rounds to ≤ ceiling). Bins are never emptied.
     *
     * EQUALIZATION MODE ($forcedTargets + $cleanOnly, round-3 tuning): instead of
     * fitting integer targets to the realized bins, chase a caller-supplied seat
     * partition (the canonical most-equal one), rank-matched to bins by population
     * each step. cleanOnly restricts every transfer to contiguity-preserving ones —
     * reps-per-district equality never buys a break.
     */
    private function breakRebalance(
        array  $bins,
        array  $childById,
        array  $centroids,
        array  $adj,
        float  $quotaPop,
        int    $budget,
        int    $floor,
        int    $ceiling,
        float  $giantThreshold,
        float  $floorBoundary,
        ?array $forcedTargets = null,
        bool   $cleanOnly = false
    ): array {
        $k = count($bins);
        if ($k < 2 || $quotaPop <= 0) return $bins;

        $bins     = array_map(fn($b) => array_values($b), $bins);
        $binPops  = array_map(fn($b) => array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $b)), $bins);
        $binFracs = array_map(fn($b) => array_sum(array_map(fn($jid) => (float) $childById[$jid]->fractional_seats, $b)), $bins);
        $overrideBoundary = $floorBoundary - 0.5;

        // Distance filter for the contiguity-preservation checks — same p90×16
        // false-positive-edge suppression as everywhere else in the pipeline.
        $allJids     = array_merge(...$bins);
        $jidSetAll   = array_flip($allJids);
        $adjDistsSq  = [];
        foreach ($allJids as $jid) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($jidSetAll[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                $adjDistsSq[] = $dx * $dx + $dy * $dy;
            }
        }
        sort($adjDistsSq);
        $p90Idx        = max(0, (int) floor(count($adjDistsSq) * 0.90) - 1);
        $maxEdgeDistSq = !empty($adjDistsSq) ? $adjDistsSq[$p90Idx] * 16.0 : PHP_FLOAT_MAX;

        // True when the child touches (within the distance filter) any member of the set.
        $touchesSet = function (string $jid, array $set) use ($adj, $centroids, $maxEdgeDistSq): bool {
            $flip = array_flip($set);
            foreach ($adj[$jid] ?? [] as $nb) {
                if (!isset($flip[$nb])) continue;
                $dx = ($centroids[$jid]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$jid]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                return true;
            }
            return false;
        };

        // Step cap (round-3 São Paulo hang): each step moves one child, and even a
        // badly split scope needs a few dozen transfers, not thousands. 3n steps
        // on a 637-child scope was a runaway budget.
        $maxSteps = min(array_sum(array_map('count', $bins)) * 3, 200);
        for ($step = 0; $step < $maxSteps; $step++) {
            // Dynamic retargeting: the integer targets follow the bins as they change.
            if ($forcedTargets !== null && count($forcedTargets) === $k) {
                // Equal-mix flavor: rank-match the forced parts to bins by
                // population — the biggest part chases the biggest bin.
                $order = array_keys($binPops);
                usort($order, fn($a, $b) => $binPops[$b] <=> $binPops[$a]);
                $parts = $forcedTargets;
                rsort($parts);
                $targets = [];
                foreach ($order as $rank => $bi) {
                    $targets[$bi] = $parts[$rank];
                }
            } else {
                $targets = $this->optimalIntegerTargets($binPops, $quotaPop, $budget, $floor, $ceiling);
            }
            if (empty($targets)) break;
            $tpops = [];
            foreach ($targets as $i => $t) $tpops[$i] = max($t * $quotaPop, 1.0);

            $maxDevOf = function (array $pops) use ($tpops): float {
                $worst = 0.0;
                foreach ($pops as $i => $p) {
                    $d = abs($p - $tpops[$i]) / $tpops[$i];
                    if ($d > $worst) $worst = $d;
                }
                return $worst;
            };
            $currentMax = $maxDevOf($binPops);
            if ($currentMax <= 0.02) break;   // every bin within 2% of a whole seat target — done, never polish

            // ── Phase 1 (CHEAP): collect improving transfers by balance gain only ──
            // Round-3 São Paulo hang fix: at 637 children the old exhaustive
            // exchange scan ran O(n²) pairs × per-candidate BFS = minutes per step.
            // Singles stay exhaustive (each trial is O(k)); exchanges only involve
            // the current WORST bin (only they can reduce the max) with member
            // lists capped at 64 largest movers. The expensive checks (contiguity
            // BFS, closest approach, island rule) run in Phase 2 on the top 48.
            $worstBin = 0; $worstDev = -1.0;
            foreach ($binPops as $bi => $bp) {
                $d = abs($bp - $tpops[$bi]) / $tpops[$bi];
                if ($d > $worstDev) { $worstDev = $d; $worstBin = $bi; }
            }
            $capMembers = function (array $b) use ($childById): array {
                if (count($b) <= 64) return $b;
                $sorted = $b;
                usort($sorted, fn($x, $y) =>
                    (((float) $childById[$y]->population) <=> ((float) $childById[$x]->population)) ?: strcmp($x, $y));
                return array_slice($sorted, 0, 64);
            };

            $cands = [];
            for ($i = 0; $i < $k; $i++) {
                for ($j = 0; $j < $k; $j++) {
                    if ($j === $i) continue;

                    // Single move c: i → j — exhaustive, each trial is O(k)
                    if (count($bins[$i]) >= 2) {
                        foreach ($bins[$i] as $cJid) {
                            $cPop  = (float) $childById[$cJid]->population;
                            $cFrac = (float) $childById[$cJid]->fractional_seats;
                            if ($binFracs[$i] - $cFrac < $overrideBoundary) continue;
                            if ($binFracs[$j] + $cFrac >= $giantThreshold) continue;
                            $trial      = $binPops;
                            $trial[$i] -= $cPop;
                            $trial[$j] += $cPop;
                            $gain = $currentMax - $maxDevOf($trial);
                            if ($gain > 1e-12) {
                                $cands[] = ['gain' => $gain, 'i' => $i, 'j' => $j, 'c' => $cJid, 'd' => null];
                            }
                        }
                    }

                    // Pairwise exchange c ↔ d — worst-bin pairs only, capped members
                    if ($i < $j && ($i === $worstBin || $j === $worstBin)) {
                        foreach ($capMembers($bins[$i]) as $cJid) {
                            $cPop  = (float) $childById[$cJid]->population;
                            $cFrac = (float) $childById[$cJid]->fractional_seats;
                            foreach ($capMembers($bins[$j]) as $dJid) {
                                $dPop  = (float) $childById[$dJid]->population;
                                $dFrac = (float) $childById[$dJid]->fractional_seats;
                                $newFracI = $binFracs[$i] - $cFrac + $dFrac;
                                $newFracJ = $binFracs[$j] - $dFrac + $cFrac;
                                if ($newFracI < $overrideBoundary || $newFracI >= $giantThreshold) continue;
                                if ($newFracJ < $overrideBoundary || $newFracJ >= $giantThreshold) continue;
                                $trial      = $binPops;
                                $trial[$i] += $dPop - $cPop;
                                $trial[$j] += $cPop - $dPop;
                                $gain = $currentMax - $maxDevOf($trial);
                                if ($gain > 1e-12) {
                                    $cands[] = ['gain' => $gain, 'i' => $i, 'j' => $j, 'c' => $cJid, 'd' => $dJid];
                                }
                            }
                        }
                    }
                }
            }
            if (empty($cands)) break;

            // ── Phase 2 (HEAVY, bounded): vet the top 48 gains ────────────────────
            usort($cands, fn($a, $b) =>
                ($b['gain'] <=> $a['gain']) ?: strcmp($a['c'] . ($a['d'] ?? ''), $b['c'] . ($b['d'] ?? '')));
            $eligible = [];
            foreach (array_slice($cands, 0, 48) as $cand) {
                $i = $cand['i']; $j = $cand['j']; $cJid = $cand['c']; $dJid = $cand['d'];
                $setI = array_values(array_filter($bins[$i], fn($x) => $x !== $cJid));
                if ($dJid === null) {
                    $dist = $this->closestApproachSq([$cJid], $bins[$j], $centroids);
                    // Edge-less members (true islands) may only move CLOSER — never
                    // ride as balance ballast to a farther bin ("keep the
                    // non-contiguous pieces as close together as I can").
                    if (empty($adj[$cJid]) && $dist >= $this->closestApproachSq([$cJid], $setI, $centroids)) continue;
                    // Clean = neither bin's fragment count grows: c touches its new
                    // bin, and the donor keeps (or improves) its piece count — a bin
                    // already carrying an island can still donate cleanly.
                    $clean = $touchesSet($cJid, $bins[$j])
                        && $this->fragmentCount($setI, $adj, $centroids, $maxEdgeDistSq)
                            <= $this->fragmentCount($bins[$i], $adj, $centroids, $maxEdgeDistSq);
                } else {
                    $setJ = array_values(array_filter($bins[$j], fn($x) => $x !== $dJid));
                    $dc = $this->closestApproachSq([$cJid], $setJ, $centroids);
                    $dd = $this->closestApproachSq([$dJid], $setI, $centroids);
                    // Island monotone rule, both directions.
                    if (empty($adj[$cJid]) && $dc >= $this->closestApproachSq([$cJid], $setI, $centroids)) continue;
                    if (empty($adj[$dJid]) && $dd >= $this->closestApproachSq([$dJid], $setJ, $centroids)) continue;
                    $dist = $dc + $dd;
                    // Clean = neither post-exchange bin's fragment count grows.
                    $setI[] = $dJid;
                    $setJ[] = $cJid;
                    $clean = $this->fragmentCount($setI, $adj, $centroids, $maxEdgeDistSq)
                            <= $this->fragmentCount($bins[$i], $adj, $centroids, $maxEdgeDistSq)
                        && $this->fragmentCount($setJ, $adj, $centroids, $maxEdgeDistSq)
                            <= $this->fragmentCount($bins[$j], $adj, $centroids, $maxEdgeDistSq);
                }
                $eligible[] = $cand + ['dist' => $dist, 'clean' => $clean];
            }
            if (empty($eligible)) break;

            // Contiguity-preserving transfers always outrank teleports at each step —
            // breaks fire only when NO clean transfer improves the balance.
            $cleanCands = array_values(array_filter($eligible, fn($c) => $c['clean']));
            if ($cleanOnly && empty($cleanCands)) break;   // equal-mix mode never buys a break
            if (!empty($cleanCands)) {
                $eligible = $cleanCands;
            }

            // Best balance gain wins; among near-best (≥95% of the best gain) the
            // geographically closest transfer wins — fragments stay tight.
            $maxGain = 0.0;
            foreach ($eligible as $c) {
                if ($c['gain'] > $maxGain) $maxGain = $c['gain'];
            }
            $chosen = null;
            foreach ($eligible as $c) {
                if ($c['gain'] < 0.95 * $maxGain) continue;
                if ($chosen === null || $c['dist'] < $chosen['dist']) $chosen = $c;
            }

            // Apply the chosen transfer
            $i = $chosen['i']; $j = $chosen['j']; $cJid = $chosen['c'];
            $cPop  = (float) $childById[$cJid]->population;
            $cFrac = (float) $childById[$cJid]->fractional_seats;
            $bins[$i]      = array_values(array_filter($bins[$i], fn($x) => $x !== $cJid));
            $bins[$j][]    = $cJid;
            $binPops[$i]  -= $cPop;  $binPops[$j]  += $cPop;
            $binFracs[$i] -= $cFrac; $binFracs[$j] += $cFrac;
            if ($chosen['d'] !== null) {
                $dJid  = $chosen['d'];
                $dPop  = (float) $childById[$dJid]->population;
                $dFrac = (float) $childById[$dJid]->fractional_seats;
                $bins[$j]      = array_values(array_filter($bins[$j], fn($x) => $x !== $dJid));
                $bins[$i][]    = $dJid;
                $binPops[$j]  -= $dPop;  $binPops[$i]  += $dPop;
                $binFracs[$j] -= $dFrac; $binFracs[$i] += $dFrac;
            }
        }

        return $bins;
    }

    /**
     * Land the pool budget exactly — the feasibility-aware boundary nudge
     * (operator exactness rule 2026-07-13; Draft-9 China/Earth rematch).
     *
     * Under the seating law every bin seats round(frac) independently, so the
     * pool's seated total is Σ round(frac_i). When drawn shares miss whole
     * multiples that sum drifts off the pool budget. This pass repairs the
     * DRAWING: per unit of drift it enumerates every real move of one member
     * from a multi-member donor to any other bin such that the two bins'
     * combined rounded seats change by exactly the needed unit — a donor
     * crossing DOWN through its .5 boundary while the receiver's round holds,
     * or a receiver crossing UP while the donor's holds — with both bins kept
     * inside the round-to-legal window (≥ floorBoundary−0.5, < giantThreshold).
     * Among feasible nudges the closest-fragment one wins (breaks are
     * purchasable, pieces stay close), and edge-less members (islands) only
     * ever move CLOSER — never as ballast.
     *
     * It cannot chase impossible targets by construction — that was the
     * failure of walking toward optimalIntegerTargets here: the optimizer is
     * indivisibility-blind and kept demanding the arithmetically-cheapest
     * correction from single-member districts (China's 7.560 province, +1
     * shipped; Earth's single-country districts, +2 shipped) while feasible
     * corrections sat one rank down the cost list. When no feasible nudge
     * exists at all (indivisible-atom pools), the drift ships honestly under
     * the undercount flag — the pin-16 fallback.
     */
    private function landPoolBudget(
        array $bins,
        array $childById,
        array $centroids,
        array $adj,
        float $quotaPop,
        int   $budget,
        int   $floor,
        int   $ceiling,
        float $giantThreshold,
        float $floorBoundary
    ): array {
        if ($quotaPop <= 0) return $bins;
        $bins = array_values(array_filter($bins, fn($b) => !empty($b)));
        $binCount      = count($bins);
        // Dominant-atom fix (2026-08-26): nearest everywhere (see Step 11).
        $guardLo       = $floorBoundary - 0.5;

        $seatOf = fn(float $f) => min($ceiling, max(1, (int) round($f)));
        $fracs  = array_map(
            fn($b) => array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $b)) / $quotaPop,
            $bins
        );
        $seats = array_map($seatOf, $fracs);
        $drift = array_sum($seats) - $budget;

        for ($step = 0; $drift !== 0 && $step < 8; $step++) {
            $need = $drift > 0 ? -1 : 1;
            $best = null; // [distSq, donorIdx, jid, recvIdx, donorFrac', recvFrac']
            foreach ($bins as $di => $donor) {
                if (count($donor) < 2) continue;             // a bin is never emptied
                foreach ($donor as $jid) {
                    $mf = ((float) $childById[$jid]->population) / $quotaPop;
                    if ($mf <= 0.0) continue;
                    $df = $fracs[$di] - $mf;
                    if ($df < $guardLo) continue;            // donor stays round-to-legal
                    $dSeat = $seatOf($df);
                    foreach ($bins as $ri => $recv) {
                        if ($ri === $di) continue;
                        $rf = $fracs[$ri] + $mf;
                        if ($rf >= $giantThreshold) continue; // receiver stays round-to-legal
                        $rSeat = $seatOf($rf);
                        if (($dSeat - $seats[$di]) + ($rSeat - $seats[$ri]) !== $need) continue;
                        $dist = $this->closestApproachSq([$jid], $recv, $centroids);
                        if (empty($adj[$jid])) {
                            // island monotone rule: edge-less members only move closer
                            $rest = array_values(array_filter($donor, static fn($x) => $x !== $jid));
                            if (!empty($rest) && $dist >= $this->closestApproachSq([$jid], $rest, $centroids)) continue;
                        }
                        if ($best === null || $dist < $best[0]) {
                            $best = [$dist, $di, $jid, $ri, $df, $rf];
                        }
                    }
                }
            }
            // Exchange arm (the Draft-10 Ethiopia class): when no single move
            // can cross exactly one boundary — every candidate either flips
            // BOTH bins' rounds (net 0) or strands a sub-window remainder —
            // a pairwise exchange still can (real case: Addis Ababa out of
            // the 7.69 bin for Afar out of the 4.62 bin → donor 6.83 rounds
            // 7, receiver 5.48 holds 5, net −1). Single moves stay preferred:
            // less displacement.
            if ($best === null) {
                foreach ($bins as $di => $donor) {
                    if (count($donor) < 2) continue;
                    foreach ($donor as $jid) {
                        $mf = ((float) $childById[$jid]->population) / $quotaPop;
                        if ($mf <= 0.0 || empty($adj[$jid])) continue; // islands never swap as ballast
                        foreach ($bins as $ri => $recv) {
                            if ($ri === $di || count($recv) < 2) continue;
                            foreach ($recv as $backJid) {
                                $bf = ((float) $childById[$backJid]->population) / $quotaPop;
                                if ($bf <= 0.0 || $bf >= $mf || empty($adj[$backJid])) continue;
                                $df = $fracs[$di] - $mf + $bf;
                                $rf = $fracs[$ri] + $mf - $bf;
                                if ($df < $guardLo || $df >= $giantThreshold) continue;
                                if ($rf < $guardLo || $rf >= $giantThreshold) continue;
                                if (($seatOf($df) - $seats[$di]) + ($seatOf($rf) - $seats[$ri]) !== $need) continue;
                                $dist = $this->closestApproachSq([$jid], $recv, $centroids)
                                      + $this->closestApproachSq([$backJid], $donor, $centroids);
                                if ($best === null || $dist < $best[0]) {
                                    $best = [$dist, $di, $jid, $ri, $df, $rf, $backJid];
                                }
                            }
                        }
                    }
                }
            }
            if ($best === null) break;                        // no feasible nudge — ships under the flag
            $backJid = $best[6] ?? null;
            [, $di, $jid, $ri, $df, $rf] = $best;
            $bins[$di] = array_values(array_diff($bins[$di], [$jid]));
            $bins[$ri][] = $jid;
            if ($backJid !== null) {
                $bins[$ri] = array_values(array_diff($bins[$ri], [$backJid]));
                $bins[$di][] = $backJid;
            }
            $fracs[$di] = $df;
            $fracs[$ri] = $rf;
            $seats[$di] = $seatOf($df);
            $seats[$ri] = $seatOf($rf);
            $drift = array_sum($seats) - $budget;
        }

        return $bins;
    }

    /**
     * Land a target seat VECTOR — the canonical-mix landing pass (round 11,
     * the operator's Draft-11 spread flags: Hubei 8+6 where 7+7 exists,
     * Oromia 8+5 where a clean 7+6 is one border-zone away, Vietnam 9+9+7,
     * Russia's k=4 9+9+9+9 lost to null builders, Japan/Ethiopia/Philippines
     * archipelago mixes).
     *
     * The old equalizer (breakRebalance toward canonical parts) chased
     * arithmetic targets without checking which moves EXIST and stalled —
     * the same target-fixation disease landPoolBudget cured for budget
     * drift. This is the generalization: given per-bin integer targets
     * (rank-matched to bins by fractional, biggest to biggest, re-matched
     * after every applied step), walk only feasible member moves that
     * strictly reduce the total seat mismatch Σ|round(frac_i) − target_i|,
     * until every bin rounds to its target or no feasible step remains.
     *
     * Move preference mirrors the doctrine: tier 1 = the member has an
     * adjacency edge into the receiver (joins contiguously); tier 2 = any
     * move (breaks purchasable, closest fragment first, islands only ever
     * move closer); tier 3 = pairwise exchange (only when no single move
     * improves; islands never swap). Both bins stay inside the
     * round-to-legal window at every step, and bins are never emptied.
     * Because canonical targets sum to the pool budget, landing the vector
     * preserves budget exactness. The caller judges the result under the
     * full comparator — this pass proposes, scoreBeats disposes.
     */
    private function landSeatVector(
        array $bins,
        array $targets,
        array $childById,
        array $centroids,
        array $adj,
        float $quotaPop,
        int   $floor,
        int   $ceiling,
        float $giantThreshold,
        float $floorBoundary
    ): array {
        if ($quotaPop <= 0 || count($targets) !== count(array_filter($bins, fn($b) => !empty($b)))) {
            return $bins;
        }
        $bins    = array_values(array_filter($bins, fn($b) => !empty($b)));
        $guardLo = $floorBoundary - 0.5;
        $seatOf  = fn(float $f) => max($floor, min($ceiling, (int) round($f)));

        $fracs = array_map(
            fn($b) => array_sum(array_map(fn($jid) => (float) $childById[$jid]->population, $b)) / $quotaPop,
            $bins
        );

        // Rank-match: biggest target to biggest bin (by fractional).
        $matchTargets = function (array $fracs) use ($targets): array {
            $tSorted = $targets;
            rsort($tSorted);
            $order = array_keys($fracs);
            usort($order, fn($a, $b) => $fracs[$b] <=> $fracs[$a]);
            $out = [];
            foreach ($order as $rank => $bi) $out[$bi] = $tSorted[$rank];
            return $out;
        };

        $binHasEdgeFrom = function (string $jid, array $bin) use ($adj): bool {
            $set = array_flip($bin);
            foreach ($adj[$jid] ?? [] as $nb) {
                if (isset($set[$nb])) return true;
            }
            return false;
        };

        // TWO PHASES (the Hubei receiver-break lesson): phase 1 attempts the
        // entire landing BREAK-FREE — only tier-1 moves (member joins the
        // receiver contiguously) that pass the donor-integrity veto, so a
        // contiguous scope lands its canonical mix with zero new fragments
        // when such a path exists. Only if the mix is still unlanded does
        // phase 2 open the cross-gap moves (tier 2) and exchanges that
        // scattered pools genuinely need — and the comparator gate judges
        // whatever those cost.
        foreach ([false, true] as $allowBreaks) {
        for ($step = 0; $step < 48; $step++) {
            $tgt   = $matchTargets($fracs);
            $seats = array_map($seatOf, $fracs);
            $mismatch = 0;
            foreach ($seats as $i => $s) $mismatch += abs($s - $tgt[$i]);
            if ($mismatch === 0) break 2;

            // Improvement is LEXICOGRAPHIC: first the integer seat mismatch,
            // then the continuous distance Σ|frac − target|. The second term
            // walks plateaus (the Hubei class: counties of 0.1–0.36 fracs can
            // never cross a 0.9 gap in one hop — every early step is
            // integer-neutral and only the continuous distance shows progress
            // until the boundary finally flips).
            $cands = []; // [dMismatch, tier, distSq, di, jid, ri, df, rf, backJid|null]
            foreach ($bins as $di => $donor) {
                if (count($donor) < 2) continue;
                foreach ($donor as $jid) {
                    $mf = ((float) $childById[$jid]->population) / $quotaPop;
                    if ($mf <= 0.0) continue;
                    $df = $fracs[$di] - $mf;
                    if ($df < $guardLo) continue;
                    foreach ($bins as $ri => $recv) {
                        if ($ri === $di) continue;
                        $rf = $fracs[$ri] + $mf;
                        if ($rf >= $giantThreshold) continue;
                        $dMis = (abs($seatOf($df) - $tgt[$di]) + abs($seatOf($rf) - $tgt[$ri]))
                              - (abs($seats[$di] - $tgt[$di]) + abs($seats[$ri] - $tgt[$ri]));
                        $dCont = (abs($df - $tgt[$di]) + abs($rf - $tgt[$ri]))
                               - (abs($fracs[$di] - $tgt[$di]) + abs($fracs[$ri] - $tgt[$ri]));
                        if ($dMis > 0 || ($dMis === 0 && $dCont >= -1e-9)) continue;
                        $dist = $this->closestApproachSq([$jid], $recv, $centroids);
                        if (empty($adj[$jid])) {
                            $rest = array_values(array_filter($donor, static fn($x) => $x !== $jid));
                            if (!empty($rest) && $dist >= $this->closestApproachSq([$jid], $rest, $centroids)) continue;
                            $tier = 2;                        // islands never count as clean joins
                        } else {
                            $tier = $binHasEdgeFrom($jid, $recv) ? 1 : 2;
                        }
                        if (!$allowBreaks && $tier !== 1) continue;   // phase 1: break-free only
                        $cands[] = [$dMis, $tier, $dist, $di, $jid, $ri, $df, $rf, null];
                    }
                }
            }
            // Donor-integrity veto (the Hubei/Japan pre-flight lesson): tier 1
            // guarantees the member JOINS the receiver contiguously but says
            // nothing about what it leaves behind — pulling a border county
            // can detach a corner of the donor, and the comparator gate then
            // rightly discards the whole landing for the new break. Try
            // candidates best-first and veto any single move that increases
            // the donor's fragment count.
            usort($cands, fn($a, $b) => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]) ?: ($a[2] <=> $b[2]));
            $best = null;
            // The donor's BEFORE count is invariant across this loop — $bins is
            // not mutated until after $best is chosen — so it is computed once
            // per donor instead of once per candidate. At k=2 the 40 candidates
            // share at most two donors, which is 40 full graph traversals per
            // step collapsing to two. Pure memoization: fragmentCount reads only
            // its arguments, so the veto reaches the identical verdict.
            $beforeMemo = [];
            foreach (array_slice($cands, 0, 40) as $cand) {
                [, , , $di, $jid] = $cand;
                $before = $beforeMemo[$di] ??= $this->fragmentCount($bins[$di], $adj, $centroids, PHP_FLOAT_MAX);
                $rest   = array_values(array_filter($bins[$di], static fn($x) => $x !== $jid));
                $after  = $this->fragmentCount($rest, $adj, $centroids, PHP_FLOAT_MAX);
                if ($after > $before) continue;
                $best = $cand;
                break;
            }
            if ($best === null && $allowBreaks) {
                // Exchange fallback — no single move improves (the Draft-10
                // Ethiopia lesson, generalized): trade a bigger member out
                // for a smaller one back. Islands never swap as ballast.
                // Exchanges stay strict on the INTEGER mismatch — plateau
                // exchanges would churn without converging.
                foreach ($bins as $di => $donor) {
                    if (count($donor) < 2) continue;
                    foreach ($donor as $jid) {
                        $mf = ((float) $childById[$jid]->population) / $quotaPop;
                        if ($mf <= 0.0 || empty($adj[$jid])) continue;
                        foreach ($bins as $ri => $recv) {
                            if ($ri === $di || count($recv) < 2) continue;
                            foreach ($recv as $backJid) {
                                $bf = ((float) $childById[$backJid]->population) / $quotaPop;
                                if ($bf <= 0.0 || $bf >= $mf || empty($adj[$backJid])) continue;
                                $df = $fracs[$di] - $mf + $bf;
                                $rf = $fracs[$ri] + $mf - $bf;
                                if ($df < $guardLo || $df >= $giantThreshold) continue;
                                if ($rf < $guardLo || $rf >= $giantThreshold) continue;
                                $delta = (abs($seatOf($df) - $tgt[$di]) + abs($seatOf($rf) - $tgt[$ri]))
                                       - (abs($seats[$di] - $tgt[$di]) + abs($seats[$ri] - $tgt[$ri]));
                                if ($delta >= 0) continue;
                                $dist = $this->closestApproachSq([$jid], $recv, $centroids)
                                      + $this->closestApproachSq([$backJid], $donor, $centroids);
                                if ($best === null || $dist < $best[2]) {
                                    $best = [$delta, 3, $dist, $di, $jid, $ri, $df, $rf, $backJid];
                                }
                            }
                        }
                    }
                }
            }
            if ($best === null) break;                        // phase exhausted — next phase or ship partial
            [, , , $di, $jid, $ri, $df, $rf, $backJid] = $best;
            $bins[$di] = array_values(array_diff($bins[$di], [$jid]));
            $bins[$ri][] = $jid;
            if ($backJid !== null) {
                $bins[$ri] = array_values(array_diff($bins[$ri], [$backJid]));
                $bins[$di][] = $backJid;
            }
            $fracs[$di] = $df;
            $fracs[$ri] = $rf;
        }
        }

        // Post-landing balance polish (the Oromia lesson): crossing a rounding
        // boundary with whatever member EXISTS can leave the landed mix at
        // ugly deviations (a 1.2-frac zone where the ideal transfer was 0.6).
        // The old clean equalizer is the right FINISHER — walk balance toward
        // the landed targets with contiguity-preserving transfers only. It
        // needs fractional_seats on the children (present on every engine
        // path; unit fixtures without it skip the polish).
        $sample = null;
        foreach ($bins as $b) { if (!empty($b)) { $sample = $childById[$b[0]] ?? null; break; } }
        if ($sample !== null && property_exists($sample, 'fractional_seats')) {
            $tSorted = $targets;
            rsort($tSorted);
            $bins = $this->breakRebalance(
                $bins, $childById, $centroids, $adj, $quotaPop, array_sum($targets),
                $floor, $ceiling, $giantThreshold, $floorBoundary, $tSorted, true
            );
        }

        return $bins;
    }

    /**
     * Should the border-first fast path run on this component? (round 13, the
     * São Paulo runtime.)
     *
     * The decision is a deterministic function of the GRAPH, never of elapsed
     * time. A wall-clock gate would make a Raspberry Pi and a server draw
     * DIFFERENT maps from identical data — the ETL law's "derive from host"
     * governs SIZING (lanes, memory, chunk width); the drawing itself must stay
     * host-invariant. The projection mirrors what the search actually costs:
     * n seed sets, each an O(n + e) traversal, once per k.
     */
    private function lineFirstEngaged(array $component, array $adj, array $kCandidates, string $mode): bool
    {
        if ($mode === 'always') return true;
        if ($mode !== 'auto' && $mode !== 'shadow') return false;

        // TWO DISTRICTS ONLY (operator rule, 2026-08-30, the São Paulo /
        // Russia / Texas triage): one blade yields two sides, so the line
        // is the definitive tool exactly when the pool lands two districts
        // — knowable upfront from the seat budget alone. Bigger pools
        // (Russia, Texas) skip the sweep entirely and pay nothing.
        if (! in_array(2, $kCandidates, true) || max($kCandidates) > 2) {
            return false;
        }

        // Shadow uses the SAME gate as auto — measuring a population you would
        // never have acted on tells you nothing about the flip.
        $n      = count($component);
        $inComp = array_flip($component);
        $e      = 0;
        foreach ($component as $jid) {
            foreach ($adj[$jid] ?? [] as $nb) {
                if (isset($inComp[$nb])) $e++;
            }
        }

        return ($n * ($n + $e) * max(1, count($kCandidates)))
            >= (float) config('cga.districting.line_first_ops', 2000000);
    }

    /**
     * The best polished border-first candidate across every k (round 13).
     *
     * This is the operator's own method, run FIRST instead of twelfth-of-
     * thirty-six: sweep a line, cut the MEMBER LIST at the whole-seat
     * population boundary — never the land, so real borders are honoured for
     * free and no jurisdiction is ever split — polish, and score. It uses the
     * same generators, the same polish and the same comparator as the k-loop;
     * it only changes the ORDER in which they run.
     *
     * `clean` reports whether the result satisfies the doctrine's own prefix
     * keys (exact budget, inside the acceptability band, whole, and a seat mix
     * no worse than canonical). Reading scoreRank rather than restating 4.0 /
     * 10.0 means the gate can never drift from the ladder: re-tune the bands
     * and this follows automatically. cut_length, necks and Rg² are
     * deliberately NOT gated — those are qualities, and the premise of the
     * whole path is that a chosen border beats a grown one on exactly those.
     *
     * @return array{bins: array<int, list<string>>, score: array<string, mixed>, clean: bool, k: int}|null
     */
    private function lineFirstCandidate(
        array    $component,
        array    $childById,
        array    $adj,
        array    $centroids,
        array    $kCandidates,
        int      $compBudget,
        float    $compBinPop,
        float    $quotaPopC,
        int      $floor,
        int      $ceiling,
        float    $giantThreshold,
        float    $floorBoundary,
        callable $virtualize,
        ?float   $compEdgeCapSq
    ): ?array {
        if ($quotaPopC <= 0.0) return null;

        $bestBins = null; $bestScore = null; $bestK = null;
        $polishN  = max(1, (int) config('cga.districting.line_first_polish', 3));

        foreach ($kCandidates as $k) {
            $parts = $this->canonicalPartition($compBudget, $k, $floor, $ceiling);
            if ($parts === null) continue;
            $raw = $this->bisectionCandidates($component, $childById, $adj, $centroids, $compBudget, $k, $quotaPopC, $floor, $ceiling);
            if ($raw === []) continue;

            // Score the raw cuts (cheap — no polish) and take only the best few
            // into the expensive refinement.
            $ranked = [];
            foreach ($raw as $bins) {
                $eff      = max(count($bins), $compBudget);
                $ranked[] = [$bins, $this->scoreConfiguration($virtualize($bins), $childById, $adj, $compBinPop, $eff, $floor, $ceiling, $floorBoundary)];
            }
            usort($ranked, fn ($a, $b) => $this->scoreBeats($a[1], $b[1]) ? -1 : ($this->scoreBeats($b[1], $a[1]) ? 1 : 0));

            foreach (array_slice($ranked, 0, $polishN) as [$bins, $rawScore]) {
                $bins = $this->breakRebalance($bins, $childById, $centroids, $adj, $quotaPopC, $compBudget, $floor, $ceiling, $giantThreshold, $floorBoundary, $parts, true);
                $bins = $this->geographicSeedExpansion($component, $childById, $adj, $centroids, [], $giantThreshold, $floorBoundary, false, $compBudget, $bins, $compEdgeCapSq);
                if (!$bins) continue;
                $eff   = max(count($bins), $compBudget);
                $score = $this->scoreConfiguration($virtualize($bins), $childById, $adj, $compBinPop, $eff, $floor, $ceiling, $floorBoundary);
                if ($bestScore === null || $this->scoreBeats($score, $bestScore)) {
                    $bestBins = $bins; $bestScore = $score; $bestK = $k;
                }
            }
        }
        if ($bestBins === null || $bestScore === null) return null;

        $rank      = $this->scoreRank($bestScore);
        $live      = array_values(array_filter($bestBins, fn ($b) => !empty($b)));
        $livePart  = $this->canonicalPartition($compBudget, count($live), $floor, $ceiling);
        $clean     = $rank[0] === 0        // BUDGET EXACTNESS — drift is always wrong
            && $rank[1] === 0              // average balance inside acceptability
            && $rank[2] === 0              // worst district inside acceptability
            && $rank[3] === 0              // whole: no contiguity breaks
            && $livePart !== null
            && $bestScore['seat_spread'] <= (max($livePart) - min($livePart));

        return ['bins' => $bestBins, 'score' => $bestScore, 'clean' => $clean, 'k' => (int) $bestK];
    }

    /**
     * Border-first bisection candidates (round 12, the São Paulo snake).
     *
     * Growth-based generators leave the border as an emergent scar; this one
     * CHOOSES the border, the way the operator draws: sweep a straight line
     * across the scope in 12 directions, sort members by projection, cut the
     * prefix at the canonical population boundary (the whole-seat multiple),
     * hand stray fragments to the side that keeps each bin one piece, and
     * recurse on the halves for k > 2. Every candidate is a full k-way
     * partition; the caller polishes and scores it like any other — the
     * cut_length key recognizes a genuinely short border on sight.
     *
     * @return list<array<int, list<string>>>  up to 12 candidate bin sets
     */
    private function bisectionCandidates(
        array $component,
        array $childById,
        array $adj,
        array $centroids,
        int   $budget,
        int   $k,
        float $quotaPop,
        int   $floor,
        int   $ceiling
    ): array {
        if ($k < 2 || $quotaPop <= 0 || count($component) < $k) return [];
        $parts = $this->canonicalPartition($budget, $k, $floor, $ceiling);
        if ($parts === null) return [];

        $candidates = [];
        for ($d = 0; $d < 12; $d++) {
            $theta = M_PI * $d / 12.0;
            $ux = cos($theta);
            $uy = sin($theta);
            $bins = $this->bisectRecurse($component, $parts, $childById, $adj, $centroids, $quotaPop, $ux, $uy);
            if ($bins !== null && count($bins) === $k) {
                $candidates[] = $bins;
            }
        }
        return $candidates;
    }

    /**
     * One recursive level of the bisection: split the target seat vector into
     * two halves, cut the member list at the halves' population boundary along
     * the sweep direction, repair strays so each side is one piece per side
     * where possible, recurse. Sub-levels reuse the top-level direction — the
     * candidate DIVERSITY comes from the 12 top-level sweeps, and the
     * comparator picks among the finished partitions.
     */
    private function bisectRecurse(
        array $members,
        array $parts,
        array $childById,
        array $adj,
        array $centroids,
        float $quotaPop,
        float $ux,
        float $uy
    ): ?array {
        if (count($parts) === 1) {
            return [array_values($members)];
        }
        $k1 = intdiv(count($parts), 2);
        $partsA = array_slice($parts, 0, $k1);
        $partsB = array_slice($parts, $k1);
        $targetA = array_sum($partsA) * $quotaPop;

        // Sort by projection onto the sweep direction (stable via id).
        $sorted = array_values($members);
        usort($sorted, function ($a, $b) use ($centroids, $ux, $uy) {
            $pa = $centroids[$a]['x'] * $ux + $centroids[$a]['y'] * $uy;
            $pb = $centroids[$b]['x'] * $ux + $centroids[$b]['y'] * $uy;
            return ($pa <=> $pb) ?: strcmp($a, $b);
        });

        // Cut where the running population crosses the canonical boundary,
        // choosing the nearer of the two adjacent cuts.
        $acc = 0.0;
        $cutIdx = count($sorted) - 1;
        foreach ($sorted as $i => $jid) {
            $next = $acc + (float) $childById[$jid]->population;
            if ($next >= $targetA) {
                $cutIdx = (($targetA - $acc) < ($next - $targetA)) ? $i - 1 : $i;
                break;
            }
            $acc = $next;
        }
        if ($cutIdx < 0 || $cutIdx >= count($sorted) - 1) return null; // degenerate cut
        $sideA = array_slice($sorted, 0, $cutIdx + 1);
        $sideB = array_slice($sorted, $cutIdx + 1);

        // Stray repair: a straight cut through a jagged adjacency graph leaves
        // slivers marooned on the wrong side. Keep each side's LARGEST
        // connected piece and hand every smaller fragment to the other side —
        // one pass each way, majority piece wins.
        [$sideA, $sideB] = $this->keepLargestPiece($sideA, $sideB, $adj, $centroids);
        [$sideB, $sideA] = $this->keepLargestPiece($sideB, $sideA, $adj, $centroids);
        if (count($sideA) === 0 || count($sideB) === 0) return null;

        $left  = $this->bisectRecurse($sideA, $partsA, $childById, $adj, $centroids, $quotaPop, $ux, $uy);
        $right = $this->bisectRecurse($sideB, $partsB, $childById, $adj, $centroids, $quotaPop, $ux, $uy);
        if ($left === null || $right === null) return null;
        return array_merge($left, $right);
    }

    /** Keep $side's largest connected fragment; smaller fragments join $other. */
    private function keepLargestPiece(array $side, array $other, array $adj, array $centroids): array
    {
        if (count($side) <= 1) return [array_values($side), array_values($other)];
        $inSide = array_flip($side);
        $seen = []; $fragments = [];
        foreach ($side as $start) {
            if (isset($seen[$start])) continue;
            $frag = []; $q = [$start]; $seen[$start] = true;
            while ($q) {
                $cur = array_pop($q);
                $frag[] = $cur;
                foreach ($adj[$cur] ?? [] as $nb) {
                    if (isset($inSide[$nb]) && !isset($seen[$nb])) { $seen[$nb] = true; $q[] = $nb; }
                }
            }
            $fragments[] = $frag;
        }
        if (count($fragments) <= 1) return [array_values($side), array_values($other)];
        usort($fragments, fn($a, $b) => count($b) <=> count($a));
        $keep = $fragments[0];
        for ($f = 1, $n = count($fragments); $f < $n; $f++) {
            $other = array_merge($other, $fragments[$f]);
        }
        return [array_values($keep), array_values($other)];
    }

    /**
     * Closest approach between two bins: the minimum squared centroid distance
     * over member pairs. THE proximity metric for every attachment decision —
     * an orphan belongs to the bin whose SHORE is nearest, not whose unweighted
     * centroid is nearest (a spread-out bin's centroid sits far from its own
     * coastline: the Zhoushan-to-west-Zhejiang mis-attachment, round-2 rematch).
     */
    private function closestApproachSq(array $aJids, array $bJids, array $centroids): float
    {
        // ANTIMERIDIAN-AWARE (found on the operator's iteration-13 walk prep,
        // 2026-08-24): raw longitude deltas measured Guam (+144°) as 226° from
        // Florida but 299° from Hawaii, so the attachment law genuinely
        // believed the US EAST COAST was Guam's nearest host — the direct
        // mechanism behind the trans-oceanic grab-bag districts the operator
        // vetoed, and the reason wrap-inflated Pacific gaps saturated the
        // fragment-gap bands until they stopped discriminating. Longitude
        // wraps at ±180: the shorter way around is the distance.
        $best = PHP_FLOAT_MAX;
        foreach ($aJids as $a) {
            $ax = $centroids[$a]['x'] ?? 0.0;
            $ay = $centroids[$a]['y'] ?? 0.0;
            foreach ($bJids as $b) {
                $dx = abs($ax - ($centroids[$b]['x'] ?? 0.0));
                if ($dx > 180.0) $dx = 360.0 - $dx;
                $dy = $ay - ($centroids[$b]['y'] ?? 0.0);
                $d  = $dx * $dx + $dy * $dy;
                if ($d < $best) $best = $d;
            }
        }
        return $best;
    }

    /**
     * Distance-filtered fragment count for a set of jids (connected components
     * of the induced subgraph). The "clean transfer" test compares fragment
     * counts before and after: a bin that already carries an island is
     * permanently disconnected, and demanding full connectivity would freeze
     * it out of every clean rebalance (the France/Tanzania post-attachment
     * class) — non-worsening is the honest criterion.
     */
    private function fragmentCount(array $jids, array $adj, array $centroids, float $maxEdgeDistSq): int
    {
        $n = count($jids);
        if ($n <= 1) return $n;
        $set   = array_flip($jids);
        $seen  = [];
        $frags = 0;
        foreach ($jids as $start) {
            if (isset($seen[$start])) continue;
            $frags++;
            $q  = [$start];
            $qh = 0;
            $seen[$start] = true;
            while (isset($q[$qh])) {
                $cur = $q[$qh++];
                foreach ($adj[$cur] ?? [] as $nb) {
                    if (!isset($set[$nb]) || isset($seen[$nb])) continue;
                    $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                    $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                    if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                    $seen[$nb] = true;
                    $q[] = $nb;
                }
            }
        }
        return $frags;
    }

    /**
     * Distance-filtered BFS connectivity test for a set of jids.
     * Same false-positive edge filter as everywhere else in the expansion pipeline.
     */
    private function connectedSet(array $jids, array $adj, array $centroids, float $maxEdgeDistSq): bool
    {
        $n = count($jids);
        if ($n <= 1) return true;
        $set = array_flip($jids);
        $vis = [$jids[0] => true];
        $q   = [$jids[0]];
        $qh  = 0;
        while (isset($q[$qh])) {
            $cur = $q[$qh++];
            foreach ($adj[$cur] ?? [] as $nb) {
                if (!isset($set[$nb]) || isset($vis[$nb])) continue;
                $dx = ($centroids[$cur]['x'] ?? 0.0) - ($centroids[$nb]['x'] ?? 0.0);
                $dy = ($centroids[$cur]['y'] ?? 0.0) - ($centroids[$nb]['y'] ?? 0.0);
                if ($dx * $dx + $dy * $dy > $maxEdgeDistSq) continue;
                $vis[$nb] = true;
                $q[]      = $nb;
            }
        }
        return count($vis) === $n;
    }

    /**
     * Compute the average centroid of a set of jurisdictions.
     * Used for cross-component post-repair merging (e.g. joining island bins to mainland bins).
     */
    private function binCentroid(array $jids, array $centroids): array
    {
        $x = 0.0;
        $y = 0.0;
        $n = count($jids);
        foreach ($jids as $jid) {
            $x += $centroids[$jid]['x'] ?? 0.0;
            $y += $centroids[$jid]['y'] ?? 0.0;
        }
        return [
            'x' => $n > 0 ? $x / $n : 0.0,
            'y' => $n > 0 ? $y / $n : 0.0,
        ];
    }

    /**
     * Publish granular phase progress for an in-flight mass operation.
     * The Vue side polls /mass-status every 2.5 s and displays the latest
     * snapshot. Cache::put is independent of any open DB transaction, so
     * progress is visible to other backends even mid-tx.
     *
     * Pass a partial array — keys are merged into the existing snapshot so
     * a phase change doesn't clobber unrelated fields like `completed`.
     *
     * Pass `$reset = true` when starting a fresh operation so stale fields
     * from a previous run (e.g., scope_started_at, current_scope, phase_total)
     * don't leak through the merge. Without this flag the UI shows a confusing
     * "Queued — waiting for worker" paired with "5m 12s on scope" leftover
     * from a previous Sudan run.
     */
    /**
     * Start a named step timer (2026-08-09, the São Paulo runtime). Nestable by
     * label, monotonic, and cheap enough to sit in a generator loop: a
     * re-opened label keeps the earliest start, so a timer opened per iteration
     * measures the whole span rather than the last lap.
     */
    public function stepBegin(string $label): void
    {
        if ($this->stepTimingsOn ??= (bool) config('cga.districting.step_timings', true)) {
            $this->stepOpen[$label] ??= hrtime(true);
        }
    }

    /** Close a named step timer and fold its elapsed ms into the record. */
    public function stepEnd(string $label): void
    {
        if (! isset($this->stepOpen[$label])) {
            return;
        }
        $this->stepMs[$label] = round(($this->stepMs[$label] ?? 0.0)
            + (hrtime(true) - $this->stepOpen[$label]) / 1_000_000, 1);
        $this->stepN[$label]  = ($this->stepN[$label] ?? 0) + 1;
        unset($this->stepOpen[$label]);
    }

    /**
     * Record facts beside the timers (2026-09-02): a cap, a gate, a count.
     * Merged per label; published under step_timings.meta with the ms and n.
     */
    private function stepNote(string $label, array $facts): void
    {
        if ($this->stepTimingsOn ??= (bool) config('cga.districting.step_timings', true)) {
            $this->stepMeta[$label] = array_merge($this->stepMeta[$label] ?? [], $facts);
        }
    }

    /** The step_timings record as published: ms, n, and meta when any fact was recorded. */
    private function stepTimingsPayload(): array
    {
        $payload = ['ms' => $this->stepMs, 'n' => $this->stepN];
        if ($this->stepMeta !== []) {
            $payload['meta'] = $this->stepMeta;
        }

        return $payload;
    }

    /**
     * A throttled liveness beat from inside the Step-8 search (2026-08-09, the
     * re-run loop). The search used to publish NOTHING between 'classified'
     * and 'binning_done' — minutes to hours of silence — so the pump could not
     * tell a working scope from a dead one, and the mapper showed a dead
     * spinner. Every generator loop now beats; publishMassProgress collapses
     * them to one write per heartbeat_seconds.
     */
    private function beat(string $legislature_id, string $label): void
    {
        $this->publishMassProgress($legislature_id, [
            'phase'       => 'binning',
            'phase_label' => $label,
        ], false, true);
    }

    /**
     * The WORK connection's postgres backend pid, read once per PDO instance
     * (2026-09-02, the composite transaction split). The lease's
     * pg_backend_pid must name the backend that runs the drawing: the
     * reaper's certain-death test and the halt terminate
     * (AutoscalePumpCommand) look for THAT pid, and the beat now writes the
     * lease from its own session. A reconnect replaces the PDO object, so the
     * WeakReference mismatch re-reads the pid on the next beat. An aborted or
     * lost work connection cannot answer; then the last known pid stands, and
     * the lease UPDATE keeps its stored value through COALESCE when this
     * returns null.
     */
    private function workBackendPid(): ?int
    {
        try {
            $pdo = DB::connection()->getPdo();
            if ($this->beatPdoRef === null || $this->beatPdoRef->get() !== $pdo) {
                $pid = (int) (DB::selectOne('SELECT pg_backend_pid() AS pid')->pid ?? 0);
                if ($pid > 0) {
                    $this->beatWorkPid = $pid;
                    $this->beatPdoRef  = \WeakReference::create($pdo);
                }
            }
        } catch (\Throwable) {
            // The last known pid stands.
        }

        return $this->beatWorkPid;
    }

    public function publishMassProgress(string $legislature_id, array $patch, bool $reset = false, bool $throttled = false): void
    {
        // THROTTLE (2026-08-09, the re-run loop): Step 8 beats from inside its
        // generator loops so the pump can see the search is alive. Phase
        // transitions publish unconditionally ($throttled = false); in-search
        // beats collapse to at most one write per heartbeat_seconds, so
        // liveness costs a bounded trickle instead of becoming its own load.
        if ($throttled) {
            $gapNs = $this->beatGapNs ??= max(1, (int) config('cga.districting.heartbeat_seconds', 5)) * 1_000_000_000;
            if ($this->lastBeatNs > 0.0 && (hrtime(true) - $this->lastBeatNs) < $gapNs) {
                return;
            }
        }
        $this->lastBeatNs = (float) hrtime(true);

        // Pull-engine context (2026-07-19, mechanics only): a claimed scope
        // worker heartbeats its OWN claim rows — never the whole legislature.
        // Two scope workers can lawfully share one legislature (Earth root +
        // China in parallel); a legislature-wide touch would keep a DEAD
        // sibling's lease fresh forever (reclaim never fires), and a shared
        // mass_progress cache key would garble the two workers' phase
        // streams. The interactive mapper path below is unchanged.
        if (\App\Support\AutoscaleContext::active()) {
            // THE BEAT CONNECTION (2026-09-02, the composite transaction
            // split): both liveness rows are written through 'pgsql_beat',
            // a second session that never joins the lane's work
            // transaction. A beat on the work connection stayed invisible
            // until scope commit and held both row locks that long: sibling
            // lanes queued on INSERT ... ON CONFLICT into the scopes table
            // and the pump read stale liveness. Every beat below commits at
            // once. Laravel caches the connection by name, so the session
            // opens once per lane process (DatabaseManager::connection).
            try {
                $beat  = DB::connection(self::BEAT_CONNECTION);
                $token = \App\Support\AutoscaleContext::$workerToken;
                if (\App\Support\AutoscaleContext::$scopeId !== null) {
                    // The timings ride the beat that was already going to be
                    // written — measurement costs zero extra round trips.
                    $scopePatch = ['updated_at' => now()];
                    if ($this->stepMs !== []) {
                        $scopePatch['step_timings'] = json_encode($this->stepTimingsPayload());
                    }
                    // THE LEDGER SINGLE HOME (operator plan 2026-08-31): the
                    // scope's work state lives on the ledger scope row; this
                    // beat's updated_at IS the pump's reclaim clock.
                    // THE CLAIM-TOKEN GUARD (2026-09-02): the worker token
                    // IS the scope's claim_token (AutoscaleClaims::claimScope
                    // stamps the lease id). A lane whose claim was reaped
                    // and re-claimed by a sibling must not refresh the
                    // sibling's clock, so the beat matches the token it
                    // holds. A context without a token (tests, interactive
                    // probes) beats the scope row unguarded, as before.
                    $scopeBeat = $beat->table('apportionment_ledger_scopes')
                        ->where('id', \App\Support\AutoscaleContext::$scopeId)
                        ->where('status', 'running');
                    if ($token !== null) {
                        $scopeBeat->where('claim_token', $token);
                    }
                    $scopeBeat->update($scopePatch);
                }
                // THE ITEM ROW IS NEVER BEAT-TOUCHED (operator's bottleneck
                // hunt, 2026-08-30, caught live: eight lanes queued 3+ min
                // on this one UPDATE). Liveness rides the two per-lane rows
                // the beat touches: the scope row above and the lease
                // below. Both ride the beat connection, so no beat row lock
                // outlives the beat itself.
                // THE LEASE IS THE LIVENESS SIGNAL (2026-08-09, the re-run
                // loop). The worker stamped last_seen_at only at claim
                // BOUNDARIES, so a worker inside one long scope looked dead
                // to the pump: its lease was pruned at 10 minutes, a
                // replacement worker was dispatched beside it, and the scope
                // was reclaimed at 30 and redrawn from scratch — forever,
                // because the redraw takes just as long. Touching the lease
                // from the same beat makes BUSY distinguishable from DEAD.
                if ($token !== null) {
                    // CASCADE INNER COUNTERS (operator approval 2026-08-29):
                    // the beat mirrors the engine's live phase into the lease
                    // label, after a ' ⋯ ' separator so the claim-time base
                    // label (map owner › scope) survives every rewrite. The
                    // dashboard strip renders claim_label verbatim, so the
                    // inner progress arrives with zero page changes.
                    // STEP PROGRESS ON THE STRIP (operator order 2026-08-30):
                    // the label carries the phase's own x/y whenever the
                    // engine publishes one, so a lane shows movement inside
                    // a step, never just the step's name.
                    $phase = (string) ($patch['phase_label'] ?? $patch['phase'] ?? '');
                    if (isset($patch['phase_current'], $patch['phase_total']) && (int) $patch['phase_total'] > 0) {
                        $phase .= ' ' . (int) $patch['phase_current'] . '/' . (int) $patch['phase_total'];
                    }
                    $phase = mb_substr($phase, 0, 70);
                    // THE WORK BACKEND PID (reaper hardening 2026-08-30, kept
                    // across the connection split): the lease carries the
                    // WORK connection's backend, never the beat session's.
                    // The reaper's certain-death test and the halt
                    // terminate (AutoscalePumpCommand) look for the backend
                    // that runs the drawing. workBackendPid() reads it once
                    // per PDO instance, so a reconnect refreshes it;
                    // COALESCE keeps the stored pid when the work connection
                    // cannot answer.
                    // left(…, 160) makes the write TOTAL (operator recycle
                    // 2026-08-31, the Bosnia four-canton 25P02): a breadcrumb
                    // base near the column limit plus the phase suffix
                    // overflowed varchar(160), the beat's catch swallowed the
                    // PHP error, but the statement had already ABORTED the
                    // engine's open transaction — every later statement of
                    // the scope failed 25P02 and the map filed unassigned
                    // constituents. Exactly the cantons with the longest
                    // names, deterministically. A beat must never be able to
                    // error inside someone else's transaction; on its own
                    // session it cannot.
                    $beat->update(
                        "UPDATE autoscale_worker_leases
                            SET last_seen_at = now(),
                                pg_backend_pid = COALESCE(?::integer, pg_backend_pid),
                                claim_label = left(split_part(claim_label, ' ⋯ ', 1)
                                              || CASE WHEN ?::text <> '' THEN ' ⋯ ' || ?::text ELSE '' END, 160)
                          WHERE id = ?",
                        [$this->workBackendPid(), $phase, $phase, $token]
                    );
                }
            } catch (\Throwable) {
                // Transient DB hiccup — the pump's reclaim margin absorbs it.
            }

            return;
        }

        // THE CACHE IS NEVER LOAD-BEARING (operator, 2026-08-30): progress
        // publication is cosmetic; a dead or reloading Redis costs a dark
        // dashboard for a few seconds, never a scope.
        try {
            $key = "legislature.{$legislature_id}.mass_progress";
            $existing = $reset ? [] : (Cache::get($key, []) ?: []);
            if (! is_array($existing)) $existing = [];
            Cache::put($key, array_merge($existing, $patch, [
                'last_update_at' => time(),
            ], $this->stepMs !== [] ? ['step_timings' => $this->stepTimingsPayload()] : []), 7200);
        } catch (\Throwable) {
            return;
        }

        // Liveness lease (interactive sweeps, non-law mechanics): a sweep
        // that is publishing progress is alive — extend its mass_running flag
        // so a multi-hour sweep never sheds it mid-run.
        $runKey = "legislature.{$legislature_id}.mass_running";
        if (Cache::get($runKey)) {
            Cache::put($runKey, true, 14400);
        }
    }
}
