<?php

namespace App\Http\Controllers\Judiciary;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\CourtCase;
use App\Models\Judiciary;
use App\Services\RoleService;
use App\Support\SurfaceMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-E3 — Judiciary/Docket (PHASE_E_DESIGN_frontend.md §B.2; surface
 * judiciary/case-docket).
 *
 *   GET  /judiciaries/{judiciary}/docket — the public case docket for ONE
 *        court: open-case stats by kind, the filterable case list (each case
 *        links to case-detail, or constitutional-challenge for an Art. IV §5
 *        case), the F-IND-017 filing composer (claimed scale + claimed
 *        severity), and the reference cards for the other entry points
 *        (F-IND-016, F-ADV-001) and what the court does next (F-JDG-001).
 *   POST /judiciaries/{judiciary}/cases — F-IND-017 (engine): a civil /
 *        criminal / administrative filing. The court classifies justiciability
 *        and severity at acceptance (F-JDG-001) — the claimed values are
 *        inputs, never the panel size.
 *
 * PUBLIC READ (Art. II §2 — Judicial proceedings are public record). The
 * docket renders for any authenticated resident; filing gates by derived
 * role (R-03 / R-21) via `can.fileCase` + the engine 422 — never a page 403
 * (the CandidacyRegistration posture). Every panel summary / severity here is
 * a row snapshot; the court owns the classification arithmetic, this
 * controller reads rows and opens the filing door.
 */
class DocketController extends Controller
{
    /** kind value → the display label + the surface a case of that kind links to. */
    private function kindDisplay(): array
    {
        return [
            CourtCase::KIND_CONSTITUTIONAL => __('Constitutional challenge'),
            CourtCase::KIND_CIVIL => __('Civil'),
            CourtCase::KIND_CRIMINAL => __('Criminal'),
            CourtCase::KIND_ADMINISTRATIVE => __('Administrative'),
            // Lane court-paths.
            CourtCase::KIND_ORDER_REVIEW => __('Executive order review'),
            CourtCase::KIND_ORG_DISSOLUTION => __('Organization dissolution'),
        ];
    }

    /** court_severity (or claimed_severity) value → display label. */
    private function severityDisplay(): array
    {
        return [
            CourtCase::SEVERITY_MINOR => __('Minor'),
            CourtCase::SEVERITY_MODERATE => __('Moderate'),
            CourtCase::SEVERITY_SERIOUS => __('Serious'),
            CourtCase::SEVERITY_CONSTITUTIONAL_MAJOR => __('Major constitutional question'),
        ];
    }

    /** adm_level → the natural level label (mirrors Jurisdiction::adm_label). */
    private function admLabels(): array
    {
        return [
            0 => __('World'),
            1 => __('Country / Territory'),
            2 => __('State / Province / Region'),
            3 => __('County / District'),
            4 => __('Municipality / City'),
            5 => __('Borough / Township'),
            6 => __('Neighbourhood / Ward'),
        ];
    }

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly RoleService $roles,
    ) {}

    // =========================================================================
    // GET /judiciaries/{judiciary}/docket
    // =========================================================================

    public function index(Request $request, Judiciary $judiciary): Response
    {
        $judiciary->loadMissing('jurisdiction');

        $cases = CourtCase::query()
            ->where('judiciary_id', $judiciary->id)
            ->with(['panel', 'jurisdiction:id,name'])
            ->orderByDesc('created_at')
            ->get();

        $associations = $request->user() !== null ? $this->roles->associationsFor($request->user()) : [];
        $isAssociated = $associations !== [];

        return Inertia::render('Judiciary/CaseDocket', [
            'surface' => SurfaceMeta::for('judiciary/case-docket'),
            'judiciary' => $this->judiciaryHeader($judiciary),
            'stats' => $this->stats($cases),
            'cases' => $this->caseRows($cases),
            'machine' => config('cga.state_machines.case', []),
            'filters' => [
                'kinds' => array_values($this->kindDisplay()),
            ],
            'filingForm' => [
                'kinds' => [
                    ['value' => CourtCase::KIND_CIVIL, 'label' => __('Civil')],
                    ['value' => CourtCase::KIND_CRIMINAL, 'label' => __('Criminal complaint')],
                    ['value' => CourtCase::KIND_ADMINISTRATIVE, 'label' => __('Administrative')],
                ],
                'scales' => $this->scaleOptions($associations, $judiciary),
                'severities' => [
                    ['value' => CourtCase::SEVERITY_MINOR, 'label' => __('Minor')],
                    ['value' => CourtCase::SEVERITY_MODERATE, 'label' => __('Moderate')],
                    ['value' => CourtCase::SEVERITY_SERIOUS, 'label' => __('Serious')],
                ],
            ],
            'isAssociated' => $isAssociated,
            // Lane court-paths: a dissolved court shows why it takes no new cases.
            'closedNotice' => $judiciary->status === Judiciary::STATUS_DISSOLVED
                ? __('This court was dissolved. It takes no new cases.')
                : null,
            'can' => [
                // Filing is association-only (Art. I). The engine is the
                // boundary — this only decides whether the form renders enabled
                // or whether the residency CTA shows instead.
                'fileCase' => $request->user() !== null && $isAssociated
                    && $judiciary->status !== Judiciary::STATUS_DISSOLVED,
            ],
        ]);
    }

    // =========================================================================
    // GET /judiciary/docket — the viewer's WHOLE-CHAIN aggregate docket
    // =========================================================================

    /**
     * The per-viewer docket that spans EVERY court in the viewer's jurisdiction
     * chain (plus any court they are seated on). This replaces the old resolver
     * behaviour, which collapsed to a single court and 302'd to /civic when the
     * chain held no court — a fresh resident with no seated court would be
     * bounced away from their own docket. Now the page always renders: cases
     * from every court in the chain, each row stamped with which court it sits
     * on, and an honest empty state when no court has formed yet.
     *
     * The ancestor sweep is already materialised in residency_confirmations
     * (RoleService::associationsFor), so the chain is a flat set — no runtime CTE.
     * This is a READ aggregate: filing needs a single court, so the composer is
     * hidden here and each listed court links to its own docket to file.
     */
    public function mine(Request $request): Response
    {
        $user = $request->user();
        $associations = $user !== null ? $this->roles->associationsFor($user) : [];
        $chainJurisdictionIds = array_map(static fn ($a) => (string) $a['id'], $associations);

        $seatedIds = $user === null ? [] : DB::table('judicial_seats')
            ->where('user_id', (string) $user->getKey())
            ->where('status', 'seated')
            ->whereNull('deleted_at')
            ->distinct()
            ->pluck('judiciary_id')
            ->map('strval')
            ->all();

        $courts = collect();

        // Guard the empty case: an unfiltered where() closure would match EVERY
        // court, so only query when the viewer actually has a chain or a seat.
        if ($chainJurisdictionIds !== [] || $seatedIds !== []) {
            $courts = Judiciary::query()
                ->where(function ($q) use ($chainJurisdictionIds, $seatedIds) {
                    if ($chainJurisdictionIds !== []) {
                        $q->whereIn('jurisdiction_id', $chainJurisdictionIds);
                    }
                    if ($seatedIds !== []) {
                        $q->orWhereIn('id', $seatedIds);
                    }
                })
                ->where('status', '!=', Judiciary::STATUS_FORMING)
                ->whereNull('deleted_at')
                ->with('jurisdiction:id,name,slug,adm_level')
                ->get();
        }

        $judiciaryIds = $courts->pluck('id')->map('strval')->all();

        $cases = $judiciaryIds === [] ? collect() : CourtCase::query()
            ->whereIn('judiciary_id', $judiciaryIds)
            ->with(['panel', 'jurisdiction:id,name'])
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Judiciary/CaseDocket', [
            'surface' => SurfaceMeta::for('judiciary/case-docket'),
            // A synthetic chain header — no single court owns this aggregate.
            'judiciary' => [
                'id' => null,
                'name' => __('your courts'),
                'jurisdiction' => null,
                'home_href' => '/judiciary/docket',
                'challenges_href' => '/constitutional-challenges',
            ],
            'aggregate' => true,
            'courts' => $courts
                ->sortBy(fn (Judiciary $j) => $j->jurisdiction?->adm_level ?? 99)
                ->map(fn (Judiciary $j) => [
                    'id' => (string) $j->id,
                    'name' => $j->court_name ?? __(':name judiciary', ['name' => $j->jurisdiction?->name ?? __('Court')]),
                    'href' => "/judiciaries/{$j->id}/docket",
                ])->values()->all(),
            'stats' => $this->stats($cases),
            'cases' => $this->caseRows($cases),
            'machine' => config('cga.state_machines.case', []),
            'filters' => ['kinds' => array_values($this->kindDisplay())],
            'filingForm' => ['kinds' => [], 'scales' => [], 'severities' => []],
            'isAssociated' => $associations !== [],
            'can' => ['fileCase' => false],
        ]);
    }

    // =========================================================================
    // POST /judiciaries/{judiciary}/cases — F-IND-017
    // =========================================================================

    /**
     * F-IND-017 — open a civil/criminal/administrative case. The court
     * classifies justiciability + severity at acceptance (F-JDG-001); the
     * claimed values ride only as the filer's claim. A ConstitutionalViolation
     * (e.g. the double-jeopardy bar, or a court that is not yet hearing cases)
     * surfaces as errors.constitution through the global handler.
     */
    public function store(Request $request, Judiciary $judiciary): RedirectResponse
    {
        $scaleId = (string) $request->input('jurisdiction_id', (string) $judiciary->jurisdiction_id);

        // The same docket endpoint serves the resident's own filing (F-IND-017)
        // and an advocate opening a case ON BEHALF OF a client (F-ADV-001, R-21).
        if ((string) $request->input('form_id') === 'F-ADV-001') {
            $client = trim((string) $request->input('client', ''));
            $clientId = \App\Models\User::query()
                ->where(fn ($q) => $q->whereRaw('lower(name) = ?', [mb_strtolower($client)])->orWhere('email', $client))
                ->value('id');

            if ($clientId === null) {
                return back()->withErrors([
                    'constitution' => __('A case filing names the client by registered name or email. ":client" did not match a resident.', ['client' => $client]),
                ]);
            }

            $this->engine->file('F-ADV-001', $request->user(), [
                'judiciary_id' => (string) $judiciary->id,
                'jurisdiction_id' => $scaleId,
                'filed_on_behalf_of_user_id' => (string) $clientId,
                'kind' => (string) $request->input('kind', 'civil'),
                'title' => (string) $request->input('title', ''),
                'statement_of_claim' => (string) $request->input('statement_of_claim', ''),
                'claimed_severity' => (string) $request->input('claimed_severity', ''),
            ]);

            return back()->with(
                'status',
                __('Case filed on behalf of your client. A docket number is assigned (Art. IV §4).')
            );
        }

        $this->engine->file('F-IND-017', $request->user(), [
            'judiciary_id' => (string) $judiciary->id,
            'jurisdiction_id' => $scaleId,
            'kind' => (string) $request->input('kind', ''),
            'title' => (string) $request->input('title', ''),
            'statement_of_claim' => (string) $request->input('statement_of_claim', ''),
            'claimed_severity' => (string) $request->input('claimed_severity', ''),
        ] + array_filter([
            // Lane court-paths: the order or the organization a court-path case names.
            'executive_order_id' => $request->filled('executive_order_id') ? (string) $request->input('executive_order_id') : null,
            'organization_id' => $request->filled('organization_id') ? (string) $request->input('organization_id') : null,
        ], fn ($v) => $v !== null));

        return back()->with(
            'status',
            __('Filing accepted for review. A docket number is assigned. The court will classify justiciability and severity, then assign a panel with conflict screening (Art. IV §4).')
        );
    }

    // =========================================================================
    // Props assembly
    // =========================================================================

    /** @return array<string, mixed> */
    private function judiciaryHeader(Judiciary $judiciary): array
    {
        $jurisdiction = $judiciary->jurisdiction;

        return [
            'id' => (string) $judiciary->id,
            'name' => $judiciary->court_name
                ?? ($jurisdiction !== null ? __(':name judiciary', ['name' => $jurisdiction->name]) : __('Judiciary')),
            'jurisdiction' => $jurisdiction !== null ? [
                'id' => (string) $jurisdiction->id,
                'name' => $jurisdiction->name,
                'href' => '/jurisdictions/'.($jurisdiction->slug ?? $jurisdiction->id),
            ] : null,
            'home_href' => "/judiciaries/{$judiciary->id}",
            'challenges_href' => "/judiciaries/{$judiciary->id}/challenges",
        ];
    }

    /**
     * Open-case counts overall and by kind (row counts, never recomputed
     * downstream). An "open" case is any non-terminal case on this docket.
     *
     * @param  \Illuminate\Support\Collection<int, CourtCase>  $cases
     * @return array{open: int, by_kind: array<string, int>}
     */
    private function stats($cases): array
    {
        $open = $cases->whereNotIn('status', CourtCase::TERMINAL_STATUSES);

        return [
            'open' => $open->count(),
            'by_kind' => [
                'constitutional' => $open->where('kind', CourtCase::KIND_CONSTITUTIONAL)->count(),
                'civil' => $open->where('kind', CourtCase::KIND_CIVIL)->count(),
                'criminal' => $open->where('kind', CourtCase::KIND_CRIMINAL)->count(),
                'administrative' => $open->where('kind', CourtCase::KIND_ADMINISTRATIVE)->count(),
            ],
        ];
    }

    /**
     * The docket rows. Each case links to its detail surface (case-detail, or
     * constitutional-challenge for an Art. IV §5 case). The panel summary is
     * read off the seated `panels` row — engine snapshot, never derived from
     * severity here.
     *
     * @param  \Illuminate\Support\Collection<int, CourtCase>  $cases
     * @return list<array<string, mixed>>
     */
    private function caseRows($cases): array
    {
        $courtName = fn (CourtCase $case) => $case->jurisdiction?->name !== null
            ? __(':name court', ['name' => $case->jurisdiction->name])
            : __('court');

        // Work row W-1058: the status as a reader sees it, one bounded read for the page.
        $shown = \App\Services\Judiciary\CaseStanding::shown($cases->mapWithKeys(fn (CourtCase $case) => [(string) $case->id => (string) $case->status])->all());

        return $cases->map(function (CourtCase $case) use ($courtName, $shown) {
            $isConstitutional = $case->kind === CourtCase::KIND_CONSTITUTIONAL;

            return [
                'id' => (string) $case->id,
                'docket_no' => $case->docket_no,
                'title' => $case->title,
                'kind' => $this->kindDisplay()[$case->kind] ?? ucfirst((string) $case->kind),
                'court' => ['name' => $courtName($case)],
                'panel' => ['summary' => $this->panelSummary($case)],
                'severity' => $this->severityLabel($case),
                'state' => $shown[(string) $case->id] ?? $case->status,
                'filed_via' => $case->filed_via_form,
                'double_jeopardy_note' => $case->kind === CourtCase::KIND_CRIMINAL
                    ? ($case->double_jeopardy_locked
                        ? __('double-jeopardy flag locked · Art. II §8')
                        : __('criminal: will carry the double-jeopardy flag · Art. II §8'))
                    : null,
                // Art. IV §5 cases route to the challenge tracker; everything
                // else to the case-detail lifecycle.
                'href' => $isConstitutional
                    ? "/judiciaries/{$case->judiciary_id}/challenges"
                    : "/cases/{$case->id}",
            ];
        })->values()->all();
    }

    /**
     * The panel column — the seated bench snapshot, or "Pending acceptance"
     * before the court accepts + panels the case. Never computed from severity.
     */
    private function panelSummary(CourtCase $case): string
    {
        $panel = $case->panel;

        if ($panel === null) {
            return __('Pending acceptance');
        }

        if ($panel->is_en_banc) {
            return __('Full court');
        }

        return $case->jury_entitled
            ? trans_choice('{1} :size judge + jury|[2,*] :size judges + jury', (int) $panel->size, ['size' => (int) $panel->size])
            : trans_choice('{1} :size judge|[2,*] :size judges', (int) $panel->size, ['size' => (int) $panel->size]);
    }

    /** Severity label — the court's classification once accepted, else the claim. */
    private function severityLabel(CourtCase $case): string
    {
        if ($case->court_severity !== null) {
            return $this->severityDisplay()[$case->court_severity] ?? ucfirst((string) $case->court_severity);
        }

        if ($case->claimed_severity !== null) {
            $label = $this->severityDisplay()[$case->claimed_severity] ?? ucfirst((string) $case->claimed_severity);

            return __(':label (claimed)', ['label' => $label]);
        }

        return __('Pending classification');
    }

    /**
     * The claimed-scale options: the viewer's jurisdiction chain with natural
     * level labels (the jurisdiction whose law the case arises under, so the
     * right court level hears it). Falls back to this court's own jurisdiction
     * for an unassociated/anonymous reader.
     *
     * @param  list<array{id: string, name: string, adm_level: int}>  $associations
     * @return list<array{value: string, label: string}>
     */
    private function scaleOptions(array $associations, Judiciary $judiciary): array
    {
        if ($associations === [] && $judiciary->jurisdiction !== null) {
            $j = $judiciary->jurisdiction;

            return [[
                'value' => (string) $j->id,
                'label' => __(':name (:level)', ['name' => $j->name, 'level' => $this->admLabel((int) $j->adm_level)]),
            ]];
        }

        return array_map(fn (array $a) => [
            'value' => (string) $a['id'],
            'label' => __(':name (:level)', ['name' => $a['name'], 'level' => $this->admLabel((int) $a['adm_level'])]),
        ], $associations);
    }

    private function admLabel(int $level): string
    {
        return $this->admLabels()[$level] ?? __('Jurisdiction (Level :level)', ['level' => $level]);
    }
}
