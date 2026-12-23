<?php

namespace App\Services;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Election;
use App\Models\ElectionBoard;
use App\Models\ElectionBoardMember;
use App\Models\Jurisdiction;
use App\Models\JurisdictionActivation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * WI-7 — the activation engine (WF-JUR-01 bootstrap pipeline, Phase A
 * skeleton).
 *
 * onCriticalPopulation() — CLK-06 crossing: activation row →
 *   critical_population (idempotent; audit ref CLK-06).
 *
 * activate() — the pipeline:
 *   1. → bootstrapping
 *   2. ensure a legislature:
 *      - jurisdictions WITH direct children → reuse the existing sizing
 *        path (`apportionment:seed --jurisdiction=<id>`, cube-root over
 *        Σ direct-children population → type_a) PLUS the bicameral rule:
 *        type_b_seats = count(direct children) — one seat per constituent,
 *        Art. V §3; both kinds required whenever constituents exist.
 *      - LEAF jurisdictions → type_a = max(5, round(∛own population)),
 *        unicameral (type_b = 0). NO CEILING CLAMP — retired 2026-07-19.
 *        A childless chamber above the ceiling keeps its lawful size and
 *        gets LINE-SPLIT districts; truncating it would have thrown away
 *        seats the cube-root law grants. See :439 and :618 for the live
 *        behaviour.
 *      status 'forming', term_number 1.
 *   3. executive + judiciary stubs (InstitutionStubService — shared with
 *      Setup Step 4).
 *   3.5 (WI-B7, design §B.3 — bootstrap elections, WF-ELE-02):
 *      a. constitute the bootstrap election board (is_bootstrap=true +
 *         the synthetic system member, user_id NULL);
 *      b. chambers with children whose type_a exceeds the ceiling →
 *         generate + activate the INITIAL DISTRICT MAP
 *         (InitialDistrictMapService → DistrictingService auto-composite
 *         → system-filed F-ELB-003);
 *      c. leaf chambers above the ceiling → a posture note ONLY. The clamp
 *         was retired 2026-07-19; the chamber keeps its size and awaits
 *         line-split districting;
 *      d. system-file F-ELB-001 scheduling the first general election
 *         (engine seam → ElectionLifecycleService; the dates are the
 *         constitutional periods on every box). A §B.4-blocked chamber records the rejected chain entry
 *         and activation continues.
 *   4. → self_governing (legislature row exists).
 *
 * replan() — re-enter step 3.5 for an ALREADY-activated jurisdiction
 * whose legislature is still memberless + forming (the Montegiardino
 * 10-seat dev row; `jurisdiction:activate <slug> --replan`). Seated
 * chambers are never resized.
 *
 * Every step appends to the audit chain (module 'jurisdictions',
 * ref WF-JUR-01) — these entries become the Phase F bootstrap-tracker
 * records. Idempotent throughout: an already-self-governing jurisdiction
 * returns unchanged; an existing legislature is adopted, never resized.
 *
 * The seat math lives in pure statics (cubeRootSeats / seatPlan /
 * quorumRequired) so tests/Constitutional/ActivationMathTest pins it
 * without a database.
 *
 * THE LEVEL LAW (operator ruling 2026-08-30): a chamber sizes from its
 * jurisdiction's OWN population row (cube root, floor 5), and every seat
 * split reads the direct children's own rows, one level per split. The
 * analytic seat ledger (apportion:scan) computes every chamber's full
 * seat breakdown from the tree alone, with no drawing.
 */
class ActivationService
{
    /** Constitutional floor on chamber size (Art. II §2). */
    public const SEAT_FLOOR = 5;

    public function __construct(
        private readonly AuditService $audit,
        private readonly InstitutionStubService $stubs,
        private readonly InitialDistrictMapService $initialMaps,
        private readonly ElectionLifecycleService $lifecycle,
        private readonly ConstitutionalEngine $engine,
    ) {
    }

    // =========================================================================
    // The activation threshold seam (Phase I)
    // =========================================================================

    /**
     * THE single place that resolves an effective activation threshold.
     *
     * Before this existed the resolution was copy-pasted into two places —
     * EvaluateCriticalPopulationJob and JurisdictionActivateCommand — so a
     * curve added to one would silently diverge from the other. Both now call
     * here. onCriticalPopulation() already takes the threshold as a parameter
     * and records it in notes + the audit payload, so nothing downstream
     * changes shape.
     *
     * INSTITUTIONS START AT ONCE (operator ruling 2026-12-19, night, rubric
     * box-settings-constitutional). With no act, the threshold is 1: the first
     * confirmed resident starts the place. No value of the box is read. The
     * constitutional settings below stay amendable by a valid act only:
     *   1. constitutional_settings.critical_population_threshold — an explicit
     *      per-jurisdiction value, resolved through the ancestor cascade.
     *   2. The tier curve over the jurisdiction's real population, with the
     *      curve parameters resolved through the same cascade. Off by default.
     *
     * NOTE the two populations in play, which are NOT interchangeable:
     * the curve's INPUT is REAL population (jurisdictions.population, WorldPop
     * provenance); the COUNT compared against the result is PLAYER population
     * (active residency confirmations — CivicPopulation::of). That is owner
     * ruling #15, "player population pegged against real population".
     *
     * @param  int|null  $population  real population; null = unmeasured (floor)
     */
    public function thresholdFor(
        string $jurisdictionId,
        ?int $population,
        SettingsResolver $settings,
    ): int {
        $explicit = $settings->resolveInt($jurisdictionId, 'critical_population_threshold', 0);

        if ($explicit > 0) {
            return $explicit;
        }

        return ActivationTierService::tierThreshold($population, [
            'enabled'  => (bool) $settings->resolveInt(
                $jurisdictionId,
                'activation_tier_enabled',
                (int) ActivationTierService::DEFAULTS['enabled'],
            ),
            'k' => $settings->resolveInt(
                $jurisdictionId,
                'activation_tier_k',
                (int) ActivationTierService::DEFAULTS['k'],
            ),
            'exponent' => $settings->resolveInt(
                $jurisdictionId,
                'activation_tier_exponent',
                (int) ActivationTierService::DEFAULTS['exponent'],
            ),
            'floor' => $settings->resolveInt(
                $jurisdictionId,
                'activation_tier_floor',
                (int) ActivationTierService::DEFAULTS['floor'],
            ),
            'cap' => $settings->resolveInt(
                $jurisdictionId,
                'activation_tier_cap',
                (int) ActivationTierService::DEFAULTS['cap'],
            ),
        ]);
    }

    // =========================================================================
    // Pure sizing math (DB-free — pinned by ActivationMathTest)
    // =========================================================================

    /**
     * Cube-root law (Taagepera): max(floor, round(population^(1/3))).
     * Mirrors ConstitutionalDefaults::sizeFromPopulation's default branch
     * without the per-jurisdiction settings lookup.
     *
     * NOT the activation tier threshold — see ActivationTierService. Same
     * cube root, different question: this sizes a chamber, that thresholds a
     * boot. Earth is the proof they differ: 1,999 seats, 9 residents.
     */
    public static function cubeRootSeats(int|float $population, int $floor = self::SEAT_FLOOR): int
    {
        $pop = max((float) $population, 1.0);

        // THE POPULATION REALITY CAP (operator ruling 2026-08-30): never
        // more representatives than residents. pop 0 → 0 (inactive space),
        // pop 1-4 → pop, pop ≥ floor unchanged. Mirrors
        // ConstitutionalDefaults::sizeFromPopulation exactly.
        return (int) min(
            max($floor, (int) round(pow($pop, 1.0 / 3.0))),
            max(0.0, floor((float) $population))
        );
    }

    /**
     * Full chamber plan (cycle-2 Type B ladder, operator ruling 2026-07-19):
     *  - constituents present → bicameral: type_a from the OWN population
     *    row (cube root; children-sum only when the own row is empty — the
     *    level law step 1, 2026-08-30); type_b from TypeBSeatLadder — equal
     *    representation of the constituents, bound by type_a (each
     *    constituent contributes rep_floor seats, tiny pop ≤ 5 contributes
     *    min(pop, rep_floor); the ladder descends 5 → 2, then flags for
     *    the deferred Type B districting);
     *  - leaf → unicameral: type_a from OWN population under the SAME law
     *    (floor clamp only — an over-ceiling leaf line-splits, never
     *    truncates), no type_b.
     *
     * @param list<int> $childPopulations direct live constituents' populations
     * @return array{type_a:int, type_b:int, bicameral:bool, type_b_rep_floor:?int, type_b_needs_districting:bool}
     */
    public static function seatPlan(
        float $ownPopulation,
        float $childrenPopulation,
        array $childPopulations,
        int $startingRep = 5,
    ): array {
        if ($childPopulations !== []) {
            // THE LEVEL LAW step 1 (operator ruling 2026-08-30): the chamber
            // sizes from the jurisdiction's OWN population row; children-sum
            // is the fallback for an empty own row only. One sizing base at
            // every writer (mirrors DistrictingService::resizeRootSeats) —
            // the Guyana 91-on-84 came from this branch sizing children-sum
            // while the sweep sized own-row.
            $typeA  = self::cubeRootSeats($ownPopulation > 0 ? $ownPopulation : $childrenPopulation);
            // B3 combined cap: type_a + type_b ≤ population (Σ constituents).
            $ladder = \App\Services\Legislature\TypeBSeatLadder::apportion($typeA, $childPopulations, $startingRep, (int) $childrenPopulation);

            return [
                'type_a'                   => $typeA,
                'type_b'                   => $ladder['seats'],
                'bicameral'                => true,
                'type_b_rep_floor'         => $ladder['rep_floor'],
                'type_b_needs_districting' => $ladder['needs_districting'],
            ];
        }

        return [
            'type_a'                   => self::cubeRootSeats($ownPopulation),
            'type_b'                   => 0,
            'bicameral'                => false,
            'type_b_rep_floor'         => null,
            'type_b_needs_districting' => false,
        ];
    }

    /** Quorum sizing used at instantiation (matches ApportionmentSeedCommand). */
    public static function quorumRequired(int $totalSeats): int
    {
        // Reality cap (2026-08-30): quorum can never exceed the chamber —
        // a 1-seat chamber convenes with its 1 member, a 0-seat chamber
        // (inactive space) has no quorum at all.
        // ONE FORMULA (ruling bench-and-quorum-law A, 2026-09-05): QuorumLaw
        // owns it; this stays as the name the callers know.
        return \App\Support\QuorumLaw::required($totalSeats);
    }

    // =========================================================================
    // CLK-06 — critical population
    // =========================================================================

    /**
     * CLK-06 crossing: upsert the activation row → critical_population, then
     * BOOT the place.
     *
     * Idempotent, a row already past boundary_loaded is returned untouched
     * (re-runs never double-fire).
     *
     * POPULATION-MODE AUTOBOOT (operator ruling A, 2026-09-14). The crossing
     * boots the place. Before this ruling the crossing wrote state and
     * stopped, so a place whose resident count crossed the critical
     * population never got its founding election or board. Now the crossing
     * calls the same activate() path the operator boot uses. The effective
     * threshold is the caller's, resolved from settings at evaluation time.
     */
    public function onCriticalPopulation(string $jurisdictionId, int $verifiedResidents, int $threshold): JurisdictionActivation
    {
        $crossed = false;

        $activation = DB::transaction(function () use ($jurisdictionId, $verifiedResidents, $threshold, &$crossed) {
            $activation = JurisdictionActivation::query()
                ->where('jurisdiction_id', $jurisdictionId)
                ->lockForUpdate()
                ->first();

            if ($activation !== null && $activation->state !== JurisdictionActivation::STATE_BOUNDARY_LOADED) {
                return $activation;
            }

            if ($activation === null) {
                $activation = new JurisdictionActivation(['jurisdiction_id' => $jurisdictionId]);
            }

            $activation->forceFill([
                'state'                  => JurisdictionActivation::STATE_CRITICAL_POPULATION,
                'critical_population_at' => now(),
                'notes'                  => array_merge($activation->notes ?? [], [
                    'critical_population' => [
                        'verified_residents' => $verifiedResidents,
                        'threshold'          => $threshold,
                        'at'                 => now()->toIso8601String(),
                    ],
                ]),
            ])->save();

            $this->audit->append(
                module: 'jurisdictions',
                event: 'critical_population_reached',
                payload: [
                    'activation_id'      => $activation->id,
                    'verified_residents' => $verifiedResidents,
                    'threshold'          => $threshold,
                    'fires_workflow'     => 'WF-JUR-01',
                ],
                ref: 'CLK-06',
                jurisdictionId: $jurisdictionId,
            );

            $crossed = true;

            return $activation;
        });

        // Only a real crossing boots. A repeat crossing returns above with
        // $crossed false, so the place is never booted twice. The boot runs
        // OUTSIDE the state transaction, activate() opens its own
        // transactions and shells out to apportionment:seed. One failed boot
        // is logged and never aborts the caller's sweep (the ETL
        // all-or-nothing law); jurisdiction:activate heals a stuck place.
        if ($crossed) {
            $jurisdiction = Jurisdiction::query()->find($jurisdictionId);
            if ($jurisdiction !== null) {
                try {
                    return $this->activate($jurisdiction, scheduleElection: true);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning(sprintf(
                        'CLK-06 autoboot failed for %s: %s',
                        $jurisdictionId,
                        $e->getMessage(),
                    ));
                }
            }
        }

        return $activation;
    }

    // =========================================================================
    // WF-JUR-01 — the activation pipeline
    // =========================================================================

    /**
     * Run the bootstrap pipeline for a jurisdiction. Idempotent: already
     * self-governing → returned unchanged; an existing legislature is
     * adopted, never resized (the Earth legislature is simply the first
     * activated instance).
     */
    public function activate(Jurisdiction $jurisdiction, bool $scheduleElection = true): JurisdictionActivation
    {
        // ── Step 1: → bootstrapping ─────────────────────────────────────────
        $activation = DB::transaction(function () use ($jurisdiction) {
            $activation = JurisdictionActivation::query()
                ->where('jurisdiction_id', $jurisdiction->id)
                ->lockForUpdate()
                ->first();

            if ($activation === null) {
                $activation = new JurisdictionActivation(['jurisdiction_id' => $jurisdiction->id]);
            }

            if ($activation->state === JurisdictionActivation::STATE_SELF_GOVERNING) {
                return $activation;
            }

            $activation->forceFill([
                'state' => JurisdictionActivation::STATE_BOOTSTRAPPING,
                'notes' => array_merge($activation->notes ?? [], [
                    'bootstrapping' => ['at' => now()->toIso8601String()],
                ]),
            ])->save();

            $this->audit->append(
                module: 'jurisdictions',
                event: 'activation_bootstrapping',
                payload: [
                    'activation_id' => $activation->id,
                    'slug'          => $jurisdiction->slug,
                ],
                ref: 'WF-JUR-01',
                jurisdictionId: $jurisdiction->id,
            );

            return $activation;
        });

        if ($activation->state === JurisdictionActivation::STATE_SELF_GOVERNING) {
            return $activation;
        }

        // ── Step 2: ensure a legislature ────────────────────────────────────
        $legislature = $this->ensureLegislature($jurisdiction, $activation);

        // ── Step 3: institution stubs (shared with Setup Step 4) ───────────
        $created = $this->stubs->generate([$jurisdiction->id]);

        $this->audit->append(
            module: 'jurisdictions',
            event: 'institution_stubs_ensured',
            payload: [
                'activation_id'       => $activation->id,
                'executives_created'  => $created['executives_created'],
                'judiciaries_created' => $created['judiciaries_created'],
            ],
            ref: 'WF-JUR-01',
            jurisdictionId: $jurisdiction->id,
        );

        // ── Step 3.5: bootstrap elections (WI-B7, design §B.3) ─────────────
        // $scheduleElection=false stops after the board + sizing posture
        // (operator, 2026-08-08: "I don't need election cycles to kick off
        // just the ability to draw"). The BOARD is what unlocks drawing;
        // the first election is a separate act, taken when he is ready.
        $this->bootstrapElections($jurisdiction, $activation, $scheduleElection);

        // ── Step 4: → self_governing ────────────────────────────────────────
        DB::transaction(function () use ($jurisdiction, $activation, $legislature) {
            $activation->forceFill([
                'state'          => JurisdictionActivation::STATE_SELF_GOVERNING,
                'activated_at'   => now(),
                'legislature_id' => $legislature->id,
            ])->save();

            $this->audit->append(
                module: 'jurisdictions',
                event: 'activation_self_governing',
                payload: [
                    'activation_id'  => $activation->id,
                    'legislature_id' => $legislature->id,
                ],
                ref: 'WF-JUR-01',
                jurisdictionId: $jurisdiction->id,
            );
        });

        // The council is open: its seats are recorded and announced to the residents, and every
        // further institution whose breakpoint the count already reached opens (ruling 2026-12-19,
        // night, box-settings-constitutional). A failure here never undoes the start.
        rescue(fn () => app(\App\Services\Institutions\InstitutionOpenings::class)->evaluate((string) $jurisdiction->id), null, false);

        return $activation->refresh();
    }

    /**
     * WI-B7 — re-enter step 3.5 for an ALREADY-activated jurisdiction
     * (`jurisdiction:activate <slug> --replan`). Pre-conditions: an
     * activation row at bootstrapping or beyond, and a MEMBERLESS,
     * FORMING legislature — a seated chamber is never resized. Re-runs
     * the sizing posture (leaf clamp / initial map), the bootstrap board,
     * and the first-election scheduling. Idempotent: every sub-step
     * adopts existing state.
     */
    public function replan(Jurisdiction $jurisdiction): JurisdictionActivation
    {
        $activation = JurisdictionActivation::query()
            ->where('jurisdiction_id', $jurisdiction->id)
            ->first();

        if ($activation === null || ! $activation->hasReached(JurisdictionActivation::STATE_BOOTSTRAPPING)) {
            throw new RuntimeException(
                "--replan requires an already-activated jurisdiction. Run jurisdiction:activate {$jurisdiction->slug} first."
            );
        }

        $legislature = $this->legislatureRow($jurisdiction->id);

        if ($legislature === null) {
            throw new RuntimeException(__('No legislature to re-plan for :slug.', ['slug' => $jurisdiction->slug]));
        }

        if (! $this->isMemberlessForming($legislature)) {
            throw new RuntimeException(
                __('Re-plan refused: legislature :legislature_id is not a memberless forming chamber: seated chambers are never resized.', ['legislature_id' => $legislature->id])
            );
        }

        $this->audit->append(
            module: 'jurisdictions',
            event: 'activation_replan',
            payload: [
                'activation_id'  => $activation->id,
                'legislature_id' => (string) $legislature->id,
                'type_a_seats'   => (int) $legislature->type_a_seats,
                'type_b_seats'   => (int) $legislature->type_b_seats,
            ],
            ref: 'WF-JUR-01',
            jurisdictionId: $jurisdiction->id,
        );

        $this->bootstrapElections($jurisdiction, $activation);

        return $activation->refresh();
    }

    // -------------------------------------------------------------------------

    /**
     * Find-or-create the jurisdiction's legislature per the sizing law.
     * An existing legislature is adopted untouched.
     *
     * @return object{id:string, type_a_seats:int, type_b_seats:int, total_seats:int}
     */
    private function ensureLegislature(Jurisdiction $jurisdiction, JurisdictionActivation $activation): object
    {
        $existing = DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->first(['id', 'type_a_seats', 'type_b_seats', 'total_seats']);

        if ($existing !== null) {
            return $existing;
        }

        $children = DB::table('jurisdictions')
            ->where('parent_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->selectRaw('count(*) AS cnt, coalesce(sum(population), 0) AS pop')
            ->first();

        $childCount = (int) ($children->cnt ?? 0);

        if ($childCount > 0) {
            $legislature = $this->instantiateBicameral($jurisdiction, $childCount);
        } else {
            $legislature = $this->instantiateLeaf($jurisdiction);
        }

        $this->audit->append(
            module: 'jurisdictions',
            event: 'legislature_instantiated',
            payload: [
                'activation_id'   => $activation->id,
                'legislature_id'  => $legislature->id,
                'type_a_seats'    => (int) $legislature->type_a_seats,
                'type_b_seats'    => (int) $legislature->type_b_seats,
                'bicameral'       => $childCount > 0,
                'direct_children' => $childCount,
                'sizing'          => $childCount > 0
                    ? 'cube_root(sum direct-children population) via apportionment:seed'
                    : 'cube_root(own population), unicameral leaf',
            ],
            ref: 'WF-JUR-01',
            jurisdictionId: $jurisdiction->id,
        );

        return $legislature;
    }

    /**
     * Parent path: reuse `apportionment:seed --jurisdiction=<id>` for the
     * level-local cube-root type_a sizing AND the Type B ladder (cycle-2:
     * the command itself now mints the ladder chamber — TypeBSeatLadder is
     * the ONE formula both mass paths share, so no override is needed
     * here anymore). No --stamp-instance: activation runs must never
     * rewrite setup-wizard state.
     */
    private function instantiateBicameral(Jurisdiction $jurisdiction, int $childCount): object
    {
        $exit = Artisan::call('apportionment:seed', [
            '--jurisdiction' => $jurisdiction->id,
        ]);

        if ($exit !== 0) {
            throw new RuntimeException(
                "apportionment:seed --jurisdiction={$jurisdiction->id} exited with {$exit}."
            );
        }

        $legislature = DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->first(['id', 'type_a_seats', 'type_b_seats', 'total_seats']);

        if ($legislature === null) {
            throw new RuntimeException(
                "apportionment:seed produced no legislature for {$jurisdiction->slug}."
            );
        }

        return $legislature;
    }

    /**
     * Leaf path: unicameral, type_a = max(floor, round(∛own population)) —
     * the SAME law as parents (cycle-2 ruling 2026-07-19: the old ceiling
     * clamp truncated; an over-ceiling leaf legislature now line-splits its
     * own districts via the LeafGiantResolver root-leaf context — the
     * shortest-split-line capability the WI-B7 clamp was waiting for).
     */
    private function instantiateLeaf(Jurisdiction $jurisdiction): object
    {
        $plan  = self::seatPlan((float) ($jurisdiction->population ?? 0), 0.0, []);
        $typeA = $plan['type_a'];
        $total = $typeA + $plan['type_b'];

        $id = (string) Str::uuid();

        DB::table('legislatures')->insert([
            'id'              => $id,
            'jurisdiction_id' => $jurisdiction->id,
            'term_number'     => 1,
            'status'          => 'forming',
            'total_seats'     => $total,
            'type_a_seats'    => $typeA,
            'type_b_seats'    => $plan['type_b'],
            'quorum_required' => self::quorumRequired($total),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return (object) [
            'id'           => $id,
            'type_a_seats' => $typeA,
            'type_b_seats' => $plan['type_b'],
            'total_seats'  => $total,
        ];
    }

    // =========================================================================
    // Step 3.5 — bootstrap elections (WI-B7, design §B.3 / WF-ELE-02)
    // =========================================================================

    /**
     * Bootstrap board + sizing posture + first general election for the
     * jurisdiction's legislature. No-op unless the chamber is memberless
     * + forming (a seated chamber is never touched). Every sub-step is
     * individually idempotent and audited.
     */
    private function bootstrapElections(
        Jurisdiction $jurisdiction,
        JurisdictionActivation $activation,
        bool $scheduleElection = true,
    ): void {
        $legislature = $this->legislatureRow($jurisdiction->id);

        if ($legislature === null || ! $this->isMemberlessForming($legislature)) {
            return;
        }

        // (a) the bootstrap election board (system-as-board).
        $this->ensureBootstrapBoard($jurisdiction, $legislature);

        // (b)/(c) sizing posture: initial map (children) or clamp (leaf).
        $legislature = $this->applySeatPosture($jurisdiction, $activation, $legislature);

        // (d) first general election — F-ELB-001 through the engine. Skipped
        // when the caller only wants the place READY (board + posture): the
        // mapper needs the board, not a scheduled election, and an election
        // nobody asked for is state to manage later.
        if ($scheduleElection) {
            $this->scheduleBootstrapElection($jurisdiction, $activation, $legislature);
        }
    }

    /**
     * Constitute the bootstrap election board (design §B.3.1): one
     * `election_boards` row `is_bootstrap=true, status='active'` plus the
     * synthetic system member (user_id NULL — always 'seated' per the B-2
     * CHECK). An existing ACTIVE board (bootstrap or real) is adopted.
     */
    private function ensureBootstrapBoard(Jurisdiction $jurisdiction, object $legislature): ElectionBoard
    {
        $existing = ElectionBoard::query()
            ->where('jurisdiction_id', $jurisdiction->id)
            ->active()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($jurisdiction, $legislature) {
            $board = ElectionBoard::create([
                'jurisdiction_id' => $jurisdiction->id,
                'legislature_id'  => (string) $legislature->id,
                'is_bootstrap'    => true,
                'status'          => ElectionBoard::STATUS_ACTIVE,
            ]);

            $member = ElectionBoardMember::create([
                'election_board_id' => (string) $board->id,
                'user_id'           => null, // THE SYSTEM ITSELF (B-2 schema)
                'status'            => ElectionBoardMember::STATUS_SEATED,
            ]);

            $this->audit->append(
                module: 'elections',
                event: 'bootstrap_board_constituted',
                payload: [
                    'election_board_id' => (string) $board->id,
                    'legislature_id'    => (string) $legislature->id,
                    'is_bootstrap'      => true,
                    'system_member_id'  => (string) $member->id,
                    'banner'            => 'temporary · replacement queued (retired by WF-ELE-10, Phase C)',
                ],
                ref: 'WF-ELE-02',
                jurisdictionId: $jurisdiction->id,
            );

            return $board;
        });
    }

    /**
     * Sizing posture for a memberless forming chamber (design §B.4):
     *  - children + type_a > ceiling → generate + activate the initial
     *    district map (San Marino: 32 type_a over 9 castelli → 5–9-seat
     *    districts). Generation failure records the blocked posture and
     *    leaves the §B.4 engine rejection to the F-ELB-001 filing.
     *  - leaf + type_a > ceiling → NO CLAMP (retired 2026-07-19). The
     *    chamber keeps its lawful size and an audit note records that it
     *    awaits line-split districting. Montegiardino stays at 10, it is
     *    not cut back to 9: truncating would discard a seat the cube-root
     *    law grants, and the ceiling is a DISTRICT rule, not a chamber one.
     *
     * @return object the legislatures row (unchanged — nothing is resized here)
     */
    private function applySeatPosture(Jurisdiction $jurisdiction, JurisdictionActivation $activation, object $legislature): object
    {
        $ceiling = ConstitutionalDefaults::ceiling($jurisdiction->id);
        $typeA   = (int) $legislature->type_a_seats;

        if ($typeA <= $ceiling) {
            return $legislature;
        }

        $childCount = (int) DB::table('jurisdictions')
            ->where('parent_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->count();

        if ($childCount > 0) {
            try {
                $map = $this->initialMaps->ensureInitialMap($legislature, $jurisdiction->id);

                if ($map !== null) {
                    $activation->forceFill(['notes' => array_merge($activation->notes ?? [], [
                        'initial_district_map' => [
                            'map_id'         => $map['map_id'],
                            'district_count' => $map['district_count'],
                            'seat_vector'    => $map['seat_vector'],
                            'generated'      => $map['generated'],
                            'at'             => now()->toIso8601String(),
                        ],
                    ])])->save();
                }
            } catch (RuntimeException|ConstitutionalViolation $e) {
                // F-ELB-003 violations are already chained by the engine;
                // generation failures get their own rejected entry. Either
                // way the chamber stays in the §B.4 blocked posture and
                // activation continues (self_governing = legislature row
                // exists — design §B.3.3).
                if ($e instanceof RuntimeException) {
                    $this->audit->append(
                        module: 'elections',
                        event: 'district_map.generation_failed',
                        payload: [
                            'legislature_id' => (string) $legislature->id,
                            'type_a_seats'   => $typeA,
                            'reason'         => $e->getMessage(),
                        ],
                        ref: 'WF-ELE-02',
                        jurisdictionId: $jurisdiction->id,
                        rejected: true,
                        blockedReason: $e->getMessage() . ' (Art. II §8)',
                    );
                }
            }

            return $this->legislatureRow($jurisdiction->id) ?? $legislature;
        }

        // Cycle-2 leaf law (2026-07-19): the ceiling clamp is RETIRED. A
        // childless chamber above the ceiling keeps its lawful size — its
        // districts come from LINE-SPLIT drawing (LeafGiantResolver's
        // root-leaf context: the autoseeder or the mapper's draw surface).
        // Recorded as a posture note, never a truncation.
        $this->audit->append(
            module: 'elections',
            event: 'legislature_awaiting_line_split',
            payload: [
                'legislature_id'   => (string) $legislature->id,
                'type_a_seats'     => $typeA,
                'ceiling'          => $ceiling,
                'districts_needed' => (int) ceil($typeA / max($ceiling, 1)),
                'note'             => 'over-ceiling leaf chamber: districts by line split (cycle-2 leaf law, 2026-07-19)',
            ],
            ref: 'WF-ELE-02',
            jurisdictionId: $jurisdiction->id,
        );

        return $legislature;
    }

    /**
     * Schedule the chamber's first general election by SYSTEM-FILING
     * F-ELB-001 through the ConstitutionalEngine (null actor = the
     * bootstrap board acting as the system; design §B.3.2). Dates come
     * from ElectionLifecycleService::defaultDates — constitutional
     * windows on every box. An existing open-cycle election is adopted
     * (idempotent). A §B.4-blocked plan is recorded by the engine as a
     * rejected chain entry with citation; activation proceeds.
     */
    private function scheduleBootstrapElection(Jurisdiction $jurisdiction, JurisdictionActivation $activation, object $legislature): void
    {
        // The open cycle is every status but the three closed ones: the same rows the unique index
        // elections_bootstrap_general_uq holds one of per place. A re-plan while the founding election
        // is past approval (the chamber is memberless until certification) adopts it; a second filing
        // was refused by the index on PostgreSQL.
        $existing = Election::query()
            ->where('kind', Election::KIND_GENERAL)
            ->whereNotIn('status', [Election::STATUS_CERTIFIED, Election::STATUS_FINAL, Election::STATUS_CANCELLED])
            ->where(function ($q) use ($jurisdiction, $legislature) {
                $q->where('legislature_id', (string) $legislature->id)
                    ->orWhere(fn ($b) => $b->where('jurisdiction_id', $jurisdiction->id)->where('trigger', 'bootstrap'));
            })
            ->orderByDesc('created_at')
            ->first();

        if ($existing !== null) {
            $this->noteBootstrapElection($activation, (string) $existing->id);

            return;
        }

        $dates = $this->lifecycle->defaultDates($jurisdiction->id);

        try {
            $result = $this->engine->file('F-ELB-001', null, [
                'jurisdiction_id'    => $jurisdiction->id,
                'legislature_id'     => (string) $legislature->id,
                'kind'               => Election::KIND_GENERAL,
                'trigger'            => 'bootstrap',
                'approval_opens_at'  => $dates['approval_opens_at']->toIso8601String(),
                'finalist_cutoff_at' => $dates['finalist_cutoff_at']->toIso8601String(),
                'ranked_opens_at'    => $dates['ranked_opens_at']->toIso8601String(),
                'ranked_closes_at'   => $dates['ranked_closes_at']->toIso8601String(),
            ]);

            $this->noteBootstrapElection($activation, (string) ($result->recorded['election_id'] ?? ''));
        } catch (ConstitutionalViolation $violation) {
            // The engine sealed the rejected=true chain entry (citation
            // included). Record the posture on the tracker row only.
            $activation->forceFill(['notes' => array_merge($activation->notes ?? [], [
                'bootstrap_election_blocked' => [
                    'reason'   => $violation->getMessage(),
                    'citation' => $violation->citation,
                    'at'       => now()->toIso8601String(),
                ],
            ])])->save();
        }
    }

    // -------------------------------------------------------------------------
    // Small shared helpers
    // -------------------------------------------------------------------------

    private function legislatureRow(string $jurisdictionId): ?object
    {
        return DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdictionId)
            ->whereNull('deleted_at')
            ->first();
    }

    private function isMemberlessForming(object $legislature): bool
    {
        if (($legislature->status ?? null) !== 'forming') {
            return false;
        }

        return ! DB::table('legislature_members')
            ->where('legislature_id', $legislature->id)
            ->whereNull('deleted_at')
            ->exists();
    }

    private function noteBootstrapElection(JurisdictionActivation $activation, string $electionId): void
    {
        $notes = $activation->notes ?? [];

        if (($notes['bootstrap_election_id'] ?? null) === $electionId) {
            return;
        }

        $notes['bootstrap_election_id'] = $electionId;
        unset($notes['bootstrap_election_blocked']);

        $activation->forceFill(['notes' => $notes])->save();
    }
}
