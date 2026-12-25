<?php

namespace App\Http\Controllers\Elections;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Forms\Support\RaceFootprint;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Elections\Concerns\ResolvesBoardActor;
use App\Models\Candidacy;
use App\Models\Election;
use App\Models\ElectionAudit;
use App\Models\ElectionBoard;
use App\Models\ElectionBoardMember;
use App\Models\ElectionCertification;
use App\Models\ElectionRace;
use App\Models\LegislatureMember;
use App\Models\Petition;
use App\Models\Tabulation;
use App\Models\Vacancy;
use App\Support\SurfaceMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-B7 — BoardConsole (PHASE_B_DESIGN_frontend.md §B.7).
 *
 *   GET  /board                            — show (gate: access-board, R-08)
 *   POST /board/scheduling-orders          — schedule          (F-ELB-001)
 *   POST /board/validations/{candidacy}    — decideValidation  (F-ELB-002)
 *   POST /elections/{election}/certify     — certify           (F-ELB-004)
 *   POST /elections/{election}/recount     — recount           (F-ELB-006)
 *   POST /board/petition-audits/{petition} — auditPetition     (F-ELB-005 — FE-C10:
 *                                            the Phase B empty-state panel goes live)
 *
 * Every write goes through ConstitutionalEngine::file — the controller
 * resolves WHICH actor posture applies (seated member files as
 * themselves; the operator drives a bootstrap board as a system filing —
 * see ResolvesBoardActor) and the engine enforces everything else.
 */
class BoardConsoleController extends Controller
{
    use ResolvesBoardActor;

    public function __construct(
        private readonly ConstitutionalEngine $engine,
    ) {
    }

    public function show(Request $request): Response
    {
        // READ EVERYWHERE (operator ruling 2026-09-10): a page never 403s on a role. The
        // console renders for every signed-in user; R-08 board standing becomes the
        // can_act prop so the actions disable. Every mutating endpoint (validate,
        // certify, recount, schedule, audit) keeps its own R-08 gate.
        $request->validate(['board' => ['nullable', 'uuid']]);
        $user = $request->user();

        if ($request->filled('board')) {
            // The named board is a public workspace. Observation does not
            // require membership; action standing is resolved below for THIS
            // board using the same helper as the mutating endpoints.
            $boards = collect([ElectionBoard::query()->active()
                ->with('jurisdiction:id,name,parent_id,slug,adm_level')
                ->findOrFail($request->string('board')->toString())]);
        } else {
            // Start from this user's indexed memberships, never enumerate all
            // bootstrap boards in the simulated world for a dropdown.
            $boardIds = $user === null ? [] : ElectionBoardMember::query()
                ->where('user_id', (string) $user->getKey())->seated()
                ->orderBy('id')->limit(50)->pluck('election_board_id')->all();
            $boards = $boardIds === [] ? collect() : ElectionBoard::query()->active()
                ->whereIn('id', $boardIds)->with('jurisdiction:id,name,parent_id,slug,adm_level')
                ->get()->sortBy(fn (ElectionBoard $b) => $b->jurisdiction?->name ?? '')->values();
            if ($boards->isEmpty() && (bool) $user?->is_operator) {
                $bootstrap = ElectionBoard::query()->active()->where('is_bootstrap', true)
                    ->orderBy('id')->with('jurisdiction:id,name,parent_id,slug,adm_level')->first();
                if ($bootstrap !== null) {
                    $boards->push($bootstrap);
                }
            }
        }

        if ($boards->isEmpty()) {
            // No board standing: the page still renders (the ruling), empty and read-only.
            return Inertia::render('Elections/BoardConsole', [
                'surface'           => SurfaceMeta::for('elections/board-console'),
                'can_act'           => false,
                'board'             => null,
                'boards'            => [],
                'stats'             => ['electionsAdministered' => 0, 'validationsPending' => 0, 'countbacksRunning' => 0, 'petitionAuditsDue' => 0],
                'schedulable'       => [],
                'validationQueue'   => [],
                'districtOversight' => [],
                'certifiable'       => [],
                'petitionAudits'    => [],
                'vacancies'         => [],
            ]);
        }

        $board = $boards->firstWhere('id', $request->query('board')) ?? $boards->first();
        $board->load('members.user:id,name,display_name');
        $canAct = $this->boardActorFor($user, $board) !== false;

        $elections = Election::query()
            ->where(function ($query) use ($board) {
                $query->where('election_board_id', (string) $board->id)
                    ->orWhere(fn ($q) => $q->whereNull('election_board_id')
                        ->where('jurisdiction_id', (string) $board->jurisdiction_id));
            })
            ->with(['jurisdiction:id,name', 'races'])
            ->orderBy('created_at')
            ->get();

        $open = $elections->reject(fn (Election $e) => in_array(
            $e->status,
            [Election::STATUS_FINAL, Election::STATUS_CANCELLED],
            true,
        ))->values();

        $pendingValidation = Candidacy::query()
            ->whereIn('election_id', $open->pluck('id')->map(fn ($id) => (string) $id))
            ->where('status', Candidacy::STATUS_REGISTERED)
            ->with('user:id,name,display_name')
            ->orderBy('created_at')
            ->get();

        $vacancies = Vacancy::query()
            ->where('jurisdiction_id', (string) $board->jurisdiction_id)
            ->orderByDesc('declared_at')
            ->get();

        // FE-C10 — F-ELB-005 panel live: petitions at threshold (due) +
        // recent audited outcomes for the board's jurisdiction.
        $petitions = Petition::query()
            ->where('jurisdiction_id', (string) $board->jurisdiction_id)
            ->whereIn('status', [
                Petition::STATUS_THRESHOLD_REACHED,
                Petition::STATUS_SIGNATURE_AUDIT,
                Petition::STATUS_CONSTITUTIONAL_REVIEW,
                Petition::STATUS_INVALIDATED,
            ])
            ->orderByDesc('updated_at')
            ->limit(20)
            ->get();

        return Inertia::render('Elections/BoardConsole', [
            'jurisdictionContext' => $board->jurisdiction ? \App\Support\JurisdictionContext::for($board->jurisdiction) : null,
            'surface' => SurfaceMeta::for('elections/board-console'),
            'can_act' => $canAct,
            'board' => [
                'id'                => (string) $board->id,
                'jurisdiction_name' => $board->jurisdiction?->name,
                'is_bootstrap'      => (bool) $board->is_bootstrap,
                'status'            => $board->status,
                'members'           => $board->members
                    ->map(fn ($member) => [
                        'name' => $member->user !== null
                            ? ($member->user->display_name ?: $member->user->name)
                            : __('The system (bootstrap board)'),
                    ])
                    ->all(),
            ],
            'boards' => $boards
                ->map(fn (ElectionBoard $b) => [
                    'id'                => (string) $b->id,
                    'jurisdiction_name' => $b->jurisdiction?->name,
                    'is_bootstrap'      => (bool) $b->is_bootstrap,
                ])
                ->all(),
            'stats' => [
                'electionsAdministered' => $open->count(),
                'validationsPending'    => $pendingValidation->count(),
                'countbacksRunning'     => $vacancies->where('status', Vacancy::STATUS_COUNTBACK_RUNNING)->count(),
                'petitionAuditsDue'     => $petitions->where('status', Petition::STATUS_THRESHOLD_REACHED)->count(),
            ],
            'schedulable' => $open
                ->filter(fn (Election $e) => in_array(
                    $e->status,
                    [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN],
                    true,
                ))
                ->values()
                ->map(fn (Election $e) => [
                    'election_id'        => (string) $e->id,
                    'label'              => $this->electionLabel($e),
                    'finalist_cutoff_at' => $e->finalist_cutoff_at?->toIso8601String(),
                    'ranked_opens_at'    => $e->ranked_opens_at?->toIso8601String(),
                    'ranked_closes_at'   => $e->ranked_closes_at?->toIso8601String(),
                    'approval_opens_at'  => $e->approval_opens_at?->toIso8601String(),
                    'races'              => $e->races
                        ->map(fn (ElectionRace $r) => [
                            'label'          => $this->raceLabel($r),
                            'finalist_count' => (int) $r->finalist_count,
                        ])
                        ->all(),
                ])
                ->all(),
            'validationQueue' => $pendingValidation
                ->map(fn (Candidacy $candidacy) => $this->queueRow($candidacy, $elections))
                ->all(),
            'districtOversight' => $this->districtOversight($board),
            'certifiable' => $open
                ->filter(fn (Election $e) => in_array($e->status, [
                    Election::STATUS_VOTING_CLOSED,
                    Election::STATUS_TABULATING,
                    Election::STATUS_CERTIFIED,
                    Election::STATUS_AUDIT_RERUN,
                ], true))
                ->values()
                ->map(fn (Election $e) => $this->certifiableRow($e))
                ->all(),
            'petitionAudits' => $petitions
                ->map(fn (Petition $petition) => [
                    'petition_id'     => (string) $petition->id,
                    'title'           => $petition->title,
                    'state'           => $petition->status,
                    'signatures'      => $petition->liveSignatureCount(),
                    'threshold_count' => (int) $petition->threshold_count,
                    'due'             => $petition->status === Petition::STATUS_THRESHOLD_REACHED,
                    'result'          => $petition->audit_result !== null ? [
                        'checked'     => (int) ($petition->audit_result['checked'] ?? 0),
                        'valid'       => (int) ($petition->audit_result['valid'] ?? 0),
                        'pct_valid'   => (string) ($petition->audit_result['pct'] ?? '0.0'),
                        'still_above' => (bool) ($petition->audit_result['passed'] ?? false),
                    ] : null,
                    'href'      => "/civic/petitions/{$petition->id}",
                    'audit_url' => "/board/petition-audits/{$petition->id}",
                ])
                ->all(),
            'vacancies' => $vacancies
                ->map(fn (Vacancy $vacancy) => [
                    'vacancy_id' => (string) $vacancy->id,
                    'label'      => $this->vacancyLabel($vacancy),
                    'status'     => $vacancy->status,
                ])
                ->all(),
        ]);
    }

    /** F-ELB-001 — refine an election's schedule (dates within bounds). */
    public function schedule(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'election_id'        => ['required', 'uuid'],
            'finalist_cutoff_at' => ['required', 'date'],
            'ranked_opens_at'    => ['required', 'date'],
            'ranked_closes_at'   => ['required', 'date'],
        ]);

        $election = Election::query()->findOrFail($validated['election_id']);
        $actor = $this->requireBoardStanding($request, $election);

        $this->engine->file('F-ELB-001', $actor, [
            'election_id'        => (string) $election->id,
            'jurisdiction_id'    => (string) $election->jurisdiction_id,
            'finalist_cutoff_at' => $validated['finalist_cutoff_at'],
            'ranked_opens_at'    => $validated['ranked_opens_at'],
            'ranked_closes_at'   => $validated['ranked_closes_at'],
        ]);

        return back()->with('status', __('Scheduling order issued: X pre-published per race.'));
    }

    /** F-ELB-002 — validate/reject one queue row (residency is the only check). */
    public function decideValidation(Request $request, Candidacy $candidacy): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:validate,reject'],
        ]);

        $election = Election::query()->findOrFail((string) $candidacy->election_id);
        $actor = $this->requireBoardStanding($request, $election);

        $this->engine->file('F-ELB-002', $actor, [
            'candidacy_id'    => (string) $candidacy->id,
            'decision'        => $validated['decision'],
            'jurisdiction_id' => (string) $election->jurisdiction_id,
        ]);

        return back()->with('status', $validated['decision'] === 'validate'
            ? __('Validated: the candidate is in the approval pool.')
            : __('Rejected: no residency association found; the appeal path is open (Art. I).'));
    }

    /**
     * F-ELB-005 — run the independent petition signature audit (FE-C10).
     * BoardProvenance inside the handler re-asserts the responsible board;
     * here we resolve the actor posture against the jurisdiction's active
     * board (seated member files as themselves; the operator drives a
     * bootstrap board as a system filing).
     */
    public function auditPetition(Request $request, Petition $petition): RedirectResponse
    {
        $board    = $this->activeBoardFor(null, (string) $petition->jurisdiction_id);
        $standing = $this->boardActorFor($request->user(), $board);

        abort_if($standing === false, 403, __('Only a member of the election board of the petition\'s jurisdiction can file this.'));

        $result = $this->engine->file('F-ELB-005', $standing['actor'], [
            'petition_id'     => (string) $petition->id,
            'jurisdiction_id' => (string) $petition->jurisdiction_id,
        ]);

        $audit = $result->recorded['audit_result'] ?? [];

        return back()->with('status', __('Signature audit complete: :valid of :checked valid (:pct%): :verdict', [
            'valid' => (int) ($audit['valid'] ?? 0),
            'checked' => (int) ($audit['checked'] ?? 0),
            'pct' => (string) ($audit['pct'] ?? '0.0'),
            'verdict' => ($audit['passed'] ?? false)
                ? __('still above threshold: the petition holds at constitutional review.')
                : __('below threshold: the petition is invalidated (kill-path, Art. II §6).'),
        ]));
    }

    /** F-ELB-004 — certify the election (winners granted roles). */
    public function certify(Request $request, Election $election): RedirectResponse
    {
        $actor = $this->requireBoardStanding($request, $election);

        $this->engine->file('F-ELB-004', $actor, [
            'election_id'     => (string) $election->id,
            'jurisdiction_id' => (string) $election->jurisdiction_id,
        ]);

        return back()->with('status', __('Certified: winners granted roles; the next cycle\'s approval phase is open.'));
    }

    /** F-ELB-006 — order an audit re-run (cause required; engine rejects empty). */
    public function recount(Request $request, Election $election): RedirectResponse
    {
        $validated = $request->validate([
            'cause' => ['required', 'string', 'max:2000'],
        ]);

        $actor = $this->requireBoardStanding($request, $election);

        $this->engine->file('F-ELB-006', $actor, [
            'election_id'     => (string) $election->id,
            'cause'           => $validated['cause'],
            'jurisdiction_id' => (string) $election->jurisdiction_id,
        ]);

        return back()->with('status', __('Audit re-run ordered. Tabulation re-runs from the stored ballots (no hand count).'));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** @return \App\Models\User|null the engine actor (null = system-as-bootstrap-board) */
    private function requireBoardStanding(Request $request, Election $election)
    {
        $board = $this->activeBoardFor($election->election_board_id, $election->jurisdiction_id);
        $standing = $this->boardActorFor($request->user(), $board);

        abort_if($standing === false, 403, __('Only a member of the board of this election can file this.'));

        return $standing['actor'];
    }

    /** @param \Illuminate\Support\Collection<int, Election> $elections */
    private function queueRow(Candidacy $candidacy, $elections): array
    {
        $election = $elections->firstWhere('id', $candidacy->election_id);

        $match = RaceFootprint::bestRaceForUser(
            (string) $candidacy->user_id,
            (string) $candidacy->election_id,
        );

        $slug = null;

        if ($match !== null) {
            $slug = DB::table('jurisdictions')->where('id', $match->jurisdiction_id)->value('slug');
        }

        // "duplicate registration flag" (mockup): the same person holds
        // more than one standing candidacy across open elections.
        $duplicate = Candidacy::query()
            ->where('user_id', (string) $candidacy->user_id)
            ->standing()
            ->count() > 1;

        return [
            'candidacy_id' => (string) $candidacy->id,
            'name'         => $candidacy->user?->display_name ?: ($candidacy->user?->name ?? __('Unknown')),
            'office'       => __(':name legislature', ['name' => $election?->jurisdiction?->name ?? __('Unknown')]),
            'residency'    => [
                'found'     => $match !== null,
                'slug'      => $slug,
                'duplicate' => $duplicate,
            ],
        ];
    }

    private function districtOversight(ElectionBoard $board): array
    {
        $maps = DB::table('legislature_district_maps as m')
            ->join('legislatures as l', 'l.id', '=', 'm.legislature_id')
            ->where('l.jurisdiction_id', (string) $board->jurisdiction_id)
            ->whereNull('m.deleted_at')
            ->orderBy('m.created_at')
            ->get(['m.id', 'm.name', 'm.status']);

        return $maps->map(function ($map) {
            $seats = DB::table('legislature_districts')
                ->where('map_id', $map->id)
                ->whereNull('deleted_at')
                ->orderBy('district_number')
                ->pluck('seats');

            $seatString = $seats->count() <= 12
                ? $seats->implode('+')
                : $seats->take(12)->implode('+') . '+…';

            return [
                'map_id'         => (string) $map->id,
                'name'           => $map->name,
                'district_count' => $seats->count(),
                'seat_string'    => $seatString,
                'status'         => $map->status,
            ];
        })->all();
    }

    private function certifiableRow(Election $election): array
    {
        $races = $election->races;

        $rounds = 0;
        $complete = true;

        foreach ($races as $race) {
            // The certified record line: initial or audit_rerun — never a
            // countback (that record belongs to its vacancy page).
            $tabulation = Tabulation::query()
                ->where('race_id', (string) $race->id)
                ->whereIn('kind', [Tabulation::KIND_INITIAL, Tabulation::KIND_AUDIT_RERUN])
                ->complete()
                ->whereNotNull('record_hash')
                ->orderByDesc('completed_at')
                ->first(['id']);

            if ($tabulation === null) {
                $complete = false;

                continue;
            }

            $rounds += (int) DB::table('tabulation_rounds')
                ->where('tabulation_id', (string) $tabulation->id)
                ->max('round_no');
        }

        $certified = ElectionCertification::query()
            ->where('election_id', (string) $election->id)
            ->where('status', ElectionCertification::STATUS_CERTIFIED)
            ->exists();

        $recountOrdered = ElectionAudit::query()
            ->where('election_id', (string) $election->id)
            ->whereNull('outcome')
            ->exists();

        return [
            'election_id'         => (string) $election->id,
            'label'               => $this->electionLabel($election),
            'rounds'              => $rounds,
            'seats'               => (int) $races->sum('seats'),
            'tabulation_complete' => $complete,
            'certified'           => $certified,
            'recount'             => ['ordered' => $recountOrdered],
        ];
    }

    private function electionLabel(Election $election): string
    {
        $seats = (int) $election->races->sum('seats');
        $name = $election->jurisdiction?->name ?? __('Unknown jurisdiction');

        return trans_choice('{1} :name :kind, :seats seat (:status)|[0,*] :name :kind, :seats seats (:status)', $seats, ['name' => $name, 'kind' => $election->kind, 'seats' => $seats, 'status' => $election->status]);
    }

    private function vacancyLabel(Vacancy $vacancy): string
    {
        $member = $vacancy->seat_type === 'legislature_members'
            ? LegislatureMember::query()->with('user:id,name,display_name')->find($vacancy->seat_id)
            : null;

        $who = $member?->user?->display_name ?: $member?->user?->name;
        $seat = $member?->seat_no !== null ? __('seat :no', ['no' => $member->seat_no]) : __('seat');

        $name = $vacancy->jurisdiction?->name ?? __('Unknown jurisdiction');

        return $who !== null
            ? __(':name legislature · :seat, :who', ['name' => $name, 'seat' => $seat, 'who' => $who])
            : __(':name legislature · :seat', ['name' => $name, 'seat' => $seat]);
    }

    private function raceLabel(ElectionRace $race): string
    {
        $jurisdiction = $race->jurisdiction?->name ?? __('Race');

        if ($race->isAtLarge()) {
            return trans_choice('{1} :jurisdiction at-large, :seats seat|[2,*] :jurisdiction at-large, :seats seats', (int) $race->seats, ['jurisdiction' => $jurisdiction, 'seats' => $race->seats]);
        }

        $number = $race->district?->district_number;

        return $number !== null
            ? trans_choice('{1} :jurisdiction, district :number · :seats seat|[2,*] :jurisdiction, district :number · :seats seats', (int) $race->seats, ['jurisdiction' => $jurisdiction, 'number' => $number, 'seats' => $race->seats])
            : trans_choice('{1} :jurisdiction, :seats seat|[2,*] :jurisdiction, :seats seats', (int) $race->seats, ['jurisdiction' => $jurisdiction, 'seats' => $race->seats]);
    }
}
