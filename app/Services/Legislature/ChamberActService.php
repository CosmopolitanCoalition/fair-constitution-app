<?php

namespace App\Services\Legislature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\AdminOffice;
use App\Models\Appointment;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\ElectionBoard;
use App\Models\ElectionBoardMember;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\Term;
use App\Services\ChamberVoteService;
use App\Services\ClockService;
use App\Services\EnactmentService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use App\Support\CountedWords;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Chamber-ops act votes (chamber ops §D/§E): the proposal → chamber-vote →
 * adoption-effect loop for F-LEG-009/012/013/032/033, plus the
 * appointment-consent pipeline (election board seats, admin office staff)
 * riding the Phase B `appointments` table.
 *
 * The vote ENGINE owns lanes/thresholds/outcomes; this service owns what
 * an adopted act DOES. Proposals live in `chamber_vote_proposals` (the
 * institution row is created only on adoption — a failed vote leaves a
 * rejected proposal, never a half-born institution). Casts ride F-LEG-004;
 * the engine auto-closes at full participation and its votable-effect
 * dispatch routes back here (resolveProposalVote / resolveConsentVote) in
 * the SAME transaction as the closing cast.
 *
 * Vote-type keys (config/constitution/vote_types.php): committee_create
 * (supermajority) for F-LEG-009; procedural_motion (the "unstated votes =
 * ordinary majority of all serving" owner ruling) for F-LEG-013,
 * F-LEG-032/033 and appointment consents. F-LEG-012 is supermajority-class
 * per the chamber-ops design but the 33-row registry carries no dedicated
 * key — FLAGGED REGISTRY GAP: opened under committee_create (identical
 * threshold class) with the proposal kind distinguishing the act.
 */
class ChamberActService
{
    public function __construct(
        private readonly ChamberVoteService $votes,
        private readonly EnactmentService $enactments,
        private readonly PublicRecordService $records,
        private readonly CommitteeService $committees,
        private readonly ElectionBoardTransitionService $boardTransition,
        private readonly SettingsResolver $settings,
        private readonly ClockService $clocks,
        private readonly RoleService $roles,
    ) {}

    // =========================================================================
    // Proposals (filed by the F-LEG-012/013/032/033 handlers;
    // F-LEG-009 routes through CommitteeService::proposeCreation)
    // =========================================================================

    /**
     * F-LEG-012 — Election Board Creation Act (supermajority). Nominees
     * optional at filing; eligibility = active association in the
     * jurisdiction (Art. I — the only check; independence is a duty of
     * the office, not an eligibility test).
     *
     * @param  list<string>  $nominees  user ids
     */
    public function proposeElectionBoard(
        Legislature $legislature,
        LegislatureMember $proposer,
        string $jurisdictionId,
        array $nominees,
    ): array {
        if ($jurisdictionId !== (string) $legislature->jurisdiction_id) {
            throw new ConstitutionalViolation(
                __('A legislature constitutes the election board of ITS OWN jurisdiction.'),
                'CGA Forms Catalog (F-LEG-012)'
            );
        }

        foreach ($nominees as $userId) {
            $this->assertNomineeAssociation((string) $userId, $jurisdictionId, 'F-LEG-012');
        }

        $existingProper = ElectionBoard::query()
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('is_bootstrap', false)
            ->whereIn('status', [ElectionBoard::STATUS_FORMING, ElectionBoard::STATUS_ACTIVE])
            ->orderBy('created_at')
            ->first();

        if ($existingProper !== null && $existingProper->status === ElectionBoard::STATUS_ACTIVE) {
            throw new ConstitutionalViolation(
                __('This place already has an election board of its own that runs the elections.'),
                'WF-ELE-10'
            );
        }

        $nominees = array_values(array_unique(array_map('strval', $nominees)));
        $payload = ['jurisdiction_id' => $jurisdictionId, 'nominees' => $nominees];

        // Work row W-1072: a FORMING board exists (it opened at the population breakpoint, or an
        // earlier act made it). The act then names members of that board: no second board is made.
        if ($existingProper !== null) {
            if ($nominees === []) {
                throw new ConstitutionalViolation(
                    __('The election board of this place is forming. This act names its members: name one person or more.'),
                    'CGA Forms Catalog (F-LEG-012)'
                );
            }
            $taken = $this->boardPeople((string) $existingProper->id);
            foreach ($nominees as $userId) {
                if (in_array($userId, $taken, true)) {
                    throw new ConstitutionalViolation(
                        __('A person you named is already a member of this board or is already named for it.'),
                        'CGA Forms Catalog (F-LEG-012)'
                    );
                }
            }
            $open = ChamberVoteProposal::query()->where('legislature_id', $legislature->id)
                ->where('proposal_kind', ChamberVoteProposal::KIND_ELECTION_BOARD_CREATION)
                ->where('status', ChamberVoteProposal::STATUS_OPEN)->exists();
            if ($open) {
                throw new ConstitutionalViolation(
                    __('An act that names members of the election board is open for a vote. Decide it first.'),
                    'CGA Forms Catalog (F-LEG-012)'
                );
            }
            $payload['board_id'] = (string) $existingProper->id;
        }

        return $this->propose(
            $legislature,
            $proposer,
            ChamberVoteProposal::KIND_ELECTION_BOARD_CREATION,
            $payload,
            'committee_create', // supermajority class — registry gap, see class docblock
        );
    }

    /**
     * The people of a forming board: its seated members and the people named for it whose
     * consent vote is not decided.
     *
     * @return list<string>
     */
    public function boardPeople(string $boardId): array
    {
        $seated = DB::table('election_board_members')->where('election_board_id', $boardId)->where('status', 'seated')->pluck('user_id');
        $named = Appointment::query()->where('appointable_type', 'election_boards')->where('appointable_id', $boardId)
            ->whereIn('status', [Appointment::STATUS_NOMINATED, Appointment::STATUS_CONSENTED])->pluck('nominee_user_id');

        return $seated->merge($named)->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /**
     * F-LEG-013 — Administrative Office Creation Act (ordinary majority —
     * unstated threshold = majority of all serving). One live office per
     * legislature.
     *
     * @param  list<string>  $nominees  optional staff nominee user ids
     */
    public function proposeAdminOffice(Legislature $legislature, LegislatureMember $proposer, array $nominees = []): array
    {
        $existing = AdminOffice::query()
            ->where('legislature_id', $legislature->id)
            ->where('status', '!=', AdminOffice::STATUS_DISSOLVED)
            ->exists();

        if ($existing) {
            throw new ConstitutionalViolation(
                __('This legislature already has a live administrative office.'),
                'CGA Forms Catalog (F-LEG-013)'
            );
        }

        return $this->propose(
            $legislature,
            $proposer,
            ChamberVoteProposal::KIND_ADMIN_OFFICE_CREATION,
            ['nominees' => array_values(array_map('strval', $nominees))],
            'procedural_motion',
        );
    }

    /**
     * F-LEG-032/033 — Rules of Order / Ethics Code adoption (ordinary
     * majority; direct-adoption path — the act becomes a LAW via
     * EnactmentService::enactDirect on adoption; re-adoption appends a
     * version, never edits).
     */
    public function proposeDirectLaw(
        Legislature $legislature,
        LegislatureMember $proposer,
        string $kind,
        string $title,
        string $text,
    ): array {
        if (! in_array($kind, [ChamberVoteProposal::KIND_RULES_OF_ORDER, ChamberVoteProposal::KIND_ETHICS_CODE], true)) {
            throw new ConstitutionalViolation(__('Unknown direct-adoption law kind [:kind].', ['kind' => $kind]), 'CGA Forms Catalog');
        }

        if (trim($title) === '' || trim($text) === '') {
            throw new ConstitutionalViolation(
                __('Rules/Ethics adoption requires a non-empty title and text.'),
                'CGA Forms Catalog (F-LEG-032/033)'
            );
        }

        return $this->propose(
            $legislature,
            $proposer,
            $kind,
            ['title' => $title, 'text' => $text],
            'procedural_motion',
        );
    }

    /**
     * F-LEG-039 — Budget Enactment. A member moves a drafted budget to
     * enactment on the floor (procedural_motion, ordinary majority of all
     * serving — an appropriation is enacted by act). On adoption the budget's
     * lines become appropriations under the enacting act (BudgetService::enact).
     * The budget must belong to this chamber's jurisdiction and be in draft,
     * and the jurisdiction must have an executive to administer the money.
     */
    public function proposeBudgetEnactment(Legislature $legislature, LegislatureMember $proposer, string $budgetId): array
    {
        $budget = DB::table('budgets')->where('id', $budgetId)->whereNull('deleted_at')->first();

        if ($budget === null) {
            throw new ConstitutionalViolation(__('Unknown budget [:budgetId].', ['budgetId' => $budgetId]), 'CGA Forms Catalog (F-LEG-039)');
        }

        if ((string) $budget->jurisdiction_id !== (string) $legislature->jurisdiction_id) {
            throw new ConstitutionalViolation(__('A chamber enacts a budget of its own jurisdiction.'), 'Art. II §9 · as implemented');
        }

        if ($budget->status !== 'draft') {
            throw new ConstitutionalViolation(__('Only a drafted budget is moved to enactment.'), 'Art. II §9 · as implemented');
        }

        if ($this->jurisdictionExecutive((string) $legislature->jurisdiction_id) === null) {
            throw new ConstitutionalViolation(
                __('A budget needs an executive to administer its appropriations.'),
                'Art. II §9 · as implemented'
            );
        }

        // One open vote for one budget. A second vote on the same draft could adopt a budget that
        // the first vote already enacted.
        if (app(\App\Services\PublicFinance\BudgetDrafts::class)->inVote((string) $legislature->id, $budgetId)) {
            throw new ConstitutionalViolation(__('A vote on this budget is open now.'), 'Art. II §9 · as implemented');
        }

        return $this->propose(
            $legislature,
            $proposer,
            ChamberVoteProposal::KIND_BUDGET_ENACTMENT,
            ['budget_id' => $budgetId],
            'procedural_motion',
        );
    }

    /**
     * F-LEG-039 adoption effect: write the enacting act and turn the budget's
     * lines into appropriations under it. Called only from an adopted vote, so
     * enactDirect's adopted-vote guard holds. Returns the [result_type,
     * result_id] tuple the adoption dispatch records.
     *
     * @return array{0:string, 1:string}
     */
    public function enactBudgetFromProposal(Legislature $legislature, string $budgetId, ChamberVote $vote): array
    {
        $budget = DB::table('budgets')->where('id', $budgetId)->whereNull('deleted_at')->first();

        if ($budget === null) {
            throw new ConstitutionalViolation(__('Unknown budget [:budgetId].', ['budgetId' => $budgetId]), 'Art. II §9 · as implemented');
        }

        $executive = $this->jurisdictionExecutive((string) $legislature->jurisdiction_id);

        if ($executive === null) {
            throw new ConstitutionalViolation(
                __('A budget needs an executive to administer its appropriations.'),
                'Art. II §9 · as implemented'
            );
        }

        $law = $this->enactments->enactDirect(
            $legislature,
            'ordinary',
            'Appropriations act: '.(string) $budget->fiscal_label,
            'Enacts budget '.$budgetId.' ('.(string) $budget->fiscal_label.'). Each budget line stands as an appropriation administered by the executive.',
            $vote,
        );

        app(\App\Services\Economy\BudgetService::class)->enact($budgetId, $law, $executive);

        return ['budgets', $budgetId];
    }

    /** The jurisdiction's serving executive, or null when none stands. */
    private function jurisdictionExecutive(string $jurisdictionId): ?\App\Models\Executive
    {
        return \App\Models\Executive::query()
            ->where('jurisdiction_id', $jurisdictionId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', [\App\Models\Executive::STATUS_DISSOLVED, \App\Models\Executive::STATUS_REVERTED])
            ->orderBy('created_at')
            ->first();
    }

    /**
     * F-LEG-028 — Cultural Institution Recognition (Art. V §2, supermajority).
     * On adoption a POWERLESS row is recorded.
     */
    public function proposeCulturalInstitution(Legislature $legislature, LegislatureMember $proposer, string $name, ?string $description): array
    {
        return $this->propose(
            $legislature,
            $proposer,
            ChamberVoteProposal::KIND_CULTURAL_INSTITUTION,
            ['name' => $name, 'description' => $description],
            'cultural_institution',
        );
    }

    /**
     * F-LEG-029 — Union Formation/Join Vote (Art. V §7). The initiating chamber
     * supermajority OPENS the dual-meter ratification on adoption (applicant
     * referendum + constituent MJV). Supermajority class via the committee_create
     * registry-gap key (the F-LEG-012 precedent).
     *
     * @param  list<string>  $applicantIds
     * @param  list<string>  $constituentIds
     */
    public function proposeUnion(Legislature $legislature, LegislatureMember $proposer, string $kind, array $applicantIds, array $constituentIds, ?string $unionJurisdictionId): array
    {
        return $this->propose(
            $legislature,
            $proposer,
            ChamberVoteProposal::KIND_UNION,
            [
                'kind' => $kind,
                'applicant_ids' => array_values(array_map('strval', $applicantIds)),
                'constituent_ids' => array_values(array_map('strval', $constituentIds)),
                'union_jurisdiction_id' => $unionJurisdictionId,
            ],
            'committee_create',
        );
    }

    /**
     * F-LEG-030 — Disintermediation Vote (Art. V §8). The initiating chamber
     * supermajority OPENS the UNANIMITY constituent MJV on adoption.
     *
     * @param  list<string>  $constituentIds
     */
    public function proposeDisintermediation(Legislature $legislature, LegislatureMember $proposer, string $intermediaryId, string $encompassingId, array $constituentIds): array
    {
        return $this->propose(
            $legislature,
            $proposer,
            ChamberVoteProposal::KIND_DISINTERMEDIATION,
            [
                'intermediary_id' => $intermediaryId,
                'encompassing_id' => $encompassingId,
                'constituent_ids' => array_values(array_map('strval', $constituentIds)),
            ],
            'committee_create',
        );
    }

    // =========================================================================
    // Vote-close side-effects (ChamberVoteService dispatch — same txn)
    // =========================================================================

    /** Deadline/presiding close for an act vote (the all-cast path closes itself). */
    public function closeActVote(ChamberVote $vote, ?LegislatureMember $closer = null): ChamberVote
    {
        return $this->votes->close($vote, $closer);
    }

    /** votable_type 'chamber_vote_proposal'. */
    public function resolveProposalVote(ChamberVote $vote, string $outcome): void
    {
        $proposal = ChamberVoteProposal::query()->find($vote->votable_id);

        if ($proposal === null || $proposal->status !== ChamberVoteProposal::STATUS_OPEN) {
            return; // idempotent
        }

        if ($outcome !== ChamberVote::OUTCOME_ADOPTED) {
            if (in_array($proposal->proposal_kind, \App\Services\Judiciary\JudicialNominationService::KINDS, true)) {
                app(\App\Services\Judiciary\JudicialNominationService::class)->assertVote($proposal, $vote, $outcome);
            }
            $proposal->forceFill([
                'status' => ChamberVoteProposal::STATUS_REJECTED,
                'decided_at' => now(),
            ])->save();

            // Phase E (Path 2): a FAILED override leaves the challenge
            // legislative_window_open — Path 1/3 stay available, the clocks
            // keep running (§5.4). Record the failure for the docket.
            if ($proposal->proposal_kind === ChamberVoteProposal::KIND_JUDICIARY_OVERRIDE) {
                app(\App\Services\Judiciary\JudiciaryOverrideService::class)->noteOverrideFailed($proposal);
            }

            // Lane exec-articles (W-0714): a failed article vote closes its proposal.
            if ($proposal->proposal_kind === ChamberVoteProposal::KIND_ADDITIONAL_ARTICLE) {
                app(\App\Services\Jurisdictions\AdditionalArticleService::class)->rejectFromChamber($proposal);
            }

            // Work row W-0711: a failed vote on a map of an institution: the map never holds.
            if ($proposal->proposal_kind === \App\Services\Maps\InstitutionMaps::KIND) {
                app(\App\Services\Maps\InstitutionMaps::class)->reject($proposal);
            }

            // Lane authority-handover (W-0690): a failed handover vote refuses the request; nothing moves.
            if ($proposal->proposal_kind === \App\Services\Federation\Handover\AuthorityHandovers::KIND) {
                app(\App\Services\Federation\Handover\HandoverDecisions::class)->rejectFromChamber($proposal);
            }

            return;
        }

        // Operator ruling 2026-12-19 (rubric two-proposals-one-office): two proposals for the
        // same single office may both stand. The second one to pass is not an error of the
        // box: the act closes as NOT APPLIED with the reason on it, and the proposer changes
        // the name or the kind and proposes again.
        $taken = $this->singleOfficeTaken($proposal);
        if ($taken !== null) {
            $this->closeNotApplied($proposal, $vote, $taken);

            return;
        }

        try {
            // A savepoint: two closings at the same moment can both pass the check above.
            // The database rule then refuses the second one, and only its own writes roll back.
            DB::transaction(fn () => $this->applyProposalAdoption($vote, $proposal));
        } catch (UniqueConstraintViolationException $e) {
            $rule = collect(self::SINGLE_OFFICE_RULES)->first(fn (string $name) => str_contains($e->getMessage(), $name));
            if ($rule === null) {
                throw $e;
            }
            $this->closeNotApplied($proposal->refresh(), $vote, $this->singleOfficeTaken($proposal) ?? [
                'reason' => __('The office exists already. Only one can exist. Change the name or the kind and propose it again.'),
                'rule' => $rule, 'existing_type' => null, 'existing_id' => null,
            ]);
        }
    }

    /** The database rules that allow one such office (the audit of 2026-12-19 named both). */
    public const SINGLE_OFFICE_RULES = ['admin_offices_one_live', 'departments_one_named_kind', 'judiciaries_one_per_subject_uq'];

    /**
     * The office this proposal would create exists already: the reason in plain words, the
     * database rule it would break and the office that holds the place. Null: nothing is in the way.
     *
     * @return array{reason: string, rule: string, existing_type: ?string, existing_id: ?string}|null
     */
    public function singleOfficeTaken(ChamberVoteProposal $proposal): ?array
    {
        $payload = (array) $proposal->payload;

        if ($proposal->proposal_kind === ChamberVoteProposal::KIND_ADMIN_OFFICE_CREATION) {
            $office = AdminOffice::query()
                ->where('legislature_id', $proposal->legislature_id)
                ->where('status', '<>', 'dissolved')
                ->first();

            return $office === null ? null : [
                'reason' => __('This legislature has an administrative office already. Only one can exist. This act passed its vote and was not applied.'),
                'rule' => 'admin_offices_one_live', 'existing_type' => 'admin_offices', 'existing_id' => (string) $office->id,
            ];
        }

        if ($proposal->proposal_kind === ChamberVoteProposal::KIND_DEPARTMENT_CREATION) {
            $kind = (string) ($payload['kind'] ?? '');
            if ($kind === '' || $kind === \App\Models\Department::KIND_OTHER) {
                return null;
            }
            $jurisdictionId = Legislature::query()->whereKey($proposal->legislature_id)->value('jurisdiction_id');
            $department = \App\Models\Department::query()
                ->where('jurisdiction_id', $jurisdictionId)
                ->where('kind', $kind)
                ->first();

            return $department === null ? null : [
                'reason' => __('A department of this kind exists already: :name. Only one of this kind can exist. This act passed its vote and was not applied. Change the kind or the name and propose it again.', ['name' => (string) $department->name]),
                'rule' => 'departments_one_named_kind', 'existing_type' => 'departments', 'existing_id' => (string) $department->id,
            ];
        }

        // Work row W-0711: one working court for each subject of a place.
        if ($proposal->proposal_kind === ChamberVoteProposal::KIND_JUDICIARY_CREATION && trim((string) ($payload['subject'] ?? '')) !== '') {
            $court = \App\Models\Judiciary::ofSubject((string) Legislature::query()->whereKey($proposal->legislature_id)->value('jurisdiction_id'), (string) $payload['subject']);

            return $court === null ? null : [
                'reason' => __('A court for this subject exists already: :name. This act passed its vote and was not applied.', ['name' => (string) $court->court_name]),
                'rule' => 'judiciaries_one_per_subject_uq', 'existing_type' => 'judiciaries', 'existing_id' => (string) $court->id,
            ];
        }

        return null;
    }

    /**
     * Close an act that passed its vote and cannot be applied: the status, the day, and the
     * reason on the act itself and on the public record. The vote keeps its result.
     *
     * @param  array{reason: string, rule: string, existing_type: ?string, existing_id: ?string}  $taken
     */
    private function closeNotApplied(ChamberVoteProposal $proposal, ChamberVote $vote, array $taken): void
    {
        $proposal->forceFill([
            'status' => ChamberVoteProposal::STATUS_NOT_APPLIED,
            'decided_at' => now(),
            'payload' => array_merge((array) $proposal->payload, ['not_applied' => [
                'reason' => $taken['reason'],
                'rule' => $taken['rule'],
                'existing_type' => $taken['existing_type'],
                'existing_id' => $taken['existing_id'],
                'vote_id' => (string) $vote->id,
            ]]),
        ])->save();

        $legislature = $proposal->legislature()->firstOrFail();
        $this->records->publish(
            kind: 'act',
            title: __('An act passed its vote and was not applied'),
            body: $taken['reason'],
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id' => (string) $legislature->id,
                'subject_type' => 'chamber_vote_proposals',
                'subject_id' => (string) $proposal->id,
            ],
        );

        // The proposer is told, with the reason. A notice that cannot be sent never stops the closing.
        try {
            $proposer = $proposal->proposed_by_member_id !== null
                ? LegislatureMember::query()->whereKey($proposal->proposed_by_member_id)->value('user_id')
                : null;
            if ($proposer !== null) {
                app(\App\Services\Notifier\Notifier::class)->toPerson((string) $proposer, 'filings', 2,
                    fn () => __('Your act passed its vote and was not applied'), $taken['reason'], 'act-not-applied:'.$proposal->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** votable_type 'appointment_consent'. */
    public function resolveConsentVote(ChamberVote $vote, string $outcome): void
    {
        $appointment = Appointment::query()->find($vote->votable_id);

        if ($appointment === null || $appointment->status !== Appointment::STATUS_NOMINATED) {
            return; // idempotent
        }

        // Governor consents must still own their exact current seat and vote.
        // Keep judicial slate and the other existing consent contracts separate.
        if ($appointment->appointable_type === 'board_seats') {
            app(\App\Services\Executive\BoardGovernorService::class)->assertConsentVote($appointment, $vote, $outcome);
        }
        if ($appointment->appointable_type === 'judicial_seats') {
            app(\App\Services\Judiciary\JudicialSeatService::class)->assertConsentVote($appointment, $vote, $outcome);
        }

        if ($outcome !== ChamberVote::OUTCOME_ADOPTED) {
            $appointment->forceFill(['status' => Appointment::STATUS_REJECTED])->save();

            // Phase D: a rejected governor nomination reopens its board
            // seat for renomination (the WF-EXE-05 loop).
            if ($appointment->appointable_type === 'board_seats') {
                app(\App\Services\Executive\BoardGovernorService::class)->handleRejectedNomination($appointment);
            }

            // Phase E: a rejected judge nomination reopens its judicial seat
            // for renomination (the §B.3 loop).
            if ($appointment->appointable_type === 'judicial_seats') {
                app(\App\Services\Judiciary\JudicialSeatService::class)->handleRejectedNomination($appointment);
            }

            return;
        }

        match ($appointment->appointable_type) {
            'election_boards' => $this->seatBoardAppointment($appointment),
            'admin_offices' => $this->seatOfficeAppointment($appointment),
            // Phase D (PHASE_D_DESIGN_executive §C.2/§E.2): board-governor
            // consent (F-EXE-001 → F-LEG-020 via bog_consent) and the thin
            // R-30 department-staff slice ride the SAME consent pipeline.
            'board_seats' => app(\App\Services\Executive\BoardGovernorService::class)->seat($appointment),
            'departments' => app(\App\Services\Executive\BoardGovernorService::class)->seatCivilOfficer($appointment),
            // Phase E (PHASE_E_DESIGN_judiciary §B.3): judicial nomination
            // consent (F-LEG-021 via bog_consent) seats a judge with a
            // 10-year civil-appointment term — the SAME consent pipeline.
            'judicial_seats' => app(\App\Services\Judiciary\JudicialSeatService::class)->seat($appointment),
            default => throw new ConstitutionalViolation(
                __('Chamber-ops consent knows election_boards, admin_offices, board_seats, departments, and judicial_seats targets, not [:appointable_type].', ['appointable_type' => $appointment->appointable_type]),
                'WF-SYS-04'
            ),
        };
    }

    // =========================================================================
    // Adoption effects
    // =========================================================================

    private function applyProposalAdoption(ChamberVote $vote, ChamberVoteProposal $proposal): void
    {
        $legislature = $proposal->legislature()->firstOrFail();
        $payload = (array) $proposal->payload;

        [$resultType, $resultId] = match ($proposal->proposal_kind) {
            ChamberVoteProposal::KIND_COMMITTEE_CREATION => (function () use ($proposal) {
                $committee = $this->committees->createFromProposal($proposal);

                return ['committees', (string) $committee->id];
            })(),

            ChamberVoteProposal::KIND_ELECTION_BOARD_CREATION => (function () use ($proposal, $legislature, $payload) {
                // Work row W-1072: an act on a forming board names members of that board.
                // An act filed before the board opened also lands on the forming board: never two boards.
                $named = ElectionBoard::query()->where('status', ElectionBoard::STATUS_FORMING)->where('is_bootstrap', false)
                    ->when(isset($payload['board_id']),
                        fn ($q) => $q->whereKey((string) $payload['board_id']),
                        fn ($q) => $q->where('jurisdiction_id', (string) $payload['jurisdiction_id']))
                    ->orderBy('created_at')->first();
                $board = $named ?? ElectionBoard::create([
                    'jurisdiction_id' => (string) $payload['jurisdiction_id'],
                    'legislature_id' => (string) $legislature->id,
                    'is_bootstrap' => false,
                    'status' => ElectionBoard::STATUS_FORMING,
                ]);

                $appointments = $this->nominate(
                    $legislature,
                    'election_boards',
                    (string) $board->id,
                    (array) ($payload['nominees'] ?? []),
                    'F-LEG-012',
                    $proposal->proposed_by_member_id,
                );

                $this->records->publish(
                    kind: 'act',
                    title: $named !== null ? 'Members named for the forming election board' : 'Proper election board constituted (forming)',
                    body: sprintf(
                        'Board %s constituted by supermajority act of legislature %s; %s '
                        .'consent. The bootstrap board retires when the proper board seats (WF-ELE-10).',
                        (string) $board->id,
                        (string) $legislature->id,
                        CountedWords::of(count($appointments), 'nominee awaits', 'nominees await')
                    ),
                    attrs: [
                        'jurisdiction_id' => (string) $payload['jurisdiction_id'],
                        'legislature_id' => (string) $legislature->id,
                        'via_form' => 'F-LEG-012',
                        'subject_type' => 'election_boards',
                        'subject_id' => (string) $board->id,
                    ],
                );

                return ['election_boards', (string) $board->id];
            })(),

            ChamberVoteProposal::KIND_ADMIN_OFFICE_CREATION => (function () use ($proposal, $legislature, $payload, $vote) {
                $office = AdminOffice::create([
                    'legislature_id' => (string) $legislature->id,
                    'created_by_vote_id' => (string) $vote->id,
                    'status' => AdminOffice::STATUS_CREATED,
                ]);

                $appointments = $this->nominate(
                    $legislature,
                    'admin_offices',
                    (string) $office->id,
                    (array) ($payload['nominees'] ?? []),
                    'F-LEG-013',
                    $proposal->proposed_by_member_id,
                );

                $this->records->publish(
                    kind: 'act',
                    title: 'Administrative office created',
                    body: sprintf(
                        'Office %s created by majority act; %s consent.',
                        (string) $office->id,
                        CountedWords::of(count($appointments), 'staff nominee awaits', 'staff nominees await')
                    ),
                    attrs: [
                        'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                        'legislature_id' => (string) $legislature->id,
                        'via_form' => 'F-LEG-013',
                        'subject_type' => 'admin_offices',
                        'subject_id' => (string) $office->id,
                    ],
                );

                return ['admin_offices', (string) $office->id];
            })(),

            ChamberVoteProposal::KIND_RULES_OF_ORDER,
            ChamberVoteProposal::KIND_ETHICS_CODE => (function () use ($proposal, $legislature, $payload, $vote) {
                $law = $this->enactments->enactDirect(
                    $legislature,
                    $proposal->proposal_kind, // 'rules_of_order' | 'ethics_code' — laws.kind enum
                    (string) $payload['title'],
                    (string) $payload['text'],
                    $vote,
                );

                return ['laws', (string) $law->id];
            })(),

            // ── Votes-laws batch 2 (C-8/C-9) ────────────────────────────────
            ChamberVoteProposal::KIND_REFERENDUM_DELEGATION => (function () use ($proposal, $vote) {
                $question = app(\App\Services\ReferendumService::class)->createFromDelegation($proposal, $vote);

                return ['referendum_questions', (string) $question->id];
            })(),

            ChamberVoteProposal::KIND_REFERENDUM_ACT_MODIFICATION => (function () use ($proposal, $vote) {
                $law = app(\App\Services\ReferendumService::class)->applyModification($proposal, $vote);

                return ['laws', (string) $law->id];
            })(),

            ChamberVoteProposal::KIND_EMERGENCY_INVOCATION => (function () use ($proposal, $vote) {
                $power = app(\App\Services\EmergencyPowerService::class)->activateFromProposal($proposal, $vote);

                return ['emergency_powers', (string) $power->id];
            })(),

            ChamberVoteProposal::KIND_EMERGENCY_RENEWAL => (function () use ($proposal, $vote) {
                $renewal = app(\App\Services\EmergencyPowerService::class)->renewFromProposal($proposal, $vote);

                return ['emergency_power_renewals', (string) $renewal->id];
            })(),

            // ── Phase D executive scope (PHASE_D_DESIGN_executive §B/§C):
            // F-LEG-014 / F-LEG-015 / F-LEG-016 adoption effects ─────────
            ChamberVoteProposal::KIND_EXEC_DELEGATION => app(\App\Services\Executive\ExecutiveFormationService::class)->applyDelegation($proposal, $vote),

            ChamberVoteProposal::KIND_EXEC_CONVERSION => app(\App\Services\Executive\ExecutiveFormationService::class)->applyConversionAdoption($proposal, $vote),

            ChamberVoteProposal::KIND_DEPARTMENT_CREATION => app(\App\Services\Executive\DepartmentService::class)->createFromProposal($proposal, $vote),

            // ── Phase D organizations scope (PHASE_D_DESIGN_organizations
            // §D.2): F-LEG-019 / F-LEG-026 / F-LEG-027 adoption effects ──
            ChamberVoteProposal::KIND_CGC_CREATION => app(\App\Services\Organizations\CgcService::class)->adoptCreation($vote, $proposal),

            ChamberVoteProposal::KIND_MONOPOLY_ACQUISITION => app(\App\Services\Organizations\OrgConversionService::class)->adoptMonopolyAcquisition($vote, $proposal),

            ChamberVoteProposal::KIND_CGC_REORG_SALE => app(\App\Services\Organizations\OrgConversionService::class)->adoptReorgSale($vote, $proposal),

            // ── Phase E judiciary scope (PHASE_E_DESIGN_judiciary §B):
            // F-LEG-017 creation / F-LEG-018 conversion adoption effects
            // (the EXEC_KINDS precedent — dispatched to
            // JudiciaryFormationService) ────────────────────────────────
            ChamberVoteProposal::KIND_JUDICIARY_CREATION => app(\App\Services\Judiciary\JudiciaryFormationService::class)->applyCreation($proposal, $vote),

            ChamberVoteProposal::KIND_JUDICIAL_NOMINATION,
            ChamberVoteProposal::KIND_JUDICIAL_COMMITTEE_DESIGNATION => app(\App\Services\Judiciary\JudicialNominationService::class)->adopt($proposal, $vote),

            ChamberVoteProposal::KIND_JUDICIARY_CONVERSION => app(\App\Services\Judiciary\JudiciaryFormationService::class)->applyConversionAdoption($proposal, $vote),

            // Lane court-paths: F-LEG-044 dissolves the court (status dissolved, judge terms
            // close with the date, open cases listed as needing a new court).
            ChamberVoteProposal::KIND_JUDICIARY_DISSOLUTION => app(\App\Services\Judiciary\CourtDissolutionService::class)->applyDissolution($proposal, $vote),

            // ── Phase E challenge & law (PHASE_E_DESIGN_challenge_law §B.5):
            // F-LEG-035 supermajority override of a constitutional finding
            // (Path 2). On adoption within CLK-11 the law stands UNCHANGED and
            // the challenge closes `overridden` (returns the result tuple). ──
            ChamberVoteProposal::KIND_JUDICIARY_OVERRIDE => array_values(app(\App\Services\Judiciary\JudiciaryOverrideService::class)->resolveOverrideAdoption($vote, $proposal)),

            // ── Phase F — the four jurisdiction processes (resolved by the
            // Jurisdictions services): F-LEG-028 recognizes a powerless cultural
            // institution; F-LEG-029/030 OPEN the dual-meter / unanimity process
            // on adoption (the constituent MJV + referendum then run). ─────────
            ChamberVoteProposal::KIND_CULTURAL_INSTITUTION => app(\App\Services\Jurisdictions\CulturalInstitutionService::class)->adoptRecognition($proposal, $vote),

            ChamberVoteProposal::KIND_UNION => app(\App\Services\Jurisdictions\UnionService::class)->adoptOpen($proposal, $vote),

            ChamberVoteProposal::KIND_DISINTERMEDIATION => app(\App\Services\Jurisdictions\DisintermediationService::class)->adoptOpen($proposal, $vote),

            // F-LEG-039 — on adoption the enacting act is written and the
            // budget's lines become appropriations under it (BudgetService::enact).
            ChamberVoteProposal::KIND_BUDGET_ENACTMENT => $this->enactBudgetFromProposal(
                $legislature,
                (string) ($payload['budget_id'] ?? ''),
                $vote,
            ),

            // Lane exec-articles (W-0714): an additional article adopted by the
            // legislature's supermajority (no constituents).
            ChamberVoteProposal::KIND_ADDITIONAL_ARTICLE => app(\App\Services\Jurisdictions\AdditionalArticleService::class)->adoptFromChamber($proposal, $vote),

            // powers-age lane (W-0715, W-0716): F-LEG-045 records a declaration of war and
            // F-LEG-047 writes the age of majority, each only on an adopted vote.
            \App\Services\Powers\ReservedPowerActs::KIND_WAR,
            \App\Services\Powers\ReservedPowerActs::KIND_AGE => app(\App\Services\Powers\ReservedPowerActs::class)->adopt($proposal, $vote),

            // Lane authority-handover (W-0690): F-LEG-049 passed, so the place's write authority starts its move.
            \App\Services\Federation\Handover\AuthorityHandovers::KIND => app(\App\Services\Federation\Handover\HandoverDecisions::class)->adoptFromChamber($proposal, $vote),

            // Operator ruling 2026-12-19 (`legislature-answers-order`): F-LEG-051 passed, so the executive order is struck.
            \App\Services\Executive\OrderStrikeActs::KIND => app(\App\Services\Executive\OrderStrikeActs::class)->adopt($proposal, $vote),

            // Work row W-0711: F-LEG-054 passed, so the map of the institution is in force.
            \App\Services\Maps\InstitutionMaps::KIND => app(\App\Services\Maps\InstitutionMaps::class)->adopt($proposal, $vote),

            default => throw new ConstitutionalViolation(
                __('Unknown proposal kind [:proposal_kind].', ['proposal_kind' => $proposal->proposal_kind]),
                'WF-SYS-04'
            ),
        };

        $proposal->forceFill([
            'status' => ChamberVoteProposal::STATUS_ADOPTED,
            'decided_at' => now(),
            'result_type' => $resultType,
            'result_id' => $resultId,
        ])->save();
    }

    /** @return array<string, mixed> */
    private function seatBoardAppointment(Appointment $appointment): array
    {
        $board = ElectionBoard::query()->whereKey($appointment->appointable_id)->firstOrFail();

        $starts = CarbonImmutable::now('UTC')->startOfDay();
        $years = $this->settings->resolveInt((string) $board->jurisdiction_id, 'civil_appointment_years', 10);
        $full = $starts->addYears($years);
        // A replacement serves the rest of the term that was cut short (ruling 2026-12-19, W-1056).
        $cut = \App\Support\RestOfTerm::openIn('election_board_member', 'election_board_members',
            DB::table('election_board_members')->where('election_board_id', (string) $board->id)->pluck('id')->map(fn ($id) => (string) $id)->all(), $starts);
        $ends = \App\Support\RestOfTerm::end($starts, $cut['until'] ?? null, $full);

        $memberRow = ElectionBoardMember::create([
            'election_board_id' => $board->id,
            'user_id' => $appointment->nominee_user_id,
            'appointment_id' => $appointment->id,
            'status' => 'seated',
            'term_starts_on' => $starts->toDateString(),
            'term_ends_on' => $ends->toDateString(),
        ]);

        $term = $this->openCivilTerm(
            officeKind: 'election_board_member',
            officeType: 'election_board_members',
            officeId: (string) $memberRow->id,
            holderUserId: (string) $appointment->nominee_user_id,
            jurisdictionId: (string) $board->jurisdiction_id,
            legislatureId: $board->legislature_id !== null ? (string) $board->legislature_id : null,
            appointment: $appointment,
            starts: $starts,
            ends: $ends,
            replacesTermId: $cut['term_id'] ?? null,
        );

        $this->records->publish(
            kind: 'certification',
            title: 'Election board member seated',
            body: sprintf(
                'Appointee %s seated on board %s (civil appointment, %s: Art. II §9).',
                (string) $appointment->nominee_user_id,
                (string) $board->id,
                \App\Support\RestOfTerm::length($ends, $full, $years)
            ),
            attrs: [
                'actor_user_id' => (string) $appointment->nominee_user_id,
                'jurisdiction_id' => (string) $board->jurisdiction_id,
                'legislature_id' => $board->legislature_id !== null ? (string) $board->legislature_id : null,
                'via_form' => 'F-LEG-012',
                'subject_type' => 'election_board_members',
                'subject_id' => (string) $memberRow->id,
            ],
        );

        $this->roles->flushUser((string) $appointment->nominee_user_id);

        // WF-ELE-10: the proper board may now be ready.
        $transition = $this->boardTransition->maybeTransition($board->refresh());

        return [
            'appointment_id' => (string) $appointment->id,
            'board_member_id' => (string) $memberRow->id,
            'term_id' => (string) $term->id,
            'transitioned' => $transition !== null,
        ];
    }

    /** @return array<string, mixed> */
    private function seatOfficeAppointment(Appointment $appointment): array
    {
        $office = AdminOffice::query()->whereKey($appointment->appointable_id)->firstOrFail();
        $legislature = $office->legislature()->firstOrFail();

        $starts = CarbonImmutable::now('UTC')->startOfDay();
        $years = $this->settings->resolveInt((string) $legislature->jurisdiction_id, 'civil_appointment_years', 10);
        $full = $starts->addYears($years);
        // A replacement serves the rest of the term that was cut short (ruling 2026-12-19, W-1056).
        $cut = \App\Support\RestOfTerm::openIn('admin_staff', 'appointments',
            DB::table('appointments')->where('appointable_type', (string) $appointment->appointable_type)->where('appointable_id', (string) $office->id)
                ->pluck('id')->map(fn ($id) => (string) $id)->all(), $starts);
        $ends = \App\Support\RestOfTerm::end($starts, $cut['until'] ?? null, $full);

        $term = $this->openCivilTerm(
            officeKind: 'admin_staff',
            officeType: 'appointments',
            officeId: (string) $appointment->id,
            holderUserId: (string) $appointment->nominee_user_id,
            jurisdictionId: (string) $legislature->jurisdiction_id,
            legislatureId: (string) $legislature->id,
            appointment: $appointment,
            starts: $starts,
            ends: $ends,
            replacesTermId: $cut['term_id'] ?? null,
        );

        if ($office->status === AdminOffice::STATUS_CREATED) {
            $office->forceFill(['status' => AdminOffice::STATUS_STAFFED])->save();
        }

        $this->records->publish(
            kind: 'certification',
            title: 'Administrative office staffed',
            body: sprintf(
                'Appointee %s seated at office %s (civil appointment, %s: Art. II §9).',
                (string) $appointment->nominee_user_id,
                (string) $office->id,
                \App\Support\RestOfTerm::length($ends, $full, $years)
            ),
            attrs: [
                'actor_user_id' => (string) $appointment->nominee_user_id,
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id' => (string) $legislature->id,
                'via_form' => 'F-LEG-013',
                'subject_type' => 'admin_offices',
                'subject_id' => (string) $office->id,
            ],
        );

        $this->roles->flushUser((string) $appointment->nominee_user_id);

        return [
            'appointment_id' => (string) $appointment->id,
            'office_id' => (string) $office->id,
            'term_id' => (string) $term->id,
        ];
    }

    // =========================================================================
    // Internals
    // =========================================================================

    private function propose(
        Legislature $legislature,
        LegislatureMember $proposer,
        string $kind,
        array $payload,
        string $voteType,
    ): array {
        $proposal = ChamberVoteProposal::create([
            'legislature_id' => $legislature->id,
            'proposal_kind' => $kind,
            'payload' => $payload,
            'proposed_by_member_id' => $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: $voteType,
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();

        return ['proposal_id' => (string) $proposal->id, 'vote_id' => (string) $vote->id];
    }

    /**
     * Create nominated appointments + open one consent vote per nominee
     * (ordinary majority — unstated threshold rule).
     *
     * @param  list<string>  $nominees
     * @return list<array{appointment_id: string, consent_vote_id: string, nominee_user_id: string}>
     */
    private function nominate(
        Legislature $legislature,
        string $appointableType,
        string $appointableId,
        array $nominees,
        string $viaForm,
        ?string $nominatedByMemberId,
    ): array {
        $out = [];

        $nominatedBy = $nominatedByMemberId !== null
            ? LegislatureMember::query()->whereKey($nominatedByMemberId)->value('user_id')
            : null;

        foreach ($nominees as $userId) {
            $appointment = Appointment::create([
                'appointable_type' => $appointableType,
                'appointable_id' => $appointableId,
                'nominee_user_id' => (string) $userId,
                'nominated_by' => $nominatedBy !== null ? (string) $nominatedBy : null,
                'nominated_via_form' => $viaForm,
                'status' => Appointment::STATUS_NOMINATED,
            ]);

            $vote = $this->votes->open(
                bodyType: ChamberVote::BODY_LEGISLATURE,
                bodyId: (string) $legislature->id,
                voteType: 'procedural_motion',
                votable: $appointment,
                stage: ChamberVote::STAGE_FLOOR,
            );

            $appointment->forceFill(['consent_vote_id' => (string) $vote->id])->save();

            $out[] = [
                'appointment_id' => (string) $appointment->id,
                'consent_vote_id' => (string) $vote->id,
                'nominee_user_id' => (string) $userId,
            ];
        }

        return $out;
    }

    /**
     * Phase D refactor (PHASE_D_DESIGN_executive §C.2): the term-opening
     * mechanics moved VERBATIM to the shared CivilAppointmentService so
     * board governors ride the SAME CLK-09 path. Identical signature,
     * zero behavioral change to the Phase C call sites.
     */
    private function openCivilTerm(
        string $officeKind,
        string $officeType,
        string $officeId,
        string $holderUserId,
        string $jurisdictionId,
        ?string $legislatureId,
        Appointment $appointment,
        CarbonImmutable $starts,
        CarbonImmutable $ends,
        ?string $replacesTermId = null,
    ): Term {
        return app(\App\Services\CivilAppointmentService::class)->openCivilTerm(
            officeKind: $officeKind,
            officeType: $officeType,
            officeId: $officeId,
            holderUserId: $holderUserId,
            jurisdictionId: $jurisdictionId,
            legislatureId: $legislatureId,
            appointment: $appointment,
            starts: $starts,
            ends: $ends,
            replacesTermId: $replacesTermId,
        );
    }

    private function assertNomineeAssociation(string $userId, string $jurisdictionId, string $formId): void
    {
        $associated = DB::table('residency_confirmations')
            ->where('user_id', $userId)
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('is_active', true)
            ->exists();

        if (! $associated) {
            throw new ConstitutionalViolation(
                __(':formId nominee [:userId] holds no active association with the jurisdiction. Association is the only eligibility check (Art. I).', ['formId' => $formId, 'userId' => $userId]),
                'Art. I'
            );
        }
    }
}
