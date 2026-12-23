<?php

namespace App\Services;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\ElectionSchedulingDelegate;
use App\Models\Candidacy;
use App\Models\ClockTimer;
use App\Models\Election;
use App\Models\ElectionBoard;
use App\Models\ElectionRace;
use App\Models\Legislature;
use App\Models\LegislatureDistrict;
use App\Models\LegislatureDistrictMap;
use App\Models\LegislatureMember;
use App\Models\Vacancy;
use App\Services\Legislature\TypeBSeatLadder;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WI-B3 — THE single authority for ESM-03 election phase moves
 * (PHASE_B_DESIGN_schema_lifecycle §B.1–B.4).
 *
 *   scheduled → approval_open → finalist_cutoff → ranked_open →
 *   voting_closed → tabulating → certified → final
 *                                certified → audit_rerun → final
 *   (cancelled reachable only before the ranked window opens)
 *
 * Every transition is audited (module 'elections', ref ESM-03); no other
 * code path may flip `elections.status`. Elections fire from clocks
 * (`triggered_by_timer_id`), never official discretion — the no-skip
 * guarantee is that no API here (or anywhere) moves CLK-01 `fires_at`.
 *
 * Race generation implements the §B.4 ruling (Art. II §8):
 *  - active district map        → one race per district (seats from district)
 *  - no map, seats ≤ max (9)    → ONE at-large race — the constitutional
 *                                 default, not a workaround
 *  - no map, seats > max        → the election is BLOCKED pending
 *                                 subdivision: row stays `scheduled`, no
 *                                 races, a rejected=true chain entry
 *                                 records the posture (citation Art. II §8).
 *                                 WI-B7's initial-map generation / re-plan
 *                                 unblocks it (Montegiardino / San Marino).
 *  - type_b seats               → ONE at-large STV race, however many seats
 *                                 (Art. V §3). The jurisdiction IS the
 *                                 district, so the 5–9 band — a DISTRICT
 *                                 rule — does not bind it. Settled
 *                                 2026-07-26; previously blocked above the
 *                                 ceiling, which stalled every bicameral
 *                                 act on a fresh world.
 *
 * CLK-21 is a derived formula, not a timer: finalist_count =
 * finalist_multiplier × seats, resolved per jurisdiction at race creation
 * (SettingsResolver ancestor walk; the registry CLK-21 row carries no
 * setting_key, so resolution goes straight to the `finalist_multiplier`
 * column) and FROZEN into election_races.finalist_count — later amendments
 * never move a published cutoff.
 *
 * The periods of an election are the constitutional settings on every box
 * (operator ruling 2026-12-19, night, rubric box-settings-constitutional).
 * No value of the box shortens them. A practice world and a tour keep
 * their own clock inside their own boundary.
 *
 * Implements WI-B4's ElectionSchedulingDelegate seam (the F-ELB-001
 * handler delegates map-derived race generation + phase-timer arming
 * here). The orchestrator rebinds the contract from
 * NoopElectionSchedulingDelegate to this service in ConstitutionProvider;
 * until that rebind, ScheduleGeneralElectionJob detects the no-op binding
 * and takes the direct (equally audited) path.
 */
class ElectionLifecycleService implements ElectionSchedulingDelegate
{
    /** ESM-03 adjacency — the only legal moves. */
    public const TRANSITIONS = [
        Election::STATUS_SCHEDULED       => [Election::STATUS_APPROVAL_OPEN, Election::STATUS_CANCELLED],
        Election::STATUS_APPROVAL_OPEN   => [Election::STATUS_FINALIST_CUTOFF, Election::STATUS_CANCELLED],
        Election::STATUS_FINALIST_CUTOFF => [Election::STATUS_RANKED_OPEN, Election::STATUS_CANCELLED],
        Election::STATUS_RANKED_OPEN     => [Election::STATUS_VOTING_CLOSED],
        Election::STATUS_VOTING_CLOSED   => [Election::STATUS_TABULATING],
        Election::STATUS_TABULATING      => [Election::STATUS_CERTIFIED],
        Election::STATUS_CERTIFIED       => [Election::STATUS_AUDIT_RERUN, Election::STATUS_FINAL],
        Election::STATUS_AUDIT_RERUN     => [Election::STATUS_CERTIFIED, Election::STATUS_FINAL],
        Election::STATUS_FINAL           => [],
        Election::STATUS_CANCELLED       => [],
    ];

    /** Race statuses that simply mirror the parent election phase. */
    private const MIRRORED_RACE_STATUSES = [
        Election::STATUS_SCHEDULED,
        Election::STATUS_APPROVAL_OPEN,
        Election::STATUS_FINALIST_CUTOFF,
        Election::STATUS_RANKED_OPEN,
        Election::STATUS_VOTING_CLOSED,
    ];

    /** Steps carried by the election-subject phase timers (cancel set on re-arm). */
    private const PHASE_TIMER_STEPS = ['finalist_cutoff', 'ranked_open', 'ranked_close'];

    /** Gap between the finalist cutoff and the ranked window opening (days). */
    public const RANKED_GAP_DAYS = 1;

    public function __construct(
        private readonly AuditService $audit,
        private readonly ClockService $clocks,
        private readonly SettingsResolver $settings,
        private readonly ApprovalService $approvals,
    ) {
    }

    // =========================================================================
    // Scheduling (CLK-01 / CLK-18 open / bootstrap F-ELB-001)
    // =========================================================================

    /**
     * Schedule (or confirm) the next general election for a legislature.
     *
     * CLK-01 'schedule_general' entry point — also the direct path while
     * the F-ELB-001 handler (WI-B4) is not yet registered, and the
     * bootstrap path's workhorse (WI-B7 step 3.5 calls through F-ELB-001).
     *
     * Adopts an existing open-cycle election when one exists (created at
     * certification of the prior election with its approval phase already
     * open — §B.2.1) and confirms/sets its dates; otherwise creates the
     * cycle's election. Races are generated per §B.4; a blocked outcome
     * (seats > max with no active map) leaves the row `scheduled` with the
     * rejection recorded and NO timers armed.
     *
     * $dates may carry approval_opens_at / finalist_cutoff_at /
     * ranked_opens_at / ranked_closes_at overrides (the F-ELB-001
     * refine-within-bounds path). Ordering is enforced here; the
     * cutoff ≥ opens + approval_min_days floor is always enforced.
     */
    public function scheduleGeneral(Legislature $legislature, ?ClockTimer $timer = null, array $dates = [], ?array $plan = null): Election
    {
        $jurisdictionId = $legislature->jurisdiction_id;

        // PREFETCH the settings this path resolves (performance 2026-09-06):
        // one ancestor walk instead of one query per column. The subsequent
        // votingMethodSnapshot / finalistMultiplier / approvalMinDays /
        // rankedWindowDays reads become memo hits. Matters at Step 4 scale
        // where every unit is a fresh jurisdiction the memo has never seen.
        $this->settings->warm($jurisdictionId, [
            'voting_method',
            'finalist_multiplier',
            'approval_min_days',
            'ranked_window_days',
        ]);

        return DB::transaction(function () use ($legislature, $timer, $dates, $jurisdictionId, $plan) {
            // Serialize the empty-row case too; a retried CLK-01 must confirm
            // its original cycle, never create another election after it moves on.
            Legislature::query()->whereKey($legislature->id)->lockForUpdate()->firstOrFail();
            if ($timer !== null) {
                $delivered = Election::query()->where('legislature_id', $legislature->id)
                    ->where('kind', Election::KIND_GENERAL)->where('triggered_by_timer_id', $timer->id)->first();
                if ($delivered !== null && $delivered->ranked_closes_at !== null) {
                    $this->syncGeneralCompanions($delivered);

                    return $delivered;
                }
            }
            $election = Election::query()
                ->where('legislature_id', $legislature->id)
                ->where('kind', Election::KIND_GENERAL)
                ->whereIn('status', [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN])
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->first();

            $created = false;

            if ($election === null) {
                $election = Election::create([
                    'jurisdiction_id'       => $jurisdictionId,
                    'legislature_id'        => $legislature->id,
                    'kind'                  => Election::KIND_GENERAL,
                    'status'                => Election::STATUS_SCHEDULED,
                    'trigger'               => $timer !== null ? 'scheduled' : 'manual',
                    'voting_method'         => $this->votingMethodSnapshot($jurisdictionId),
                    'election_board_id'     => $this->activeBoardId($jurisdictionId),
                    'triggered_by_timer_id' => $timer?->id,
                ]);
                $created = true;
            } elseif ($timer !== null && $election->triggered_by_timer_id === null) {
                $election->forceFill(['triggered_by_timer_id' => $timer->id])->save();
            }

            $this->applySchedule($election, $dates);

            // Reuse a caller-computed plan when given (the Step 4 seat path
            // computes racePlan once for its block check, then hands it here so
            // it is not recomputed — nothing mutates the legislature or its map
            // between the two points). Falls back to computing it otherwise.
            $plan ??= $this->racePlan($legislature);

            // Record the blocked posture for ANY blocked kind — the flag the
            // operator asked to keep — but only STOP when nothing at all is
            // lawful. A partially-blocked chamber seats what it lawfully can.
            if ($plan['blocked']) {
                $this->recordBlocked($election, $legislature, $plan);

                if ($plan['fully_blocked']) {
                    return $election->refresh();
                }
            }

            $races = $this->createRaces($election, $legislature, $plan);

            $this->audit->append(
                module: 'elections',
                event: 'election.scheduled',
                payload: [
                    'election_id'        => $election->id,
                    'legislature_id'     => $legislature->id,
                    'kind'               => $election->kind,
                    'created'            => $created,
                    'district_map_id'    => $election->district_map_id,
                    'approval_opens_at'  => $election->approval_opens_at?->toIso8601String(),
                    'finalist_cutoff_at' => $election->finalist_cutoff_at?->toIso8601String(),
                    'ranked_opens_at'    => $election->ranked_opens_at?->toIso8601String(),
                    'ranked_closes_at'   => $election->ranked_closes_at?->toIso8601String(),
                    // X pre-published with the scheduling order (CLK-21).
                    'races'              => array_map(fn (ElectionRace $r) => [
                        'race_id'        => $r->id,
                        'district_id'    => $r->district_id,
                        'seat_kind'      => $r->seat_kind,
                        'seats'          => $r->seats,
                        'finalist_count' => $r->finalist_count,
                    ], $races),
                ],
                ref: 'F-ELB-001',
                jurisdictionId: $jurisdictionId,
            );

            if ($election->status === Election::STATUS_SCHEDULED) {
                $this->openApproval($election);
            }

            $this->armPhaseTimers($election);

            // C-R1 (votes_laws §D): queued referendum questions ride the
            // next jurisdiction-wide ballot — attach when its schedule is
            // set/confirmed (idempotent; the CLK-18 cutoff re-checks).
            app(ReferendumService::class)->attachQueued($election->refresh());

            $this->syncGeneralCompanions($election);

            return $election->refresh();
        });
    }

    /**
     * §B.2.1 — inside the certification transaction of election N the
     * handler (WI-B5, F-ELB-004) creates election N+1 with its approval
     * phase open immediately (no dead period; CLK-18 window opens at
     * certification). Dates stay NULL until the next CLK-01 fire confirms
     * them through scheduleGeneral().
     */
    public function openSuccessor(Election $certified): Election
    {
        $legislature = $certified->legislature;

        if ($legislature === null) {
            throw new ConstitutionalViolation(
                __('Cannot open a successor approval phase for an election without a legislature.'),
                'Art. II §2'
            );
        }

        return DB::transaction(function () use ($certified, $legislature) {
            Legislature::query()->whereKey($legislature->id)->lockForUpdate()->firstOrFail();
            $existing = Election::query()->where('prior_election_id', $certified->id)
                ->where('legislature_id', $legislature->id)->where('kind', Election::KIND_GENERAL)->first();
            if ($existing !== null) {
                $this->syncGeneralCompanions($existing);

                return $existing;
            }
            $successor = Election::create([
                'jurisdiction_id'   => $certified->jurisdiction_id,
                'legislature_id'    => $legislature->id,
                'kind'              => Election::KIND_GENERAL,
                'status'            => Election::STATUS_SCHEDULED,
                'trigger'           => 'scheduled',
                'voting_method'     => $this->votingMethodSnapshot($certified->jurisdiction_id),
                'election_board_id' => $this->activeBoardId($certified->jurisdiction_id),
                'prior_election_id' => $certified->id,
                'approval_opens_at' => now(),
            ]);

            $plan = $this->racePlan($legislature);

            if ($plan['blocked']) {
                $this->recordBlocked($successor, $legislature, $plan);
            } else {
                $this->createRaces($successor, $legislature, $plan);
                $this->openApproval($successor);
            }

            // Questions queued while no covering ballot existed attach to
            // the fresh successor immediately (C-R1, votes_laws §D).
            app(ReferendumService::class)->attachQueued($successor->refresh());

            $this->syncGeneralCompanions($successor);

            return $successor->refresh();
        });
    }

    /**
     * Recurring office ballots share this exact general cycle's public dates.
     * Creation is scoped to its jurisdiction and serialized on the anchor row;
     * unique owner/anchor indexes also protect against concurrent delivery.
     * Conversion elections retain their existing, separate scheduling path.
     */
    public function syncGeneralCompanions(Election $general): void
    {
        DB::transaction(function () use ($general) {
            $general = Election::query()->whereKey($general->id)->lockForUpdate()->firstOrFail();
            if ($general->kind !== Election::KIND_GENERAL
                || ! in_array($general->status, [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN], true)) {
                return;
            }
            foreach (\App\Models\Executive::query()->where('jurisdiction_id', $general->jurisdiction_id)
                ->where('source_legislature_id', $general->legislature_id)->where('status', \App\Models\Executive::STATUS_ELECTED)->lazyById(20) as $office) {
                $kind = $office->type === \App\Models\Executive::TYPE_INDIVIDUAL ? ElectionRace::SEAT_KIND_SINGLE : ElectionRace::SEAT_KIND_EXEC_COMMITTEE;
                $seats = $kind === ElectionRace::SEAT_KIND_SINGLE ? 1 : $this->publishedOfficeSeats('executive_id', $office->id, $kind);
                $this->syncGeneralCompanion($general, 'executive_id', $office->id, Election::KIND_EXECUTIVE, $kind, $seats);
            }
            foreach (\App\Models\Judiciary::query()->where('jurisdiction_id', $general->jurisdiction_id)
                ->where('source_legislature_id', $general->legislature_id)->where('status', \App\Models\Judiciary::STATUS_ELECTED)
                ->where('type', \App\Models\Judiciary::TYPE_ELECTED)->lazyById(20) as $office) {
                $seats = $this->publishedOfficeSeats('judiciary_id', $office->id, ElectionRace::SEAT_KIND_JUDICIAL_GROUP, (int) $office->judge_count);
                $this->syncGeneralCompanion($general, 'judiciary_id', $office->id, Election::KIND_JUDICIAL, ElectionRace::SEAT_KIND_JUDICIAL_GROUP, $seats);
            }
        });
    }

    private function publishedOfficeSeats(string $ownerKey, string $ownerId, string $seatKind, int $fallback = 0): int
    {
        $seats = (int) (ElectionRace::query()->join('elections as owner_election', 'owner_election.id', '=', 'election_races.election_id')
            ->where('owner_election.'.$ownerKey, $ownerId)->whereNull('owner_election.deleted_at')
            ->whereIn('owner_election.status', [Election::STATUS_CERTIFIED, Election::STATUS_FINAL])
            ->where('election_races.seat_kind', $seatKind)->orderByDesc('owner_election.created_at')->orderByDesc('owner_election.id')
            ->value('election_races.seats') ?? $fallback);
        if ($seats < 1) {
            throw new ConstitutionalViolation(__('The elected office has no published seat count for its next election.'), 'CLK-01 · CLK-10');
        }

        return $seats;
    }

    private function syncGeneralCompanion(Election $general, string $ownerKey, string $ownerId, string $kind, string $seatKind, int $seats): void
    {
        $companion = Election::query()->where('general_cycle_election_id', $general->id)->where($ownerKey, $ownerId)->first();
        if ($companion !== null && ! in_array($companion->status, [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN], true)) {
            foreach (['approval_opens_at', 'finalist_cutoff_at', 'ranked_opens_at', 'ranked_closes_at'] as $field) {
                if ($companion->getAttribute($field)?->toIso8601String() !== $general->getAttribute($field)?->toIso8601String()) {
                    throw new ConstitutionalViolation(__('A linked office ballot is already frozen; its general cycle dates cannot be changed.'), 'CLK-18 · CLK-21');
                }
            }
            return;
        }
        if ($companion === null) {
            $companion = Election::create([
                'jurisdiction_id' => $general->jurisdiction_id, 'legislature_id' => $general->legislature_id,
                'general_cycle_election_id' => $general->id, $ownerKey => $ownerId, 'kind' => $kind,
                'status' => Election::STATUS_SCHEDULED, 'trigger' => 'scheduled',
                'voting_method' => $general->voting_method, 'constitutional_version' => $general->constitutional_version,
                'election_board_id' => $general->election_board_id,
            ]);
            ElectionRace::create([
                'election_id' => $companion->id, 'jurisdiction_id' => $general->jurisdiction_id, 'district_id' => null,
                'seat_kind' => $seatKind, 'seats' => $seats, 'finalist_count' => $this->finalistMultiplier($general->jurisdiction_id) * $seats,
                'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS, 'status' => Election::STATUS_SCHEDULED,
            ]);
            $this->audit->append(module: 'elections', event: 'election.general_companion_created',
                payload: ['election_id' => $companion->id, 'general_cycle_election_id' => $general->id, $ownerKey => $ownerId, 'seats' => $seats],
                ref: 'CLK-01 · CLK-10', jurisdictionId: $general->jurisdiction_id);
        }
        foreach (['approval_opens_at', 'finalist_cutoff_at', 'ranked_opens_at', 'ranked_closes_at'] as $field) {
            $companion->setAttribute($field, $general->getAttribute($field));
        }
        $changed = $companion->isDirty();
        if ($changed) $companion->save();
        if ($general->status === Election::STATUS_APPROVAL_OPEN && $companion->status === Election::STATUS_SCHEDULED) {
            $this->openApproval($companion);
        }
        if ($changed && $general->ranked_closes_at !== null) $this->armPhaseTimers($companion);
    }

    /**
     * Schedule the special election for a vacancy (countback exhausted —
     * §B.2.6), or force-schedule it from the CLK-04 backstop. The ranked
     * window must fall inside [declared_at + special_election_min_days,
     * declared_at + special_election_max_days] (Art. II §5); a forced
     * backstop schedule past the window records the violation (the
     * backstop's own audit entry) but still produces an election —
     * discretion can never produce "no election".
     */
    public function scheduleSpecial(Vacancy $vacancy, ?ClockTimer $timer = null, bool $forced = false): Election
    {
        $declaredAt = $vacancy->declared_at ?? $vacancy->detected_at ?? now();
        $minDays    = $this->settings->resolveInt($vacancy->jurisdiction_id, 'special_election_min_days', 90);
        $maxDays    = $this->settings->resolveInt($vacancy->jurisdiction_id, 'special_election_max_days', 180);

        $windowOpens  = $declaredAt->copy()->addDays($minDays);
        $windowCloses = $declaredAt->copy()->addDays($maxDays);

        return DB::transaction(function () use ($vacancy, $timer, $forced, $windowOpens, $windowCloses) {
            if ($vacancy->special_election_id !== null) {
                return Election::query()->findOrFail($vacancy->special_election_id);
            }

            [$member, $originalRace] = $this->vacatedSeat($vacancy);

            $approvalMinDays  = $this->approvalMinDays($vacancy->jurisdiction_id);
            $rankedWindowDays = $this->rankedWindowDays($vacancy->jurisdiction_id);

            $opens  = now();
            $cutoff = $opens->copy()->addDays($approvalMinDays);
            $rOpen  = $cutoff->copy()->addDays(self::RANKED_GAP_DAYS);
            if ($rOpen->lt($windowOpens)) {
                $rOpen = $windowOpens->copy();
            }
            $rClose = $rOpen->copy()->addDays($rankedWindowDays);

            if ($rClose->gt($windowCloses) && ! $forced) {
                throw new ConstitutionalViolation(
                    __('Special election ranked window falls outside the constitutional window.'),
                    'Art. II §5'
                );
            }

            $raceJurisdiction = $originalRace?->jurisdiction_id ?? $vacancy->jurisdiction_id;

            $election = Election::create([
                'jurisdiction_id'       => $vacancy->jurisdiction_id,
                'legislature_id'        => $vacancy->legislature_id,
                'kind'                  => Election::KIND_SPECIAL,
                'status'                => Election::STATUS_SCHEDULED,
                'trigger'               => 'vacancy',
                'voting_method'         => $this->votingMethodSnapshot($vacancy->jurisdiction_id),
                'election_board_id'     => $this->activeBoardId($vacancy->jurisdiction_id),
                'vacancy_id'            => $vacancy->id,
                'triggered_by_timer_id' => $timer?->id,
                'approval_opens_at'     => $opens,
                'finalist_cutoff_at'    => $cutoff,
                'ranked_opens_at'       => $rOpen,
                'ranked_closes_at'      => $rClose,
            ]);

            // ONE race, scoped to the vacated seat's footprint (its district,
            // its Type B CLUMP, or the at-large jurisdiction), for exactly the
            // vacant seat. The clump key MUST ride along: a Type B panel seat's
            // by-election belongs to that panel's constituents alone — dropping
            // type_b_panel_id falls RaceFootprint's COALESCE through to the
            // parent jurisdiction, re-enfranchising the whole parent (the pooled
            // electorate the per-clump fix removed) and losing per-panel seat
            // attribution. Copy it from the vacated seat's original race.
            $race = ElectionRace::create([
                'election_id'     => $election->id,
                'district_id'     => $originalRace?->district_id,
                'type_b_panel_id' => $originalRace?->type_b_panel_id,
                'jurisdiction_id' => $raceJurisdiction,
                'seat_kind'       => $originalRace?->seat_kind ?? ($member?->seat_type === 'b' ? ElectionRace::SEAT_KIND_TYPE_B : ElectionRace::SEAT_KIND_TYPE_A),
                'seats'           => 1,
                'finalist_count'  => max(1, $this->finalistMultiplier($vacancy->jurisdiction_id)),
                'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                'status'          => Election::STATUS_SCHEDULED,
            ]);

            $vacancy->forceFill([
                'status'              => Vacancy::STATUS_SPECIAL_SCHEDULED,
                'special_election_id' => $election->id,
            ])->save();

            $this->audit->append(
                module: 'elections',
                event: 'election.scheduled',
                payload: [
                    'election_id'        => $election->id,
                    'kind'               => Election::KIND_SPECIAL,
                    'vacancy_id'         => $vacancy->id,
                    'forced_by_backstop' => $forced,
                    'window_opens_at'    => $windowOpens->toIso8601String(),
                    'window_closes_at'   => $windowCloses->toIso8601String(),
                    'ranked_opens_at'    => $rOpen->toIso8601String(),
                    'ranked_closes_at'   => $rClose->toIso8601String(),
                    'races'              => [[
                        'race_id'        => $race->id,
                        'district_id'    => $race->district_id,
                        'seat_kind'      => $race->seat_kind,
                        'seats'          => $race->seats,
                        'finalist_count' => $race->finalist_count,
                    ]],
                ],
                ref: 'CLK-04',
                jurisdictionId: $vacancy->jurisdiction_id,
            );

            $this->openApproval($election);
            $this->armPhaseTimers($election);

            return $election->refresh();
        });
    }

    /**
     * Phase D (PHASE_D_DESIGN_executive §B.2.5) — the EXECUTIVE election
     * fired when an F-LEG-015 conversion process passes: kind `executive`,
     * lockstep-anchored to the legislature, ONE race —
     *
     *   committee model  ⇒ seat_kind `exec_committee`, seats = the act's
     *                      member count (≥ 5, NO ceiling — Art. III §2;
     *                      counted by the untouched PR-STV path);
     *   individual model ⇒ seat_kind `single`, seats = 1 (RCV;
     *                      deriveAdvisors seats ranks 1–4 at
     *                      certification — Art. III §3).
     *
     * The FIRST election after conversion inherits the legislature's
     * remaining term (CertificationService::inheritedWindow at seating —
     * lockstep is never reset by conversion, CLK-10); thereafter exec
     * races ride the general election (CLK-01).
     */
    public function scheduleExecutive(
        \App\Models\Executive $executive,
        Legislature $legislature,
        string $targetType,
        int $seats,
        array $dates = [],
    ): Election {
        return DB::transaction(function () use ($executive, $legislature, $targetType, $seats, $dates) {
            $existing = Election::query()
                ->where('executive_id', $executive->id)
                ->where('kind', Election::KIND_EXECUTIVE)
                ->whereNotIn('status', [Election::STATUS_FINAL, Election::STATUS_CANCELLED, Election::STATUS_CERTIFIED])
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $jurisdictionId = (string) $legislature->jurisdiction_id;

            $isCommittee = $targetType === \App\Models\Executive::TYPE_COMMITTEE;
            $raceSeats   = $isCommittee ? $seats : 1;

            $election = Election::create([
                'jurisdiction_id'   => $jurisdictionId,
                'legislature_id'    => (string) $legislature->id,
                'executive_id'      => (string) $executive->id,
                'kind'              => Election::KIND_EXECUTIVE,
                'status'            => Election::STATUS_SCHEDULED,
                'trigger'           => 'conversion_act',
                'voting_method'     => $this->votingMethodSnapshot($jurisdictionId),
                'election_board_id' => $this->activeBoardId($jurisdictionId),
            ]);

            $this->applySchedule($election, $dates);

            $race = ElectionRace::create([
                'election_id'     => $election->id,
                'district_id'     => null,
                'jurisdiction_id' => $jurisdictionId,
                'seat_kind'       => $isCommittee ? ElectionRace::SEAT_KIND_EXEC_COMMITTEE : ElectionRace::SEAT_KIND_SINGLE,
                'seats'           => $raceSeats,
                'finalist_count'  => $this->finalistMultiplier($jurisdictionId) * $raceSeats,
                'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                'status'          => Election::STATUS_SCHEDULED,
            ]);

            $this->audit->append(
                module: 'elections',
                event: 'election.scheduled',
                payload: [
                    'election_id'  => $election->id,
                    'kind'         => Election::KIND_EXECUTIVE,
                    'executive_id' => (string) $executive->id,
                    'target_type'  => $targetType,
                    'races'        => [[
                        'race_id'        => $race->id,
                        'seat_kind'      => $race->seat_kind,
                        'seats'          => $race->seats,
                        'finalist_count' => $race->finalist_count,
                    ]],
                ],
                ref: 'F-LEG-015',
                jurisdictionId: $jurisdictionId,
            );

            $this->openApproval($election);
            $this->armPhaseTimers($election);

            return $election->refresh();
        });
    }

    /**
     * Phase E (PHASE_E_DESIGN_judiciary §B.5) — the JUDICIAL election fired
     * when an F-LEG-018 conversion process passes: kind `judicial`,
     * lockstep-anchored to the legislature, ONE race —
     *
     *   seat_kind `judicial_group`, seats = the act's judge_count
     *   (≥ judiciary_min_judges_per_race, NO ceiling — Art. IV §1; judges
     *   are elected in GROUPS by the whole population, Art. IV §3; counted
     *   by the UNTOUCHED PR-STV/Droop path).
     *
     * The FIRST election after conversion inherits the legislature's
     * remaining term (CertificationService::inheritedWindow at seating —
     * lockstep is never reset by conversion, CLK-10); thereafter judicial
     * races ride the general election (CLK-01) — the executive precedent.
     */
    public function scheduleJudicial(
        \App\Models\Judiciary $judiciary,
        Legislature $legislature,
        int $seats,
        array $dates = [],
    ): Election {
        return DB::transaction(function () use ($judiciary, $legislature, $seats, $dates) {
            $existing = Election::query()
                ->where('judiciary_id', $judiciary->id)
                ->where('kind', Election::KIND_JUDICIAL)
                ->whereNotIn('status', [Election::STATUS_FINAL, Election::STATUS_CANCELLED, Election::STATUS_CERTIFIED])
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $jurisdictionId = (string) $legislature->jurisdiction_id;

            $election = Election::create([
                'jurisdiction_id'   => $jurisdictionId,
                'legislature_id'    => (string) $legislature->id,
                'judiciary_id'      => (string) $judiciary->id,
                'kind'              => Election::KIND_JUDICIAL,
                'status'            => Election::STATUS_SCHEDULED,
                'trigger'           => 'conversion_act',
                'voting_method'     => $this->votingMethodSnapshot($jurisdictionId),
                'election_board_id' => $this->activeBoardId($jurisdictionId),
            ]);

            $this->applySchedule($election, $dates);

            $race = ElectionRace::create([
                'election_id'     => $election->id,
                'district_id'     => null,
                'jurisdiction_id' => $jurisdictionId,
                'seat_kind'       => ElectionRace::SEAT_KIND_JUDICIAL_GROUP,
                'seats'           => $seats,
                'finalist_count'  => $this->finalistMultiplier($jurisdictionId) * $seats,
                'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                'status'          => Election::STATUS_SCHEDULED,
            ]);

            $this->audit->append(
                module: 'elections',
                event: 'election.scheduled',
                payload: [
                    'election_id'  => $election->id,
                    'kind'         => Election::KIND_JUDICIAL,
                    'judiciary_id' => (string) $judiciary->id,
                    'races'        => [[
                        'race_id'        => $race->id,
                        'seat_kind'      => $race->seat_kind,
                        'seats'          => $race->seats,
                        'finalist_count' => $race->finalist_count,
                    ]],
                ],
                ref: 'F-LEG-018',
                jurisdictionId: $jurisdictionId,
            );

            $this->openApproval($election);
            $this->armPhaseTimers($election);

            return $election->refresh();
        });
    }

    // =========================================================================
    // Race generation — the §B.4 ruling
    // =========================================================================

    /**
     * Compute the race structure for a legislature under the §B.4 ruling.
     *
     * @return array{
     *   blocked: bool,
     *   district_map_id: ?string,
     *   kinds: array<string, array{mode: string, seats?: int, reason?: string, citation?: string, districts?: \Illuminate\Support\Collection}>
     * }
     */
    public function racePlan(Legislature $legislature): array
    {
        $ceiling = ConstitutionalDefaults::ceiling($legislature->jurisdiction_id);

        $activeMap = LegislatureDistrictMap::query()
            ->where('legislature_id', $legislature->id)
            ->active()
            ->first();

        $districts = $activeMap === null
            ? collect()
            : LegislatureDistrict::query()->where('map_id', $activeMap->id)->get();

        $kinds   = [];
        $blocked = false;

        $typeA = (int) $legislature->type_a_seats;

        if ($districts->isNotEmpty()) {
            $outOfBounds = $districts->first(fn ($d) => $d->seats < 1 || $d->seats > $ceiling);

            if ($outOfBounds !== null) {
                $kinds['type_a'] = [
                    'mode'     => 'blocked',
                    'reason'   => "district {$outOfBounds->id} has {$outOfBounds->seats} seats (allowed 1–{$ceiling})",
                    'citation' => 'Art. II §2; Art. II §8',
                ];
                $blocked = true;
            } else {
                $kinds['type_a'] = ['mode' => 'districts', 'districts' => $districts];
            }
        } elseif ($typeA >= 1 && $typeA <= $ceiling) {
            // No map, seats within the max: ONE at-large race is the
            // constitutional default (Art. II §8 — subdivision is
            // forbidden unless seats exceed the max).
            $kinds['type_a'] = ['mode' => 'at_large', 'seats' => $typeA];
        } else {
            $kinds['type_a'] = [
                'mode'     => 'blocked',
                'reason'   => "type_a_seats {$typeA} exceeds the per-race maximum {$ceiling} and no active district map exists — subdivision is mandatory before any election",
                'citation' => 'Art. II §8',
            ];
            $blocked = true;
        }

        $typeB = (int) $legislature->type_b_seats;

        // Work row W-0712, operator ruling 2026-12-20 (rubric zero-panel-seats-serving-members):
        // a place that chose no Type B seats elects none, also while its panel members still
        // serve. Their seats end at the next general election (PanelSeatsEnd).
        if ($typeB > 0 && \App\Services\Legislature\TypeBResize::choseZero((string) $legislature->jurisdiction_id)) {
            $typeB = 0;
        }

        if ($typeB > 0) {
            // THE TYPE B RACE SHAPE (operator ruling 2026-07-29, CLAUDE.md
            // "Bicameral Support"): Type B is one at-large race PER CLUMP when a
            // stage-two grouping has been activated, or PER CHILD when ungrouped
            // — NEVER one pooled race over all the parent's residents (that let
            // population dominate equal representation). This branch resolves the
            // PER-CLUMP case; per-child for ungrouped chambers is the sequenced
            // Wave 4 follow-up (the temporary pooled path is the final else).
            $activeGrouping = DB::table('legislature_type_b_groupings')
                ->where('legislature_id', $legislature->id)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->first();

            if ($activeGrouping !== null
                && ! (bool) $legislature->type_b_needs_districting
                && (int) $activeGrouping->seats_total === $typeB) {
                // PER-CLUMP. Each panel elects its OWN rep_floor seats at-large
                // from the UNION of the panel's constituents' residents
                // (RaceFootprint LEFT JOINs the panel members). The 5–9 band does
                // not bind these races; a panel seats rep_floor (no bonus seat —
                // operator ruling 2026-09-05). Seats are exact by construction:
                // Σ panel.seats = grouping.seats_total = type_b.
                // Guarded above: this fires ONLY when the grouping is CURRENT.
                // A 0-seat panel (an empty constituent's own panel on an
                // ungrouped map, operator order 2026-09-05 — the ladder
                // seats an empty part 0) holds no race, exactly as the
                // per-child branch skips an inert child.
                $panels = DB::table('legislature_type_b_panels')
                    ->where('grouping_id', $activeGrouping->id)
                    ->whereNull('deleted_at')
                    ->where('seats', '>', 0)
                    ->orderBy('panel_number')
                    ->get();

                $kinds['type_b'] = ['mode' => 'panels', 'panels' => $panels];
            } elseif ($activeGrouping !== null) {
                // STALE GROUPING GUARD (DRIFT + R-A, hardened by the 2026-07-29
                // adversarial pass). An active grouping is lawful to elect ONLY
                // when it is CURRENT — the chamber is not re-flagged AND
                // grouping.seats_total == type_b_seats. A re-seed
                // (ApportionmentSeedCommand's $existing branch) resizes/re-flags
                // the Legislature column WITHOUT touching the grouping trio, so the
                // two diverge; and racePlan reads the grouping. Emitting a stale
                // grouping's races would seat Σ seats ≠ type_b_seats (DRIFT — always
                // wrong, CLAUDE.md) and silently bypass the R-A block. So a stale
                // grouping BLOCKS until re-grouped (re-running the mapper archives
                // the old plan and mints a current one that clears the flag).
                $kinds['type_b'] = [
                    'mode'     => 'blocked',
                    'reason'   => "type_b grouping is stale — grouping seats_total {$activeGrouping->seats_total} vs type_b_seats {$typeB}"
                        . ((bool) $legislature->type_b_needs_districting ? ' and the chamber is re-flagged for districting' : '')
                        . '; re-grouping required before it can elect',
                    'citation' => 'Art. V §3',
                ];
                $blocked = true;
            } elseif ((bool) $legislature->type_b_needs_districting) {
                // R-A GUARD (operator ruling 2026-07-28, V3_SYNTHESIS_PLAN §10;
                // "We will not playtest Type B elections until this is fixed.").
                //
                // A chamber flagged `type_b_needs_districting` has run out of
                // ladder rungs: its Type B seats exceed the Type A total even at
                // two-per-constituent, the floor the ladder never goes below
                // (TypeBBoundTest pins the invariant type_b > type_a IFF the
                // flag). The lawful remedy is stage-two Type B districting —
                // grouping whole constituent jurisdictions into equal, compact
                // shared panels over an adjacency graph, never a cut through
                // this race. That mapper is lane 1's and does not exist yet, so
                // scheduling a single giant at-large race now is exactly the
                // playtest the operator forbade.
                //
                // So the Type B half is BLOCKED until the flag clears — which is
                // precisely what the mapper does when it lands, at which point
                // this branch stops firing and the at-large race below resumes.
                //
                // Two properties this must keep. It is a PER-KIND block: the
                // type_a half above is untouched and elects normally — a flagged
                // bicameral chamber's lower house is not condemned with its
                // upper. And it is UNCONDITIONAL ON WORLD CLASS: racePlan takes
                // no instance_class and this keys only on the persisted flag, so
                // demo, sandbox, scale_demo and standard instances refuse alike.
                //
                // Niue's already-seated over-bound chamber stays seated and
                // labeled — this guards SCHEDULING, not sitting members; its
                // re-seat rides the same mapper.
                $kinds['type_b'] = [
                    'mode'     => 'blocked',
                    'reason'   => "type_b half is flagged type_b_needs_districting ({$typeB} seats exceed the Type A total) — stage-two Type B districting must group its constituents into shared panels before it can elect",
                    'citation' => 'Art. V §3',
                ];
                $blocked = true;
            } else {
                // PER-CHILD (ungrouped) — operator ruling 2026-07-29. An ungrouped
                // Type B chamber elects one at-large race PER DIRECT CHILD, each
                // seating that child's OWN contribution from its OWN residents,
                // NEVER one pooled race (a pooled race lets population dominate the
                // equal representation Type B exists to deliver).
                //
                // Seats per child mirror TypeBSeatLadder::sumAt EXACTLY: a >5-pop
                // child seats rep_floor; a ≤5-pop child seats min(pop, rep_floor);
                // a 0-pop space is inert (no race). type_b_seats was set from that
                // same formula over the same child set (parent_id + deleted_at
                // NULL, populations from jurisdictions.population — ApportionmentSeed
                // / ActivationService), so Σ child seats == type_b_seats by
                // construction. The child IS the district: jurisdiction_id scopes
                // the electorate via RaceFootprint (per-child needs no panel key).
                // The 5–9 band does not bind these at-large races.
                $repFloor = max(TypeBSeatLadder::MIN_REP, (int) $legislature->type_b_rep_floor);
                $children = DB::table('jurisdictions')
                    ->where('parent_id', $legislature->jurisdiction_id)
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->get(['id', 'population']);

                $childRaces = [];
                $childSum   = 0;
                foreach ($children as $child) {
                    $pop   = max(0, (int) $child->population);
                    $seats = $pop <= TypeBSeatLadder::TINY_POP ? min($pop, $repFloor) : $repFloor;
                    if ($seats > 0) {
                        $childRaces[] = (object) ['jurisdiction_id' => (string) $child->id, 'seats' => $seats];
                        $childSum += $seats;
                    }
                }

                if ($childRaces !== [] && $childSum === $typeB) {
                    // Exact by construction — one at-large race per inhabited child.
                    $kinds['type_b'] = ['mode' => 'children', 'children' => $childRaces];
                } else {
                    // DRIFT GUARD (DRIFT IS ALWAYS WRONG). The live per-child seat
                    // sum diverged from the persisted type_b_seats — a re-seed
                    // changed the constituent set without re-sizing the column, or
                    // no inhabited direct children remain. Emitting these races
                    // would seat ≠ the chamber's fixed size, so BLOCK until re-seeded
                    // (mirrors the stale-grouping guard for the grouped path).
                    $kinds['type_b'] = [
                        'mode'     => 'blocked',
                        'reason'   => "type_b per-child seats {$childSum} diverge from type_b_seats {$typeB}"
                            . ($childRaces === [] ? ' (no inhabited direct children)' : ' (constituent set changed without a re-seed)')
                            . ' — re-seed required before it can elect',
                        'citation' => 'Art. V §3',
                    ];
                    $blocked = true;
                }
            }
        }

        // PER-KIND BLOCKING (operator ruling 2026-07-25). A chamber whose
        // type_b half has no lawful race must NOT lose its perfectly lawful
        // type_a district races with it. His framing: "maps that don't have
        // problems, we proceed. Maps that do have problems, we will not
        // proceed, and we keep them flagged."
        //
        // Before this, `blocked` was a single run-level flag and one bad kind
        // condemned the whole plan — which cost 218,320 districts / 1,568,448
        // type_a seats planet-wide, Earth's own lower house among them, purely
        // because their chambers' type_b halves exceed the per-race maximum.
        //
        // `blocked` is KEPT for callers that only ask "is anything wrong?";
        // `fully_blocked` is the one that means "generate nothing".
        $generable = collect($kinds)->reject(fn ($spec) => $spec['mode'] === 'blocked');

        return [
            'blocked'         => $blocked,
            'fully_blocked'   => $generable->isEmpty(),
            'generable_kinds' => $generable->keys()->all(),
            'district_map_id' => $districts->isNotEmpty() ? $activeMap?->id : null,
            'kinds'           => $kinds,
        ];
    }

    /**
     * ElectionSchedulingDelegate::generateRaces — the F-ELB-001 handler's
     * map-derived race generation seam (WI-B4). A blocked plan (§B.4) is a
     * SCHEDULING-TIME ENGINE REJECTION here: the violation rolls the whole
     * filing back and the engine records the rejected=true chain entry
     * with the citation (counting design §A.5 — "never a counting-time
     * fudge"). The clock-driven direct path (scheduleGeneral) records the
     * persisted blocked posture instead.
     *
     * @return list<array{race_id: string, district_id: string|null, seats: int, finalist_count: int}>
     */
    public function generateRaces(Election $election, array $payload = []): array
    {
        $legislature = $election->legislature;

        if ($legislature === null) {
            return [];
        }

        $plan = $this->racePlan($legislature);

        // Refuse ONLY when no kind is lawful. A filing that can lawfully seat
        // half a chamber should seat that half and flag the rest, not roll the
        // whole thing back (operator ruling 2026-07-25).
        if ($plan['fully_blocked']) {
            $reasons = collect($plan['kinds'])
                ->filter(fn ($spec) => $spec['mode'] === 'blocked')
                ->map(fn ($spec, $kind) => "{$kind}: {$spec['reason']}")
                ->implode('; ');

            throw new ConstitutionalViolation(
                __('Race generation is blocked pending subdivision — :reasons.', ['reasons' => $reasons]),
                'Art. II §8'
            );
        }

        if ($plan['blocked']) {
            $this->recordBlocked($election, $election->legislature, $plan);
        }

        return array_map(fn (ElectionRace $r) => [
            'race_id'        => (string) $r->id,
            'district_id'    => $r->district_id !== null ? (string) $r->district_id : null,
            'seats'          => (int) $r->seats,
            'finalist_count' => (int) $r->finalist_count,
        ], $this->createRaces($election, $legislature, $plan));
    }

    /**
     * Materialize the plan into election_races rows (idempotent: an
     * election that already has races keeps them). X = finalist_multiplier
     * × seats (CLK-21) is resolved here and frozen per race.
     *
     * @return ElectionRace[]
     */
    public function createRaces(Election $election, Legislature $legislature, ?array $plan = null): array
    {
        $plan ??= $this->racePlan($legislature);

        // Refuse only when NO kind is lawful. A partially-blocked plan
        // materializes its lawful kinds and skips the rest — the blocked kinds
        // are dropped in the loop below, and their posture is recorded by the
        // caller (operator ruling 2026-07-25, per-kind blocking).
        if ($plan['fully_blocked']) {
            throw new ConstitutionalViolation(
                __('Race generation is blocked pending subdivision.'),
                'Art. II §8'
            );
        }

        $existing = $election->races()->get();
        if ($existing->isNotEmpty()) {
            return $existing->all();
        }

        $multiplier = $this->finalistMultiplier($legislature->jurisdiction_id);
        $races      = [];

        foreach ($plan['kinds'] as $kind => $spec) {
            // A blocked kind generates nothing and does not stop its siblings.
            // Its posture is recorded on the election by recordBlocked().
            if ($spec['mode'] === 'blocked') {
                continue;
            }

            if ($spec['mode'] === 'districts') {
                foreach ($spec['districts'] as $district) {
                    $races[] = ElectionRace::create([
                        'election_id'     => $election->id,
                        'district_id'     => $district->id,
                        'jurisdiction_id' => $district->jurisdiction_id ?? $legislature->jurisdiction_id,
                        'seat_kind'       => $kind,
                        'seats'           => (int) $district->seats,
                        'finalist_count'  => $multiplier * (int) $district->seats,
                        'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                        'status'          => $election->status,
                    ]);
                }
            } elseif ($spec['mode'] === 'panels') {
                // PER-CLUMP TYPE B (operator ruling 2026-07-29): one at-large
                // race per panel, keyed by type_b_panel_id so RaceFootprint
                // enfranchises the UNION of the panel's constituents — never the
                // whole parent. seats = panel.seats (= rep_floor; no bonus seat).
                foreach ($spec['panels'] as $panel) {
                    if ((int) $panel->seats < 1) {
                        continue;   // an empty constituent's 0-seat panel holds no race
                    }
                    $races[] = ElectionRace::create([
                        'election_id'     => $election->id,
                        'district_id'     => null,
                        'type_b_panel_id' => $panel->id,
                        'jurisdiction_id' => $legislature->jurisdiction_id,
                        'seat_kind'       => $kind,
                        'seats'           => (int) $panel->seats,
                        'finalist_count'  => $multiplier * (int) $panel->seats,
                        'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                        'status'          => $election->status,
                    ]);
                }
            } elseif ($spec['mode'] === 'children') {
                // PER-CHILD TYPE B (operator ruling 2026-07-29): one at-large race
                // per DIRECT CHILD, jurisdiction_id = the child so RaceFootprint
                // enfranchises that child's residents alone — no panel key (the
                // child IS the unit). seats = the child's ladder contribution;
                // Σ = type_b_seats (enforced in racePlan's drift guard).
                foreach ($spec['children'] as $childRace) {
                    $races[] = ElectionRace::create([
                        'election_id'     => $election->id,
                        'district_id'     => null,
                        'type_b_panel_id' => null,
                        'jurisdiction_id' => $childRace->jurisdiction_id,
                        'seat_kind'       => $kind,
                        'seats'           => (int) $childRace->seats,
                        'finalist_count'  => $multiplier * (int) $childRace->seats,
                        'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                        'status'          => $election->status,
                    ]);
                }
            } else { // at_large
                $races[] = ElectionRace::create([
                    'election_id'     => $election->id,
                    'district_id'     => null,
                    'jurisdiction_id' => $legislature->jurisdiction_id,
                    'seat_kind'       => $kind,
                    'seats'           => (int) $spec['seats'],
                    'finalist_count'  => $multiplier * (int) $spec['seats'],
                    'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                    'status'          => $election->status,
                ]);
            }
        }

        if ($plan['district_map_id'] !== null && $election->district_map_id === null) {
            $election->forceFill(['district_map_id' => $plan['district_map_id']])->save();
        }

        return $races;
    }

    // =========================================================================
    // Phase moves (single ESM-03 authority — each audited)
    // =========================================================================

    /** scheduled → approval_open (CLK-18 window opens; WF-CIV-08 begins). */
    public function openApproval(Election $election): Election
    {
        return $this->transition($election, Election::STATUS_APPROVAL_OPEN, attributes: [
            'approval_opens_at' => $election->approval_opens_at ?? now(),
        ]);
    }

    /**
     * approval_open → finalist_cutoff (CLK-18 close / CLK-21) — one
     * transaction: final frozen standings rollup per race, top
     * `finalist_count` candidacies → finalist, the rest → non_finalist
     * (WRITE-IN ELIGIBLE — the right to stand is preserved, Art. I),
     * withdrawals locked from here (F-CAN-003 enforces against
     * finalist_cutoff_at). Ties at the line break by earlier validated_at
     * (registration seniority), recorded with citation.
     */
    public function applyFinalistCutoff(Election $election): Election
    {
        return DB::transaction(function () use ($election) {
            $fresh = Election::query()->whereKey($election->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== Election::STATUS_APPROVAL_OPEN) {
                return $fresh ?? $election; // idempotent no-op (timer re-fires, races already cut)
            }

            // Last attach point before the ballot freezes (CLK-18 — the
            // votes_laws §D hook): queued questions for this jurisdiction
            // ride this ballot.
            app(ReferendumService::class)->attachQueued($fresh);

            foreach ($fresh->races()->get() as $race) {
                $standings = $this->approvals->rollupRace($race, freeze: true);

                $eligible = Candidacy::query()
                    ->where('race_id', $race->id)
                    ->whereIn('status', [Candidacy::STATUS_VALIDATED, Candidacy::STATUS_IN_POOL])
                    ->get()
                    ->keyBy('id');

                $counts = collect($standings)->pluck('approvals_count', 'candidacy_id');

                $ranked = $eligible->values()->sort(function (Candidacy $a, Candidacy $b) use ($counts) {
                    $byCount = ($counts[$b->id] ?? 0) <=> ($counts[$a->id] ?? 0);
                    if ($byCount !== 0) {
                        return $byCount;
                    }
                    // Tie at the line: registration seniority (earlier
                    // validated_at), then id — deterministic. Citation
                    // 'Art. II §2 · as implemented'.
                    $bySeniority = ($a->validated_at?->getTimestamp() ?? PHP_INT_MAX) <=> ($b->validated_at?->getTimestamp() ?? PHP_INT_MAX);

                    return $bySeniority !== 0 ? $bySeniority : strcmp($a->id, $b->id);
                })->values();

                $finalists = $ranked->take($race->finalist_count);
                $rest      = $ranked->slice($race->finalist_count);

                $tieAtLine = $finalists->isNotEmpty() && $rest->isNotEmpty()
                    && ($counts[$finalists->last()->id] ?? 0) === ($counts[$rest->first()->id] ?? 0);

                // Bulk the status flip: one UPDATE a side instead of a save() a
                // candidacy (the seat.advance N+1). Same rows, same statuses; the
                // in-memory models are synced too for any later read.
                $now = now();
                $finalistIds = $finalists->pluck('id')->all();
                $restIds = $rest->pluck('id')->all();

                if ($finalistIds !== []) {
                    Candidacy::query()->whereIn('id', $finalistIds)
                        ->update(['status' => Candidacy::STATUS_FINALIST, 'updated_at' => $now]);
                    $finalists->each(fn (Candidacy $c) => $c->setAttribute('status', Candidacy::STATUS_FINALIST)->syncOriginal());
                }
                if ($restIds !== []) {
                    Candidacy::query()->whereIn('id', $restIds)
                        ->update(['status' => Candidacy::STATUS_NON_FINALIST, 'updated_at' => $now]);
                    $rest->each(fn (Candidacy $c) => $c->setAttribute('status', Candidacy::STATUS_NON_FINALIST)->syncOriginal());
                }

                $this->audit->append(
                    module: 'elections',
                    event: 'race.finalists_locked',
                    payload: array_filter([
                        'race_id'        => $race->id,
                        'election_id'    => $fresh->id,
                        'finalist_count' => $race->finalist_count,
                        'finalists'      => $finalists->pluck('id')->all(),
                        'non_finalists'  => $rest->pluck('id')->values()->all(),
                        'tie_break'      => $tieAtLine ? [
                            'stage'    => 'registration_seniority',
                            'citation' => 'Art. II §2 · as implemented',
                            'flag'     => 'pending_operator_ratification',
                        ] : null,
                    ], fn ($v) => $v !== null),
                    ref: 'CLK-21',
                    jurisdictionId: $fresh->jurisdiction_id,
                );
            }

            return $this->transition($fresh, Election::STATUS_FINALIST_CUTOFF);
        });
    }

    /** finalist_cutoff → ranked_open (F-IND-007 ballots commit from here). */
    public function openRanked(Election $election): Election
    {
        if ($election->status !== Election::STATUS_FINALIST_CUTOFF) {
            return $election; // idempotent for timer re-fires
        }

        return $this->transition($election, Election::STATUS_RANKED_OPEN);
    }

    /** ranked_open → voting_closed (tabulation is dispatched by the caller — WI-B5). */
    public function closeRanked(Election $election): Election
    {
        if ($election->status !== Election::STATUS_RANKED_OPEN) {
            return $election; // idempotent for timer re-fires
        }

        return $this->transition($election, Election::STATUS_VOTING_CLOSED);
    }

    /** voting_closed → tabulating (TabulateElectionJob, WI-B5). */
    public function markTabulating(Election $election): Election
    {
        return $this->transition($election, Election::STATUS_TABULATING);
    }

    /**
     * tabulating|audit_rerun → certified (F-ELB-004, WI-B5). The
     * certification side-effect block (winners → members → terms →
     * legislature active → CLK-01/CLK-10 arming → successor approval
     * phase) lives in the handler; this is the status authority only.
     */
    public function markCertified(Election $election, array $context = []): Election
    {
        return $this->transition($election, Election::STATUS_CERTIFIED, $context, [
            'certified_at' => now(),
        ]);
    }

    /** certified → audit_rerun (F-ELB-006). */
    public function markAuditRerun(Election $election, array $context = []): Election
    {
        return $this->transition($election, Election::STATUS_AUDIT_RERUN, $context);
    }

    /** certified|audit_rerun → final. */
    public function markFinal(Election $election, array $context = []): Election
    {
        return $this->transition($election, Election::STATUS_FINAL, $context);
    }

    /** Pre-ranked-window cancellation (never available once ballots exist). */
    public function cancel(Election $election, string $reason): Election
    {
        return $this->transition($election, Election::STATUS_CANCELLED, ['reason' => $reason]);
    }

    // =========================================================================
    // Clock arming
    // =========================================================================

    /**
     * Arm the election-subject phase timers (§B.1 table):
     *   CLK-18 @ finalist_cutoff_at  (step finalist_cutoff → FinalistCutoffJob)
     *   CLK-01 @ ranked_opens_at     (step ranked_open  → AdvanceElectionPhaseJob)
     *   CLK-01 @ ranked_closes_at    (step ranked_close → AdvanceElectionPhaseJob)
     * Previously armed phase timers for this election are cancelled first
     * (date refinement re-arms; every arm/cancel is chain-audited by
     * ClockService).
     */
    public function armPhaseTimers(Election $election): void
    {
        $armed = ClockTimer::query()
            ->armed()
            ->where('subject_type', 'election')
            ->where('subject_id', $election->id)
            ->get()
            ->filter(fn (ClockTimer $t) => in_array($t->payload['step'] ?? null, self::PHASE_TIMER_STEPS, true));

        foreach ($armed as $stale) {
            $this->clocks->cancel($stale, 'phase dates re-confirmed');
        }

        if ($election->finalist_cutoff_at !== null) {
            $this->clocks->arm(
                'CLK-18',
                $election->jurisdiction_id,
                'election',
                $election->id,
                $election->finalist_cutoff_at,
                ['step' => 'finalist_cutoff'],
            );
        }

        if ($election->ranked_opens_at !== null) {
            $this->clocks->arm(
                'CLK-01',
                $election->jurisdiction_id,
                'election',
                $election->id,
                $election->ranked_opens_at,
                ['step' => 'ranked_open'],
            );
        }

        if ($election->ranked_closes_at !== null) {
            $this->clocks->arm(
                'CLK-01',
                $election->jurisdiction_id,
                'election',
                $election->id,
                $election->ranked_closes_at,
                ['step' => 'ranked_close'],
            );
        }
        // F-ELB-001 calls this delegate directly, including date refinements.
        if ($election->kind === Election::KIND_GENERAL) $this->syncGeneralCompanions($election);
    }

    /**
     * Arm the next general-election cycle (called inside the F-ELB-004
     * certification transaction, WI-B5). fires_at = certified_at +
     * election_interval_months − (ranked_window_days + gap + cutoff lead),
     * so the NEXT certification lands at lockstep expiry (§B.1). All
     * values resolve per jurisdiction at arm time; there is NO API to move
     * this timer afterwards (the hardened no-skip guarantee).
     */
    public function armNextGeneralElection(Legislature $legislature, CarbonInterface $certifiedAt): ClockTimer
    {
        $jid = $legislature->jurisdiction_id;

        $intervalMonths = $this->settings->resolveInt($jid, 'election_interval_months', 60);
        $leadDays       = $this->rankedWindowDays($jid) + self::RANKED_GAP_DAYS + $this->approvalMinDays($jid);

        $firesAt = Carbon::instance($certifiedAt)->addMonths($intervalMonths)->subDays($leadDays);

        return $this->clocks->arm(
            'CLK-01',
            $jid,
            'legislature',
            $legislature->id,
            $firesAt,
            [
                'step'   => 'schedule_general',
                // C-B2 derivation anchor (PHASE_C_DESIGN_votes_laws §C.5):
                // a later election_interval_months setting bill re-derives
                // fires_at = anchor_at + months − lead_days through
                // ClockService::rederiveForSetting. lead_days is frozen
                // here so re-derivation moves ONLY the interval part.
                'derive' => [
                    'anchor_at' => Carbon::instance($certifiedAt)->toIso8601String(),
                    'unit'      => 'months',
                    'lead_days' => $leadDays,
                ],
            ],
        );
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /**
     * The one place election status changes. Row-locked, adjacency-checked
     * against TRANSITIONS, race statuses mirrored for the pre-tabulation
     * phases, audited in the same transaction.
     */
    private function transition(Election $election, string $to, array $context = [], array $attributes = []): Election
    {
        $apply = function () use ($election, $to, $context, $attributes): Election {
            $fresh = Election::query()->whereKey($election->id)->lockForUpdate()->firstOrFail();
            $from  = $fresh->status;

            if ($from === $to) {
                return $fresh; // idempotent
            }

            if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw new ConstitutionalViolation(
                    __('Illegal election phase move :from → :to (ESM-03).', ['from' => $from, 'to' => $to]),
                    'Art. II §2 · CGA open-ballot spec'
                );
            }

            $fresh->forceFill($attributes + ['status' => $to])->save();

            if (in_array($to, self::MIRRORED_RACE_STATUSES, true)) {
                ElectionRace::query()
                    ->where('election_id', $fresh->id)
                    ->whereIn('status', self::MIRRORED_RACE_STATUSES)
                    ->update(['status' => $to, 'updated_at' => now()]);
            }

            $this->audit->append(
                module: 'elections',
                event: 'phase.advanced',
                payload: array_merge([
                    'election_id' => $fresh->id,
                    'kind'        => $fresh->kind,
                    'from'        => $from,
                    'to'          => $to,
                ], $context),
                ref: 'ESM-03',
                jurisdictionId: $fresh->jurisdiction_id,
            );

            $election->setRawAttributes($fresh->getAttributes(), true);

            // Work row W-0918: a ballot window that opens reaches the residents who may vote, after the commit.
            if (in_array($to, [Election::STATUS_APPROVAL_OPEN, Election::STATUS_RANKED_OPEN], true)) {
                \App\Services\Notifier\CivicSignals::after('ballotOpened', (string) $fresh->id);
            }

            return $fresh;
        };

        return DB::transactionLevel() > 0 ? $apply() : DB::transaction($apply);
    }

    /**
     * Set/confirm the CLK-18 window + schedule on the election row.
     * Defaults come from defaultDates(); explicit overrides (the
     * F-ELB-001 refine-within-bounds path) must keep strict ordering, and
     * the approval_min_days floor always binds.
     */
    private function applySchedule(Election $election, array $dates): void
    {
        $jid         = $election->jurisdiction_id;

        $opens = $this->asTime($dates['approval_opens_at'] ?? null)
            ?? $election->approval_opens_at
            ?? now();

        $defaults = $this->defaultDates($jid, $opens);

        $cutoff = $this->asTime($dates['finalist_cutoff_at'] ?? null)
            ?? $election->finalist_cutoff_at
            ?? $defaults['finalist_cutoff_at'];
        $rOpen = $this->asTime($dates['ranked_opens_at'] ?? null)
            ?? $election->ranked_opens_at
            ?? $defaults['ranked_opens_at'];
        $rClose = $this->asTime($dates['ranked_closes_at'] ?? null)
            ?? $election->ranked_closes_at
            ?? $defaults['ranked_closes_at'];

        $approvalMinDays = $this->approvalMinDays($jid);

        if ($cutoff->lt($opens->copy()->addDays($approvalMinDays))) {
            throw new ConstitutionalViolation(
                __('Finalist cutoff must fall at least :approvalMinDays days after the approval phase opens.', ['approvalMinDays' => $approvalMinDays]),
                'Art. II §2 · CGA open-ballot spec'
            );
        }

        if (! ($opens->lt($cutoff) && $cutoff->lt($rOpen) && $rOpen->lt($rClose))) {
            throw new ConstitutionalViolation(
                __('Election schedule must be strictly ordered: approval opens < finalist cutoff < ranked opens < ranked closes.'),
                'Art. II §2 · CGA open-ballot spec'
            );
        }

        $election->forceFill([
            'approval_opens_at'  => $opens,
            'finalist_cutoff_at' => $cutoff,
            'ranked_opens_at'    => $rOpen,
            'ranked_closes_at'   => $rClose,
        ])->save();
    }

    /**
     * The default CLK-18 window + schedule for a jurisdiction: cutoff =
     * max(opens, now) + approval_min_days, ranked window opens after a
     * one-day gap and runs ranked_window_days.
     *
     * @return array{approval_opens_at: Carbon, finalist_cutoff_at: Carbon, ranked_opens_at: Carbon, ranked_closes_at: Carbon}
     */
    public function defaultDates(string $jurisdictionId, ?CarbonInterface $opensAt = null): array
    {
        $opens  = $opensAt !== null ? Carbon::instance($opensAt) : now();
        $base   = $opens->isFuture() ? $opens->copy() : now();
        $cutoff = $base->copy()->addDays($this->approvalMinDays($jurisdictionId));
        $rOpen  = $cutoff->copy()->addDays(self::RANKED_GAP_DAYS);
        $rClose = $rOpen->copy()->addDays($this->rankedWindowDays($jurisdictionId));

        return [
            'approval_opens_at'  => $opens,
            'finalist_cutoff_at' => $cutoff,
            'ranked_opens_at'    => $rOpen,
            'ranked_closes_at'   => $rClose,
        ];
    }

    /** Record the §B.4 blocked posture: rejected=true chain entry, row stays `scheduled`. */
    private function recordBlocked(Election $election, Legislature $legislature, array $plan): void
    {
        $reasons = collect($plan['kinds'])
            ->filter(fn ($spec) => $spec['mode'] === 'blocked')
            ->map(fn ($spec, $kind) => [
                'seat_kind' => $kind,
                'reason'    => $spec['reason'],
                'citation'  => $spec['citation'],
            ])
            ->values()
            ->all();

        $this->audit->append(
            module: 'elections',
            event: 'election.blocked_pending_subdivision',
            payload: [
                'election_id'    => $election->id,
                'legislature_id' => $legislature->id,
                'type_a_seats'   => (int) $legislature->type_a_seats,
                'type_b_seats'   => (int) $legislature->type_b_seats,
                'blocked'        => $reasons,
                // Kinds that COULD be generated, recorded for the re-plan.
                'generable'      => collect($plan['kinds'])
                    ->filter(fn ($spec) => $spec['mode'] !== 'blocked')
                    ->map(fn ($spec, $kind) => ['seat_kind' => $kind, 'mode' => $spec['mode']])
                    ->values()
                    ->all(),
            ],
            ref: 'ESM-03',
            jurisdictionId: $legislature->jurisdiction_id,
            rejected: true,
            blockedReason: 'Subdivision required before this chamber can be elected (Art. II §8).',
        );
    }

    private function vacatedSeat(Vacancy $vacancy): array
    {
        $member = null;
        $race   = null;

        if ($vacancy->seat_type === 'legislature_members') {
            $member = LegislatureMember::query()->find($vacancy->seat_id);
            if ($member?->elected_in_race_id !== null) {
                $race = ElectionRace::query()->find($member->elected_in_race_id);
            }
        } elseif ($vacancy->seat_type === 'election_races' && $vacancy->unfilled_seat_no !== null) {
            $race = ElectionRace::query()->findOrFail($vacancy->seat_id);
            if ((string) $race->election->legislature_id !== (string) $vacancy->legislature_id
                || $race->election->status !== Election::STATUS_CERTIFIED) {
                throw new \RuntimeException(__('Unfilled vacancy must belong to a certified election of this chamber.'));
            }
        }

        return [$member, $race];
    }

    private function votingMethodSnapshot(string $jurisdictionId): string
    {
        $method = $this->settings->resolve($jurisdictionId, 'voting_method');

        return is_string($method) && $method !== '' ? $method : 'stv_droop';
    }

    private function activeBoardId(string $jurisdictionId): ?string
    {
        return ElectionBoard::query()
            ->where('jurisdiction_id', $jurisdictionId)
            ->active()
            ->value('id');
    }

    private function finalistMultiplier(string $jurisdictionId): int
    {
        return max(1, $this->settings->resolveInt($jurisdictionId, 'finalist_multiplier', 3));
    }

    private function approvalMinDays(string $jurisdictionId): int
    {
        return max(1, $this->settings->resolveInt($jurisdictionId, 'approval_min_days', 30));
    }

    private function rankedWindowDays(string $jurisdictionId): int
    {
        return max(1, $this->settings->resolveInt($jurisdictionId, 'ranked_window_days', 14));
    }

    private function asTime(mixed $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        return Carbon::parse($value);
    }
}
