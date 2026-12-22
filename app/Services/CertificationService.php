<?php

namespace App\Services;

use App\Jobs\Elections\RunCountbackJob;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\CertificationPipeline;
use App\Jobs\Elections\TabulateElectionJob;
use App\Models\Candidacy;
use App\Models\ChamberVote;
use App\Models\ClockTimer;
use App\Models\Committee;
use App\Models\CommitteeSeat;
use App\Models\Election;
use App\Models\ElectionAudit;
use App\Models\ElectionCertification;
use App\Models\ElectionRace;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\RaceResult;
use App\Models\Tabulation;
use App\Models\Term;
use App\Models\Vacancy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WI-B5 — the certification → seating pipeline (design §B.2.5, counting
 * design §D "Certification"). Bound to CertificationPipeline in
 * ConstitutionProvider; the F-ELB-004 handler calls certify() INSIDE the
 * engine transaction after it has validated (every race counted, record
 * hashes sealed, board provenance, idempotency) and flipped ESM-03 to
 * `certified` — this class is the side-effect block only. Its writes ride
 * the handler's single F-ELB-004 chain entry via the returned payload
 * (winners, terms, successor); the clock arms and the successor's phase
 * moves append their own entries through their owning services.
 *
 * GENERAL election certification:
 *   - chamber turnover: prior current members → 'term_ended', their
 *     active lockstep terms → 'completed' (a general election re-elects
 *     the whole chamber; lockstep terms END at certification of the
 *     successor count — CLK-10, never extended);
 *   - winners → legislature_members (status 'elected'; the Phase C oath
 *     flips to 'seated'), seat_type from race seat_kind, district linkage,
 *     vote_share_norm copied from race_results;
 *   - one `terms` row per winner: lockstepWindow() — starts_on =
 *     certification date, ends_on = starts + election_interval_months
 *     (per-jurisdiction resolved at certification);
 *   - legislature forming → active, term_starts_on/term_ends_on set,
 *     term_number advances on re-election cycles;
 *   - CLK-10 armed per term (fires_at NULL — the derived lockstep FLAG:
 *     observable by term-sync screens and audit:verify; the no-API
 *     guarantee is what enforces it, pinned by TermLockstepTest);
 *   - CLK-01 re-armed for the next cycle (fires_at = certified_at +
 *     interval − approval/ranked lead, via ElectionLifecycleService) —
 *     the ONLY place this timer is ever (re)armed;
 *   - election N+1 created with its approval phase open (openSuccessor —
 *     the cycle loop closes; no dead period).
 *
 * SPECIAL election certification: seats exactly the vacancy — the term
 * INHERITS THE ORIGINAL EXPIRY (inheritedWindow(), CLK-10: never a fresh
 * term), the vacated seat_no is reused, the vacancy flips to 'filled',
 * the CLK-04 backstop is cancelled. No turnover, no successor, no
 * legislature term change.
 *
 * COUNTBACK certification (certifyCountback, called by VacancyService —
 * the F-ELB-004 "countback variant" of design §C, recorded with that ref;
 * it does not pass through the form handler because the original election
 * is already certified): same inherited-expiry seating for the first
 * eligible countback replacement.
 */
class CertificationService implements CertificationPipeline
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly ClockService $clocks,
        private readonly SettingsResolver $settings,
        private readonly ElectionLifecycleService $lifecycle,
        private readonly RoleService $roles,
    ) {
    }

    // =========================================================================
    // Pure lockstep math (CLK-10) — pinned by tests/Constitutional/TermLockstepTest
    // =========================================================================

    /**
     * A fresh lockstep window: starts the day of certification, ends
     * exactly election_interval_months later (Art. II §2; CLK-01/CLK-10).
     *
     * @return array{starts_on: CarbonImmutable, ends_on: CarbonImmutable}
     */
    public static function lockstepWindow(CarbonInterface $certifiedAt, int $intervalMonths): array
    {
        $starts = CarbonImmutable::instance($certifiedAt)->startOfDay();

        return [
            'starts_on' => $starts,
            'ends_on'   => $starts->addMonthsNoOverflow($intervalMonths),
        ];
    }

    /**
     * An INHERITED lockstep window (countback / special-election
     * replacement): starts the day the replacement is certified, ends on
     * the ORIGINAL expiry — the identity is the constitutional pin
     * (Art. II §5; CLK-10): a replacement term may never outlive the term
     * it fills, and nothing may move the inherited date.
     *
     * @return array{starts_on: CarbonImmutable, ends_on: CarbonImmutable}
     */
    public static function inheritedWindow(CarbonInterface $certifiedAt, CarbonInterface $originalEndsOn): array
    {
        return [
            'starts_on' => CarbonImmutable::instance($certifiedAt)->startOfDay(),
            'ends_on'   => CarbonImmutable::instance($originalEndsOn)->startOfDay(),
        ];
    }

    // =========================================================================
    // CertificationPipeline
    // =========================================================================

    public function certify(Election $election, ElectionCertification $certification): array
    {
        // Phase D (PHASE_D_DESIGN_executive §B.2.6 — constitutional
        // review): executive elections seat EXECUTIVE members, not
        // chamber members. Same certified-tabulation discipline; the
        // FIRST elected term inherits the legislature's remaining
        // lockstep window (conversion never resets lockstep — CLK-10).
        if ($election->kind === Election::KIND_EXECUTIVE) {
            return $this->certifyExecutive($election, $certification);
        }

        // Phase E (PHASE_E_DESIGN_judiciary §B.5 — constitutional review):
        // judicial elections seat ELECTED JUDGES as judicial_seats. Same
        // certified-tabulation + inherited-lockstep discipline as the
        // executive path — judges are an STV group; their terms last the
        // SAME length as legislators (Art. IV §3), the FIRST elected term
        // inheriting the chamber's remaining lockstep window (CLK-10).
        if ($election->kind === Election::KIND_JUDICIAL) {
            return $this->certifyJudicial($election, $certification);
        }

        $legislature = $election->legislature;

        if ($legislature === null) {
            throw new ConstitutionalViolation(__('Certification cannot seat winners. The election has no legislature.'),
                'Art. II §2'
            );
        }

        $certifiedAt = $certification->certified_at !== null
            ? CarbonImmutable::parse($certification->certified_at)
            : CarbonImmutable::now('UTC');

        $isSpecial = $election->kind === Election::KIND_SPECIAL;

        $vacancy      = null;
        $vacatedSeat  = null;

        if ($isSpecial) {
            $vacancy     = $election->vacancy_id !== null ? Vacancy::query()->find($election->vacancy_id) : null;
            $vacatedSeat = $vacancy?->seat_type === 'legislature_members' ? LegislatureMember::query()->find($vacancy->seat_id) : null;

            $originalEndsOn = $this->originalExpiry($vacatedSeat, $legislature);
            $window         = self::inheritedWindow($certifiedAt, $originalEndsOn);
        } else {
            $interval = $this->settings->resolveInt($legislature->jurisdiction_id, 'election_interval_months', 60);
            $window   = self::lockstepWindow($certifiedAt, $interval);

            $this->turnOverChamber($legislature);
        }

        $winners = [];
        $terms   = [];

        // Chamber-wide sequence for type_b seats: N per-clump / per-child type_b
        // races each restart RaceResult.seat_no at 1, and a type_b member carries
        // no district_id to disambiguate, so seat_no is re-sequenced across the
        // WHOLE type_b half or a vacancy/countback seat lookup is ambiguous. A
        // single interim-pooled type_b race still yields 1..N exactly as before.
        $typeBSeatNo = 0;
        $specs = [];

        foreach ($election->races()->get() as $race) {
            $tabulation = $this->certifiedTabulation($race);

            // Operator ruling 2026-12-20: the panel seat ended at the general election while
            // this special election held ballots. There is no seat, so nobody is seated.
            $results = $vacancy?->status === Vacancy::STATUS_SEAT_ENDED
                ? collect()
                : RaceResult::query()
                    ->where('tabulation_id', $tabulation->id)
                    ->whereNotNull('seat_no')
                    ->orderBy('seat_no')
                    ->get();

            $winnerIds = [];

            // FIRST PASS: resolve each winner (its seat_no, its candidacy) and
            // pre-generate its member+term ids, WITHOUT the per-winner member/
            // term/clock writes — those are bulked below (the seat.certify N+1).
            foreach ($results as $result) {
                $candidacy = Candidacy::query()->findOrFail($result->candidacy_id);

                // type_b seats are numbered chamber-wide (see $typeBSeatNo above);
                // a special election preserves the vacated seat's own number.
                $seatNo = $isSpecial
                    ? ($vacatedSeat?->seat_no ?? $vacancy?->replacement_seat_no ?? $result->seat_no)
                    : ($race->seat_kind === ElectionRace::SEAT_KIND_TYPE_B ? ++$typeBSeatNo : $result->seat_no);

                $specs[] = [
                    'race'       => $race,
                    'candidacy'  => $candidacy,
                    'seat_no'    => $seatNo,
                    'vote_share' => $result->vote_share_norm,
                    'member_id'  => (string) Str::uuid(),
                    'term_id'    => (string) Str::uuid(),
                ];
                $winnerIds[] = (string) $candidacy->id;
            }

            // The rest of the public record: standing candidacies of this
            // race that did not win are defeated (ESM-06 terminal). Unchanged —
            // one bulk UPDATE a race.
            Candidacy::query()
                ->where('race_id', $race->id)
                ->whereIn('status', [Candidacy::STATUS_FINALIST, Candidacy::STATUS_NON_FINALIST])
                ->whereNotIn('id', $winnerIds)
                ->update(['status' => Candidacy::STATUS_DEFEATED, 'updated_at' => now()]);
        }

        // SECOND PASS: seat every winner in bulk — members, terms, the elected
        // flip and the home-jurisdiction lookup all set-based, provably the
        // same rows seatWinner()/openTerm() write one at a time. The per-term
        // CLK-10 clock (a derived, deadline-less flag) stays per-winner.
        //
        // Operator ruling 2026-12-19 (rubric member-wins-second-seat): a sitting member who
        // wins a special election for another seat of the same legislature loses the first
        // seat here, at certification, before the new seat is written (one person holds one
        // current seat: legislature_members_one_current). The first seat ends through the
        // ONE vacancy path (VacancyService::declare) inside this same transaction, so the
        // first seat, the new seat and the new vacancy land together or not at all. The
        // certified races, counts and the ended term row (its ends_on) stay as they are.
        $firstSeatsEnded = $isSpecial ? $this->endFirstSeatsOfWinners($specs, $legislature) : [];

        [$winners, $terms] = $this->seatWinnersBulk($specs, $legislature, $election, $window);

        // The first seat is filled the way every vacancy is: countback first, then a special
        // election. The job starts after the certification is committed.
        foreach ($firstSeatsEnded as $ended) {
            RunCountbackJob::dispatch($ended['vacancy_id'])->afterCommit();
        }

        $nextElectionId = null;
        $referendums    = [];

        if ($isSpecial) {
            if ($vacancy?->status !== Vacancy::STATUS_SEAT_ENDED) {
                $this->resolveVacancy($vacancy, $winners);
            }

            // A whole-jurisdiction special may carry questions too (§D).
            $referendums = app(ReferendumService::class)->certifyForElection($election, null);
        } else {
            $this->advanceLegislatureTerm($legislature, $window);

            // CLK-02 (W-0187, Art. II §2): the 90-day meeting deadline starts
            // when the chamber is seated at certification, not only after its
            // first adjournment. Idempotent, a chamber already carrying an
            // armed CLK-02 is left untouched.
            app(\App\Services\SessionService::class)->armInitialMeetingClock($legislature, $certifiedAt);

            // CLK-01: cancel any leftover armed cycle timer, then arm the
            // next cycle — certification is the ONLY (re)arm point.
            foreach ($this->armedTimers('legislature', (string) $legislature->id, 'CLK-01') as $stale) {
                $this->clocks->cancel($stale, 'superseded by certification re-arm');
            }

            $this->lifecycle->armNextGeneralElection($legislature, $certifiedAt);

            // Work row W-0717: the term ended. The next district map (the census rule, or
            // the map a recorded act names) becomes the active map before the first
            // election of the new term draws its races.
            app(\App\Services\Legislature\NextDistrictMap::class)->applyAtTermBoundary($legislature);

            // Work row W-0712, operator ruling 2026-12-20: the place chose no panel seats. The
            // seats of its panel members end here, before the next election is opened.
            app(\App\Services\Legislature\PanelSeatsEnd::class)->atGeneralElection($legislature);

            // The loop closes: election N+1 with its approval phase open.
            $nextElectionId = (string) $this->lifecycle->openSuccessor($election)->id;

            // C-R1 (votes_laws §D): resolve this ballot's referendum
            // questions against the population peg — passed questions
            // enact with the CLK-19 shield anchored to the successor
            // general (the shield lapses when IT certifies)…
            $referendums = app(ReferendumService::class)->certifyForElection($election, $nextElectionId);

            // …and THIS certification is the lapse point for acts whose
            // shield election is the one now certified (general only).
            app(ReferendumService::class)->releaseShields($election);
        }

        // Winners derive R-09 from the member rows — flush so a long-lived
        // worker reflects the new facts immediately.
        $this->roles->flush();

        return [
            'winners'          => $winners,
            'terms'            => $terms,
            'term_window'      => [
                'starts_on' => $window['starts_on']->toDateString(),
                'ends_on'   => $window['ends_on']->toDateString(),
                'inherited' => $isSpecial,
            ],
            'legislature'      => [
                'id'          => (string) $legislature->id,
                'status'      => $legislature->refresh()->status,
                'term_number' => (int) $legislature->term_number,
            ],
            'next_election_id' => $nextElectionId,
            'vacancy_filled'   => $vacancy !== null ? (string) $vacancy->id : null,
            'first_seats_ended' => $firstSeatsEnded,
            'referendums'      => $referendums,
        ];
    }

    /**
     * The seats that winners of a special election already hold in this legislature end, each
     * with the reason LegislatureMember::REASON_WON_ANOTHER_SEAT, and each opens its vacancy
     * (operator ruling 2026-12-19, rubric member-wins-second-seat).
     *
     * @param  list<array{candidacy: Candidacy, member_id: string}>  $specs
     * @return list<array{user_id: string, ended_member_id: string, new_member_id: string, vacancy_id: string}>
     */
    private function endFirstSeatsOfWinners(array $specs, Legislature $legislature): array
    {
        $ended = [];

        foreach ($specs as $spec) {
            $held = LegislatureMember::query()
                ->where('legislature_id', $legislature->id)
                ->where('user_id', $spec['candidacy']->user_id)
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
                ->get();

            foreach ($held as $seat) {
                $opened = app(VacancyService::class)->declare(
                    $seat,
                    LegislatureMember::REASON_WON_ANOTHER_SEAT,
                    null,
                    'F-ELB-004',
                    false,
                );

                $ended[] = [
                    'user_id'         => (string) $seat->user_id,
                    'ended_member_id' => (string) $seat->id,
                    'new_member_id'   => $spec['member_id'],
                    'vacancy_id'      => (string) $opened->id,
                ];
            }
        }

        return $ended;
    }

    public function beginAuditRerun(ElectionAudit $audit): void
    {
        TabulateElectionJob::dispatch(
            (string) $audit->election_id,
            Tabulation::KIND_AUDIT_RERUN,
            $audit->race_id !== null ? (string) $audit->race_id : null,
            (string) $audit->id,
        );
    }

    // =========================================================================
    // Executive certification (Phase D — Art. III §2/§3; design §B.2.6)
    // =========================================================================

    /**
     * Seat an executive election's winners as executive_members:
     *
     *  - exec_committee races (PR-STV, untouched counting path): every
     *    seated result → role 'principal', selection 'elected_stv';
     *  - single races (RCV): the winner → 'principal'/'elected_rcv', then
     *    deriveAdvisors() seats ranks 1–4 as 'advisor'/'advisor_derivation'
     *    (underivable ranks stay vacant — the engine contract);
     *  - TERMS (lockstep, CLK-10): every member AND advisor gets a terms
     *    row office_kind 'executive_seat', term_class 'lockstep' — the
     *    FIRST election after conversion uses inheritedWindow ending on
     *    the legislature's CURRENT term_ends_on (term = remainder;
     *    conversion never resets lockstep);
     *  - the executive row evolves: conversion_voted → elected, type set
     *    from the race shape, delegated-era member rows close ('left').
     */
    private function certifyExecutive(Election $election, ElectionCertification $certification): array
    {
        $legislature = Legislature::query()->whereKey($election->legislature_id)->lockForUpdate()->first();
        $executive   = $election->executive()->lockForUpdate()->first();

        if ($legislature === null || $executive === null) {
            throw new ConstitutionalViolation(__('An executive election certifies against its legislature (lockstep anchor) and office.'),
                'Art. III §2'
            );
        }

        if ($legislature->term_ends_on === null) {
            throw new ConstitutionalViolation(__('No lockstep expiry exists to inherit. The chamber has no term schedule.'),
                'Art. III §3'
            );
        }

        $certifiedAt = $certification->certified_at !== null
            ? CarbonImmutable::parse($certification->certified_at)
            : CarbonImmutable::now('UTC');

        $window = $this->electedOfficeWindow($election, $legislature, $executive, $certifiedAt);
        $this->retirePreviousElectedOffice($election, $legislature, 'executive_members', 'executive_id', $executive->id);

        $winners = [];
        $terms   = [];
        $type    = $executive->type;

        foreach ($election->races()->get() as $race) {
            $tabulation = $this->certifiedTabulation($race);

            $isCommittee = $race->seat_kind === ElectionRace::SEAT_KIND_EXEC_COMMITTEE;
            $type        = $isCommittee ? 'committee' : 'individual';

            $results = RaceResult::query()
                ->where('tabulation_id', $tabulation->id)
                ->whereNotNull('seat_no')
                ->orderBy('seat_no')
                ->get();

            $winnerIds = [];

            foreach ($results as $result) {
                $candidacy = Candidacy::query()->findOrFail($result->candidacy_id);

                [$member, $term] = $this->seatExecutiveMember(
                    executive: $executive,
                    election: $election,
                    race: $race,
                    candidacy: $candidacy,
                    role: 'principal',
                    rank: 0,
                    selection: $isCommittee ? 'elected_stv' : 'elected_rcv',
                    window: $window,
                );

                $winnerIds[] = (string) $candidacy->id;

                $winners[] = [
                    'user_id'      => (string) $candidacy->user_id,
                    'candidacy_id' => (string) $candidacy->id,
                    'race_id'      => (string) $race->id,
                    'member_id'    => (string) $member->id,
                    'role'         => 'principal',
                    'rank'         => 0,
                ];

                $terms[] = [
                    'term_id'        => (string) $term->id,
                    'holder_user_id' => (string) $term->holder_user_id,
                    'starts_on'      => $term->starts_on->toDateString(),
                    'ends_on'        => $term->ends_on->toDateString(),
                    'term_class'     => $term->term_class,
                ];
            }

            // Individual model: ranks 1–4 advisors by sequential exclusion
            // (deriveAdvisors — Art. III §3; underivable ranks stay vacant).
            if (! $isCommittee) {
                $advisorRuns = app(VoteCountingService::class)->deriveAdvisors(
                    app(TabulationRecorder::class)->countInput($race)
                );

                foreach ([1, 2, 3, 4] as $rank) {
                    $candidacyId = $advisorRuns[$rank]?->elected[0]['candidacy_id'] ?? null;

                    if ($candidacyId === null) {
                        continue; // vacant rank — the engine contract
                    }

                    $candidacy = Candidacy::query()->find($candidacyId);

                    if ($candidacy === null) {
                        continue;
                    }

                    [$member, $term] = $this->seatExecutiveMember(
                        executive: $executive,
                        election: $election,
                        race: $race,
                        candidacy: $candidacy,
                        role: 'advisor',
                        rank: $rank,
                        selection: 'advisor_derivation',
                        window: $window,
                    );

                    $winnerIds[] = (string) $candidacy->id;

                    $winners[] = [
                        'user_id'      => (string) $candidacy->user_id,
                        'candidacy_id' => (string) $candidacy->id,
                        'race_id'      => (string) $race->id,
                        'member_id'    => (string) $member->id,
                        'role'         => 'advisor',
                        'rank'         => $rank,
                    ];

                    $terms[] = [
                        'term_id'        => (string) $term->id,
                        'holder_user_id' => (string) $term->holder_user_id,
                        'starts_on'      => $term->starts_on->toDateString(),
                        'ends_on'        => $term->ends_on->toDateString(),
                        'term_class'     => $term->term_class,
                    ];
                }
            }

            Candidacy::query()
                ->where('race_id', $race->id)
                ->whereIn('status', [Candidacy::STATUS_FINALIST, Candidacy::STATUS_NON_FINALIST])
                ->whereNotIn('id', $winnerIds)
                ->update(['status' => Candidacy::STATUS_DEFEATED, 'updated_at' => now()]);
        }

        // The delegated era closes; ESM-16 evolves the SAME row — I-EXC
        // dissolves into I-EEO.
        DB::table('executive_members')
            ->where('executive_id', $executive->id)
            ->where('selection', 'delegated_proportional')
            ->where('status', 'seated')
            ->update(['status' => 'left', 'left_at' => now()->toDateString(), 'updated_at' => now()]);

        $executive->forceFill([
            'status'         => 'elected',
            'type'           => $type,
            'converted_at'   => $executive->converted_at ?? now(),
            'term_number'    => ((int) $executive->term_number) + ($executive->converted_at !== null ? 1 : 0),
            'term_starts_on' => $window['starts_on']->toDateString(),
            'term_ends_on'   => $window['ends_on']->toDateString(),
        ])->save();

        // W-0686: an alteration that passed while an election of the old
        // shape was pending waits for that election to end. It ends here, so
        // the waiting alteration schedules its own election now.
        app(\App\Services\Executive\ExecutiveAlterationService::class)->onOfficeElectionEnded($executive, $legislature, $election);

        $this->syncUpcomingOfficeCycle($legislature);
        $this->roles->flush();

        return [
            'winners'     => $winners,
            'terms'       => $terms,
            'term_window' => [
                'starts_on' => $window['starts_on']->toDateString(),
                'ends_on'   => $window['ends_on']->toDateString(),
                'inherited' => $election->general_cycle_election_id === null,
            ],
            'executive'   => [
                'id'     => (string) $executive->id,
                'status' => $executive->refresh()->status,
                'type'   => $executive->type,
            ],
            'next_election_id' => null,
            'vacancy_filled'   => null,
            'referendums'      => [],
        ];
    }

    /**
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable}  $window
     * @return array{0: \App\Models\ExecutiveMember, 1: Term}
     */
    private function seatExecutiveMember(
        \App\Models\Executive $executive,
        Election $election,
        ElectionRace $race,
        Candidacy $candidacy,
        string $role,
        int $rank,
        string $selection,
        array $window,
    ): array {
        $member = \App\Models\ExecutiveMember::create([
            'id'                => (string) Str::uuid(),
            'executive_id'       => (string) $executive->id,
            'user_id'            => (string) $candidacy->user_id,
            'role'               => $role,
            'rank'               => $rank,
            'joined_at'          => $window['starts_on']->toDateString(),
            'elected_in_race_id' => (string) $race->id,
            'selection'          => $selection,
            'status'             => 'seated',
        ]);

        $term = Term::create([
            'office_kind'        => 'executive_seat',
            'office_type'        => 'executive_members',
            'office_id'          => (string) $member->id,
            'holder_user_id'     => (string) $candidacy->user_id,
            'jurisdiction_id'    => (string) $election->jurisdiction_id,
            'legislature_id'     => (string) $election->legislature_id,
            'term_class'         => Term::CLASS_LOCKSTEP,
            'starts_on'          => $window['starts_on']->toDateString(),
            'ends_on'            => $window['ends_on']->toDateString(),
            'source_election_id' => (string) $election->id,
            'status'             => Term::STATUS_ACTIVE,
        ]);

        $member->forceFill(['term_id' => (string) $term->id])->save();
        $candidacy->forceFill(['status' => Candidacy::STATUS_ELECTED])->save();

        // CLK-10 flag — same derived-lockstep observability as chamber seats.
        $this->clocks->arm(
            'CLK-10',
            (string) $election->jurisdiction_id,
            'term',
            (string) $term->id,
            null,
            ['step' => 'lockstep', 'ends_on' => $window['ends_on']->toDateString()],
        );

        return [$member, $term];
    }

    // =========================================================================
    // Judicial certification (Phase E — Art. IV §3/§4; design §B.5)
    // =========================================================================

    /**
     * Seat a judicial election's STV winners as judicial_seats
     * (seat_class 'elected'):
     *
     *  - ONE judicial_group race (PR-STV/Droop, the UNTOUCHED counting
     *    path): every seated result → a judicial_seats row, holder set,
     *    status 'seated', provenance via elected_in_race_id;
     *  - TERMS (lockstep, CLK-10): every elected judge gets a terms row
     *    office_kind 'judicial_seat', term_class 'lockstep' — the FIRST
     *    election after conversion uses inheritedWindow ending on the
     *    chartering legislature's CURRENT term_ends_on (term = remainder;
     *    conversion never resets lockstep, Art. IV §3);
     *  - the appointed-era judicial_seats rows close ('term_ended', their
     *    CLK-09 timers cancelled) — the appointed bench's civil terms
     *    complete; the judiciary row evolves conversion_voted → elected,
     *    type 'elected', converted_at set. I-JUD evolves on the SAME row
     *    (no second judiciary row — ESM-18 is one machine). There are NO
     *    advisors (judges are elected in a group, Art. IV §3).
     */
    private function certifyJudicial(Election $election, ElectionCertification $certification): array
    {
        $legislature = Legislature::query()->whereKey($election->legislature_id)->lockForUpdate()->first();
        $judiciary   = $election->judiciary_id !== null
            ? \App\Models\Judiciary::query()->whereKey((string) $election->judiciary_id)->lockForUpdate()->first()
            : null;

        if ($legislature === null || $judiciary === null) {
            throw new ConstitutionalViolation(__('A judicial election certifies against its legislature (lockstep anchor) and judiciary.'),
                'Art. IV §3'
            );
        }

        if ($legislature->term_ends_on === null) {
            throw new ConstitutionalViolation(__('No lockstep expiry exists to inherit. The chamber has no term schedule.'),
                'Art. IV §3'
            );
        }

        $certifiedAt = $certification->certified_at !== null
            ? CarbonImmutable::parse($certification->certified_at)
            : CarbonImmutable::now('UTC');

        // First election after conversion inherits the chamber's remaining
        // lockstep window (conversion never resets lockstep — CLK-10).
        $window = $this->electedOfficeWindow($election, $legislature, $judiciary, $certifiedAt);
        $this->retirePreviousElectedOffice($election, $legislature, 'judicial_seats', 'judiciary_id', $judiciary->id);

        $winners   = [];
        $terms     = [];
        $seatCount = 0;

        foreach ($election->races()->get() as $race) {
            $tabulation = $this->certifiedTabulation($race);

            $results = RaceResult::query()
                ->where('tabulation_id', $tabulation->id)
                ->whereNotNull('seat_no')
                ->orderBy('seat_no')
                ->get();

            $winnerIds = [];

            foreach ($results as $result) {
                $candidacy = Candidacy::query()->findOrFail($result->candidacy_id);

                [$seat, $term] = $this->seatJudicialMember(
                    judiciary: $judiciary,
                    election: $election,
                    race: $race,
                    candidacy: $candidacy,
                    seatNumber: ++$seatCount,
                    window: $window,
                );

                $winnerIds[] = (string) $candidacy->id;

                $winners[] = [
                    'user_id'      => (string) $candidacy->user_id,
                    'candidacy_id' => (string) $candidacy->id,
                    'race_id'      => (string) $race->id,
                    'seat_id'      => (string) $seat->id,
                    'seat_number'  => (int) $seat->seat_number,
                ];

                $terms[] = [
                    'term_id'        => (string) $term->id,
                    'holder_user_id' => (string) $term->holder_user_id,
                    'starts_on'      => $term->starts_on->toDateString(),
                    'ends_on'        => $term->ends_on->toDateString(),
                    'term_class'     => $term->term_class,
                ];
            }

            Candidacy::query()
                ->where('race_id', $race->id)
                ->whereIn('status', [Candidacy::STATUS_FINALIST, Candidacy::STATUS_NON_FINALIST])
                ->whereNotIn('id', $winnerIds)
                ->update(['status' => Candidacy::STATUS_DEFEATED, 'updated_at' => now()]);
        }

        // The appointed bench closes: each seated appointed seat → term_ended,
        // its civil-appointment term completes, CLK-09 timer cancelled (the
        // governor-removal term-cancellation mechanics).
        $this->closeAppointedBench($judiciary);

        // The judiciary EVOLVES the SAME row (ESM-18 — one machine).
        $judiciary->forceFill([
            'status'       => \App\Models\Judiciary::STATUS_ELECTED,
            'type'         => \App\Models\Judiciary::TYPE_ELECTED,
            'converted_at' => $judiciary->converted_at ?? now(),
            // Preserve the act's published seats even when some are unfilled.
            'judge_count'  => (int) $election->races()->sum('seats'),
        ])->save();

        $this->syncUpcomingOfficeCycle($legislature);
        $this->roles->flush();

        return [
            'winners'     => $winners,
            'terms'       => $terms,
            'term_window' => [
                'starts_on' => $window['starts_on']->toDateString(),
                'ends_on'   => $window['ends_on']->toDateString(),
                'inherited' => $election->general_cycle_election_id === null,
            ],
            'judiciary'   => [
                'id'     => (string) $judiciary->id,
                'status' => $judiciary->refresh()->status,
                'type'   => $judiciary->type,
            ],
            'next_election_id' => null,
            'vacancy_filled'   => null,
            'referendums'      => [],
        ];
    }

    /**
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable}  $window
     * @return array{0: \App\Models\JudicialSeat, 1: Term}
     */
    private function seatJudicialMember(
        \App\Models\Judiciary $judiciary,
        Election $election,
        ElectionRace $race,
        Candidacy $candidacy,
        int $seatNumber,
        array $window,
    ): array {
        $seat = \App\Models\JudicialSeat::create([
            'judiciary_id'       => (string) $judiciary->id,
            'user_id'            => (string) $candidacy->user_id,
            'seat_number'        => $seatNumber,
            'seat_class'         => \App\Models\JudicialSeat::CLASS_ELECTED,
            'elected_in_race_id' => (string) $race->id,
            'term_starts_on'     => $window['starts_on']->toDateString(),
            'term_ends_on'       => $window['ends_on']->toDateString(),
            'status'             => \App\Models\JudicialSeat::STATUS_SEATED,
        ]);

        $term = Term::create([
            'office_kind'        => 'judicial_seat',
            'office_type'        => 'judicial_seats',
            'office_id'          => (string) $seat->id,
            'holder_user_id'     => (string) $candidacy->user_id,
            'jurisdiction_id'    => (string) $election->jurisdiction_id,
            'legislature_id'     => (string) $election->legislature_id,
            'term_class'         => Term::CLASS_LOCKSTEP,
            'starts_on'          => $window['starts_on']->toDateString(),
            'ends_on'            => $window['ends_on']->toDateString(),
            'source_election_id' => (string) $election->id,
            'status'             => Term::STATUS_ACTIVE,
        ]);

        $seat->forceFill(['term_id' => (string) $term->id])->save();
        $candidacy->forceFill(['status' => Candidacy::STATUS_ELECTED])->save();

        // CLK-10 flag — same derived-lockstep observability as chamber seats.
        $this->clocks->arm(
            'CLK-10',
            (string) $election->jurisdiction_id,
            'term',
            (string) $term->id,
            null,
            ['step' => 'lockstep', 'ends_on' => $window['ends_on']->toDateString()],
        );

        return [$seat, $term];
    }

    /**
     * Close the appointed-era bench on conversion to elected: each seated
     * appointed seat → term_ended, its civil-appointment term completes, its
     * CLK-09 expiry timer cancelled (the BoardGovernorService removal
     * term-cancellation mechanics). The rows close, never delete.
     */
    private function closeAppointedBench(\App\Models\Judiciary $judiciary): void
    {
        $seats = \App\Models\JudicialSeat::query()
            ->where('judiciary_id', $judiciary->id)
            ->where('status', \App\Models\JudicialSeat::STATUS_SEATED)
            ->whereIn('seat_class', [
                \App\Models\JudicialSeat::CLASS_CONSTITUENT_NOMINATED,
                \App\Models\JudicialSeat::CLASS_COMMITTEE_NOMINATED,
            ])
            ->get();

        foreach ($seats as $seat) {
            if ($seat->term_id !== null) {
                $term = Term::query()->whereKey($seat->term_id)->first();

                if ($term !== null && $term->status === Term::STATUS_ACTIVE) {
                    $term->forceFill(['status' => Term::STATUS_COMPLETED])->save();

                    foreach ($this->armedTimers('term', (string) $term->id, 'CLK-09') as $timer) {
                        $this->clocks->cancel($timer, 'appointed judge term closed on conversion to elected court');
                    }
                }
            }

            $holder = $seat->user_id !== null ? (string) $seat->user_id : null;

            $seat->forceFill(['status' => \App\Models\JudicialSeat::STATUS_TERM_ENDED])->save();

            if ($holder !== null) {
                $this->roles->flushUser($holder);
            }
        }
    }

    /** Conversion keeps the remaining term; later contests fill their exact general cycle. */
    private function electedOfficeWindow(Election $election, Legislature $legislature, \Illuminate\Database\Eloquent\Model $office, CarbonImmutable $certifiedAt): array
    {
        if ((string) $office->jurisdiction_id !== (string) $election->jurisdiction_id
            || (string) $legislature->jurisdiction_id !== (string) $election->jurisdiction_id
            || (string) $office->source_legislature_id !== (string) $legislature->id
            || ! in_array($office->status, ['elected', 'conversion_voted'], true)) {
            throw new ConstitutionalViolation(__('The election does not match the current elected office and its creating legislature.'), 'CLK-10');
        }
        if ($election->general_cycle_election_id === null) {
            return self::inheritedWindow($certifiedAt, CarbonImmutable::parse($legislature->term_ends_on));
        }
        $general = Election::query()->whereKey($election->general_cycle_election_id)->first();
        if ($general === null || $general->kind !== Election::KIND_GENERAL
            || (string) $general->legislature_id !== (string) $legislature->id
            || (string) $general->jurisdiction_id !== (string) $election->jurisdiction_id
            || ! in_array($general->status, [Election::STATUS_CERTIFIED, Election::STATUS_FINAL], true)
            || $general->certified_at === null) {
            throw new ConstitutionalViolation(__('Certify the linked general election before its elected office contest.'), 'CLK-10');
        }
        // Immutable term rows are the historical source. Current settings must
        // never recalculate the expiry of a cycle already certified.
        $sourceTerms = Term::query()->where('source_election_id', $general->id)->where('legislature_id', $legislature->id)
            ->where('jurisdiction_id', $election->jurisdiction_id)->where('term_class', Term::CLASS_LOCKSTEP)
            ->where('office_kind', 'legislature_seat')->where('office_type', 'legislature_members');
        $original = (clone $sourceTerms)->orderBy('starts_on')->first(['starts_on', 'ends_on']);
        $expiries = (clone $sourceTerms)->selectRaw('DATE(ends_on) as ends_on')->distinct()->limit(2)->get();
        // A corrected-count replacement starts later but retains the original
        // expiry; its starts_on does not create another legislative cycle.
        if ($original === null || $original->starts_on === null || $original->ends_on === null || $expiries->count() !== 1
            || $legislature->term_starts_on === null || $legislature->term_ends_on === null
            || ! $original->starts_on->equalTo($legislature->term_starts_on)
            || ! $original->ends_on->equalTo($legislature->term_ends_on)
            || $certifiedAt->startOfDay()->lt($original->starts_on)
            || $certifiedAt->startOfDay()->gte($original->ends_on)) {
            throw new ConstitutionalViolation(__('The linked general election is not the legislature\'s current certified term. An older result cannot displace a later cycle.'), 'CLK-10');
        }

        return ['starts_on' => CarbonImmutable::instance($original->starts_on), 'ends_on' => CarbonImmutable::instance($original->ends_on)];
    }

    /** Seat history closes only through its own lockstep term, never by holder alone. */
    private function retireElectedTermSeat(Term $term): void
    {
        if ($term->office_kind === 'executive_seat' && $term->office_type === 'executive_members') {
            \App\Models\ExecutiveMember::query()->whereKey($term->office_id)->where('term_id', $term->id)
                ->where('user_id', $term->holder_user_id)->where('status', 'seated')
                ->whereIn('selection', ['elected_stv', 'elected_rcv', 'advisor_derivation', 'succession'])
                ->whereIn('executive_id', \App\Models\Executive::query()->select('id')->where('source_legislature_id', $term->legislature_id)
                    ->where('jurisdiction_id', $term->jurisdiction_id))
                ->update(['status' => 'term_ended', 'left_at' => now()->toDateString(), 'updated_at' => now()]);
        } elseif ($term->office_kind === 'judicial_seat' && $term->office_type === 'judicial_seats') {
            \App\Models\JudicialSeat::query()->whereKey($term->office_id)->where('term_id', $term->id)
                ->where('user_id', $term->holder_user_id)->where('status', 'seated')->where('seat_class', 'elected')
                ->whereIn('judiciary_id', \App\Models\Judiciary::query()->select('id')->where('source_legislature_id', $term->legislature_id)
                    ->where('jurisdiction_id', $term->jurisdiction_id))
                ->update(['status' => 'term_ended', 'updated_at' => now()]);
        }
    }

    private function retirePreviousElectedOffice(Election $election, Legislature $legislature, string $table, string $ownerKey, string $ownerId): void
    {
        $terms = Term::query()->where('legislature_id', $legislature->id)->where('jurisdiction_id', $election->jurisdiction_id)
            ->where('term_class', Term::CLASS_LOCKSTEP)->where('office_type', $table)
            ->where('office_kind', $table === 'executive_members' ? 'executive_seat' : 'judicial_seat')
            ->whereIn('status', [Term::STATUS_ACTIVE, Term::STATUS_COMPLETED])
            ->where('source_election_id', '!=', $election->id)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from($table)->whereColumn($table.'.term_id', 'terms.id')
                ->whereColumn($table.'.id', 'terms.office_id')->whereColumn($table.'.user_id', 'terms.holder_user_id')
                ->where($ownerKey, $ownerId)->where('status', 'seated')->whereNull('deleted_at')
                ->when($table === 'executive_members', fn ($q) => $q->whereIn('selection', ['elected_stv', 'elected_rcv', 'advisor_derivation', 'succession']),
                    fn ($q) => $q->where('seat_class', 'elected')))
            ->lockForUpdate()->get();
        foreach ($terms as $term) {
            $this->retireElectedTermSeat($term);
            if ($term->status === Term::STATUS_ACTIVE) {
                $term->forceFill(['status' => Term::STATUS_COMPLETED])->save();
                foreach ($this->armedTimers('term', $term->id, 'CLK-10') as $flag) $this->clocks->cancel($flag, 'elected office succeeded');
            }
        }
    }

    private function syncUpcomingOfficeCycle(Legislature $legislature): void
    {
        $next = Election::query()->where('legislature_id', $legislature->id)->where('kind', Election::KIND_GENERAL)
            ->whereIn('status', [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN])->orderByDesc('created_at')->first();
        if ($next !== null) $this->lifecycle->syncGeneralCompanions($next);
    }

    // =========================================================================
    // Countback variant (Art. II §5 — called by VacancyService)
    // =========================================================================

    /**
     * Seat a countback replacement: identical seating mechanics with the
     * INHERITED window; the vacancy flips to filled and its CLK-04
     * backstop (if armed) is cancelled. Appends its own chain entry with
     * ref F-ELB-004 (the countback certification variant, design §C).
     */
    public function certifyCountback(Vacancy $vacancy, Tabulation $tabulation, Candidacy $winner): LegislatureMember
    {
        return DB::transaction(function () use ($vacancy, $tabulation, $winner): LegislatureMember {
            $race        = ElectionRace::query()->findOrFail($tabulation->race_id);
            $election    = Election::query()->findOrFail($race->election_id);
            $legislature = Legislature::query()->findOrFail($vacancy->legislature_id);
            $vacatedSeat = LegislatureMember::query()->find($vacancy->seat_id);

            $window = self::inheritedWindow(
                CarbonImmutable::now('UTC'),
                $this->originalExpiry($vacatedSeat, $legislature),
            );

            $result = RaceResult::query()
                ->where('tabulation_id', $tabulation->id)
                ->where('candidacy_id', $winner->id)
                ->first();

            $member = $this->seatWinner(
                legislature: $legislature,
                race: $race,
                election: $election,
                candidacy: $winner,
                seatNo: $vacatedSeat?->seat_no ?? $result?->seat_no,
                voteShareNorm: $result?->vote_share_norm,
                window: $window,
            );

            $term = $this->openTerm($member, $election, $window);

            $vacancy->forceFill([
                'status'            => Vacancy::STATUS_FILLED,
                'filled_by_user_id' => $winner->user_id,
                'filled_at'         => now(),
            ])->save();

            foreach ($this->armedTimers('vacancy', (string) $vacancy->id, 'CLK-04') as $backstop) {
                $this->clocks->cancel($backstop, 'vacancy filled by countback');
            }

            $this->roles->flush();

            $this->audit->append(
                module: 'elections',
                event: 'vacancy.filled_by_countback',
                payload: [
                    'vacancy_id'      => (string) $vacancy->id,
                    'member_id'       => (string) $member->id,
                    'user_id'         => (string) $winner->user_id,
                    'candidacy_id'    => (string) $winner->id,
                    'race_id'         => (string) $race->id,
                    'tabulation_id'   => (string) $tabulation->id,
                    'record_hash'     => $tabulation->record_hash,
                    'vote_share_norm' => $member->vote_share_norm,
                    'term'            => [
                        'term_id'   => (string) $term->id,
                        'starts_on' => $window['starts_on']->toDateString(),
                        'ends_on'   => $window['ends_on']->toDateString(),
                        'inherited' => true,
                    ],
                ],
                ref: 'F-ELB-004',
                jurisdictionId: $vacancy->jurisdiction_id,
            );

            return $member;
        });
    }

    // =========================================================================
    // Seating mechanics
    // =========================================================================

    /**
     * The certified record per race: latest COMPLETE tabulation with a
     * sealed hash — same selection the F-ELB-004 handler validated.
     */
    private function certifiedTabulation(ElectionRace $race): Tabulation
    {
        $tabulation = Tabulation::query()
            ->where('race_id', $race->id)
            ->where('status', Tabulation::STATUS_COMPLETE)
            ->whereNotNull('record_hash')
            ->orderByDesc('completed_at')
            ->first();

        if ($tabulation === null) {
            throw new ConstitutionalViolation(__('Race [:id] has no complete tabulation. Certification requires every race counted.', ['id' => $race->id]),
                'CGA Forms Catalog (F-ELB-004)'
            );
        }

        return $tabulation;
    }

    /**
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable}  $window
     */
    private function seatWinner(
        Legislature $legislature,
        ElectionRace $race,
        Election $election,
        Candidacy $candidacy,
        ?int $seatNo,
        mixed $voteShareNorm,
        array $window,
    ): LegislatureMember {
        $member = LegislatureMember::create([
            'legislature_id'       => $legislature->id,
            'user_id'              => $candidacy->user_id,
            'seat_type'            => $race->seat_kind === ElectionRace::SEAT_KIND_TYPE_B ? 'b' : 'a',
            'seat_no'              => $seatNo,
            'district_id'          => $race->district_id,
            'elected_in_race_id'   => $race->id,
            'election_id'          => $election->id,
            'vote_share_norm'      => $voteShareNorm,
            'status'               => LegislatureMember::STATUS_ELECTED,
            'seated_on'            => $window['starts_on']->toDateString(),
            'term_ends_on'         => $window['ends_on']->toDateString(),
            'home_jurisdiction_id' => $this->deepestAssociation((string) $candidacy->user_id),
        ]);

        $candidacy->forceFill(['status' => Candidacy::STATUS_ELECTED])->save();

        return $member;
    }

    /**
     * The CLK-10 substrate row + its lockstep flag timer. `ends_on` is
     * written exactly once, here, at creation — no update path exists
     * anywhere (TermLockstepTest pins the absence).
     *
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable}  $window
     */
    private function openTerm(LegislatureMember $member, Election $election, array $window): Term
    {
        $term = Term::create([
            'office_kind'        => 'legislature_seat',
            'office_type'        => 'legislature_members',
            'office_id'          => $member->id,
            'holder_user_id'     => $member->user_id,
            'jurisdiction_id'    => $election->jurisdiction_id,
            'legislature_id'     => $member->legislature_id,
            'term_class'         => Term::CLASS_LOCKSTEP,
            'starts_on'          => $window['starts_on']->toDateString(),
            'ends_on'            => $window['ends_on']->toDateString(),
            'source_election_id' => $election->id,
            'status'             => Term::STATUS_ACTIVE,
        ]);

        $member->forceFill(['term_id' => $term->id])->save();

        // CLK-10 flag (fires_at NULL — derived, never a deadline): makes
        // lockstep state observable to term-sync screens and audit:verify.
        $this->clocks->arm(
            'CLK-10',
            (string) $election->jurisdiction_id,
            'term',
            (string) $term->id,
            null,
            ['step' => 'lockstep', 'ends_on' => $window['ends_on']->toDateString()],
        );

        return $term;
    }

    /**
     * Seat a whole chamber's winners in bulk — the set-based equivalent of
     * calling seatWinner()+openTerm() a winner (2026-09-07, the seat.certify
     * N+1). Provably the same rows: one legislature_members row and one terms
     * row a winner (the member carrying its pre-generated term_id, so the
     * back-fill UPDATE is gone), each winner candidacy flipped to elected, and
     * the home_jurisdiction resolved by one grouped residency query instead of
     * a lookup a winner. The per-term CLK-10 flag — derived, deadline-less —
     * stays per-winner. Returns the same [$winners, $terms] arrays the caller
     * builds its record from.
     *
     * @param  list<array{race:ElectionRace,candidacy:Candidacy,seat_no:?int,vote_share:mixed,member_id:string,term_id:string}>  $specs
     * @param  array{starts_on: \Carbon\CarbonImmutable, ends_on: \Carbon\CarbonImmutable}  $window
     * @return array{0: list<array<string,mixed>>, 1: list<array<string,mixed>>}
     */
    private function seatWinnersBulk(array $specs, Legislature $legislature, Election $election, array $window): array
    {
        if ($specs === []) {
            return [[], []];
        }

        $home = $this->deepestAssociations(array_values(array_unique(
            array_map(static fn (array $s) => (string) $s['candidacy']->user_id, $specs)
        )));

        $now      = now();
        $startsOn = $window['starts_on']->toDateString();
        $endsOn   = $window['ends_on']->toDateString();

        $memberRows = [];
        $termRows   = [];
        $electedIds = [];
        $winners    = [];
        $terms      = [];

        foreach ($specs as $s) {
            $race = $s['race'];
            $c    = $s['candidacy'];
            $uid  = (string) $c->user_id;
            $mid  = $s['member_id'];
            $tid  = $s['term_id'];

            $memberRows[] = [
                'id'                   => $mid,
                'legislature_id'       => $legislature->id,
                'user_id'              => $c->user_id,
                'seat_type'            => $race->seat_kind === ElectionRace::SEAT_KIND_TYPE_B ? 'b' : 'a',
                'seat_no'              => $s['seat_no'],
                'district_id'          => $race->district_id,
                'elected_in_race_id'   => $race->id,
                'election_id'          => $election->id,
                'vote_share_norm'      => $s['vote_share'],
                'status'               => LegislatureMember::STATUS_ELECTED,
                'seated_on'            => $startsOn,
                'term_ends_on'         => $endsOn,
                'home_jurisdiction_id' => $home[$uid] ?? null,
                'term_id'              => $tid,
                'is_speaker'           => false,
                'created_at'           => $now,
                'updated_at'           => $now,
            ];

            $termRows[] = [
                'id'                 => $tid,
                'office_kind'        => 'legislature_seat',
                'office_type'        => 'legislature_members',
                'office_id'          => $mid,
                'holder_user_id'     => $c->user_id,
                'jurisdiction_id'    => $election->jurisdiction_id,
                'legislature_id'     => $legislature->id,
                'term_class'         => Term::CLASS_LOCKSTEP,
                'starts_on'          => $startsOn,
                'ends_on'            => $endsOn,
                'source_election_id' => $election->id,
                'status'             => Term::STATUS_ACTIVE,
                'created_at'         => $now,
                'updated_at'         => $now,
            ];

            $electedIds[] = (string) $c->id;

            $winners[] = [
                'user_id'         => $uid,
                'candidacy_id'    => (string) $c->id,
                'race_id'         => (string) $race->id,
                'seat_no'         => $s['seat_no'],
                'member_id'       => $mid,
                'vote_share_norm' => $s['vote_share'],
            ];
            $terms[] = [
                'term_id'        => $tid,
                'holder_user_id' => $uid,
                'starts_on'      => $startsOn,
                'ends_on'        => $endsOn,
                'term_class'     => Term::CLASS_LOCKSTEP,
            ];
        }

        // Terms FIRST: legislature_members.term_id has a FK to terms, so the
        // member rows (which carry their term_id) can only land once their term
        // exists. terms.office_id is polymorphic (no FK), so it may name a member
        // that is about to be inserted. This is the same end-state as the old
        // member-then-term-then-backfill order, without the back-fill UPDATE.
        foreach (array_chunk($termRows, 500) as $chunk) {
            DB::table('terms')->insert($chunk);
        }
        foreach (array_chunk($memberRows, 500) as $chunk) {
            DB::table('legislature_members')->insert($chunk);
        }
        foreach (array_chunk($electedIds, 500) as $chunk) {
            Candidacy::query()->whereIn('id', $chunk)
                ->update(['status' => Candidacy::STATUS_ELECTED, 'updated_at' => $now]);
        }

        // CLK-10 a term (the same call openTerm() makes) — a derived flag,
        // never a deadline, so it is a cheap per-winner arm, not a bulk write.
        foreach ($specs as $s) {
            $this->clocks->arm(
                'CLK-10',
                (string) $election->jurisdiction_id,
                'term',
                $s['term_id'],
                null,
                ['step' => 'lockstep', 'ends_on' => $endsOn],
            );
        }

        return [$winners, $terms];
    }

    /**
     * The deepest active residency jurisdiction for many users at once — the
     * bulk form of deepestAssociation() (smallest depth wins, NULLS LAST).
     *
     * @param  list<string>  $userIds
     * @return array<string, ?string>  user_id => jurisdiction_id
     */
    private function deepestAssociations(array $userIds): array
    {
        $out = [];

        foreach (array_chunk($userIds, 1000) as $chunk) {
            $rows = DB::table('residency_confirmations')
                ->select('user_id', 'jurisdiction_id')
                ->whereIn('user_id', $chunk)
                ->where('is_active', true)
                ->orderByRaw('user_id, depth ASC NULLS LAST')
                ->get();

            foreach ($rows as $r) {
                // First row a user wins — the rows are ordered depth ASC.
                if (! array_key_exists((string) $r->user_id, $out)) {
                    $out[(string) $r->user_id] = $r->jurisdiction_id;
                }
            }
        }

        return $out;
    }

    /**
     * General-election turnover: every current member's seat ends at the
     * certification of the successor count (lockstep — the term rows keep
     * their original ends_on as the historical record; only status moves).
     */
    private function turnOverChamber(Legislature $legislature): void
    {
        $outgoing = Term::query()
            ->where('legislature_id', $legislature->id)
            ->where('term_class', Term::CLASS_LOCKSTEP)
            ->where('status', Term::STATUS_ACTIVE)
            ->get();

        foreach ($outgoing as $term) {
            $this->retireElectedTermSeat($term);
            $term->forceFill(['status' => Term::STATUS_COMPLETED])->save();

            foreach ($this->armedTimers('term', (string) $term->id, 'CLK-10') as $flag) {
                $this->clocks->cancel($flag, 'term completed at successor certification');
            }
        }

        LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->update(['status' => LegislatureMember::STATUS_TERM_ENDED, 'updated_at' => now()]);

        // Committee placements and presiding offices belong to this chamber
        // term. Preserve their history, but let the incoming members organize
        // the retained committees through the normal assignment/ballot paths.
        CommitteeSeat::query()
            ->whereIn('committee_id', Committee::withTrashed()
                ->select('id')->where('legislature_id', $legislature->id))
            ->live()
            ->update([
                'status' => CommitteeSeat::STATUS_VACATED,
                'vacated_at' => now(),
                'vacated_reason' => 'chamber_turnover',
                'updated_at' => now(),
            ]);

        Committee::query()
            ->where('legislature_id', $legislature->id)
            ->live()
            ->update([
                'status' => Committee::STATUS_CREATED,
                'chair_member_id' => null,
                'alternate_member_id' => null,
                'updated_at' => now(),
            ]);

        $legislature->forceFill(['speaker_id' => null])->save();
        LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->where('is_speaker', true)
            ->update(['is_speaker' => false, 'updated_at' => now()]);

        // These open ballots snapshot the outgoing electorate. Keeping one
        // open blocks the incoming chamber's first speaker/chair election.
        // Closed decisions and their public casts remain historical records.
        ChamberVote::query()
            ->where('body_type', ChamberVote::BODY_LEGISLATURE)
            ->where('body_id', $legislature->id)
            ->whereIn('vote_type', ['speaker_elect', 'speaker_replace', 'committee_chair'])
            ->where('status', ChamberVote::STATUS_OPEN)
            ->update([
                'status' => ChamberVote::STATUS_VOID,
                'decided_at' => now(),
                'updated_at' => now(),
            ]);

        // Phase D (design §B.1.5): delegated executive members are ex
        // officio — their executive seat ends with their legislative one.
        app(\App\Services\Executive\ExecutiveFormationService::class)
            ->closeDelegatedMembersOnTurnover($legislature);
    }

    /**
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable}  $window
     */
    private function advanceLegislatureTerm(Legislature $legislature, array $window): void
    {
        $legislature->forceFill([
            'status'         => Legislature::STATUS_ACTIVE,
            'term_number'    => $legislature->term_starts_on !== null
                ? ((int) $legislature->term_number) + 1
                : (int) $legislature->term_number,
            'term_starts_on' => $window['starts_on']->toDateString(),
            'term_ends_on'   => $window['ends_on']->toDateString(),
        ])->save();

        // Phase K-1 (closeout): the instant a jurisdiction SEATS (STATUS_ACTIVE is the FLIP-ON-SEATEDNESS
        // fact — #halls opens, moderation flips to judicial), provision its civic structure. ASYNC
        // dispatch (never dispatchSync) so a slow/down Matrix homeserver can NEVER block certification —
        // the job is best-effort per the EvaluateSocialStructureJob try/catch posture; the daily sweep
        // in routes/console.php is the backstop.
        \App\Jobs\EvaluateSocialStructureJob::dispatch((string) $legislature->jurisdiction_id)->afterCommit();
    }

    private function resolveVacancy(?Vacancy $vacancy, array $winners): void
    {
        if ($vacancy === null) {
            return;
        }

        $vacancy->forceFill([
            'status'            => Vacancy::STATUS_FILLED,
            'filled_by_user_id' => $winners[0]['user_id'] ?? null,
            'filled_at'         => now(),
        ])->save();

        foreach ($this->armedTimers('vacancy', (string) $vacancy->id, 'CLK-04') as $backstop) {
            $this->clocks->cancel($backstop, 'vacancy filled by special election');
        }
    }

    /**
     * The original lockstep expiry a replacement inherits: the vacated
     * seat's own term row, else the legislature's term schedule.
     */
    private function originalExpiry(?LegislatureMember $vacatedSeat, Legislature $legislature): CarbonInterface
    {
        $fromTerm = $vacatedSeat?->term_id !== null
            ? Term::query()->whereKey($vacatedSeat->term_id)->value('ends_on')
            : null;

        $endsOn = $fromTerm ?? $vacatedSeat?->term_ends_on ?? $legislature->term_ends_on;

        if ($endsOn === null) {
            throw new ConstitutionalViolation(__('No lockstep expiry exists to inherit. The chamber has no term schedule.'),
                'Art. II §5'
            );
        }

        return CarbonImmutable::parse($endsOn);
    }

    /** The member's association at election time (deepest active confirmation). */
    private function deepestAssociation(string $userId): ?string
    {
        $row = DB::table('residency_confirmations')
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->orderByRaw('depth ASC NULLS LAST')
            ->first(['jurisdiction_id']);

        return $row?->jurisdiction_id;
    }

    /** @return list<ClockTimer> */
    private function armedTimers(string $subjectType, string $subjectId, string $clockId): array
    {
        return ClockTimer::query()
            ->armed()
            ->where('clock_id', $clockId)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->get()
            ->all();
    }
}
