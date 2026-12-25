<?php

namespace App\Http\Controllers\Judiciary;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\Advocate;
use App\Models\CourtCase;
use App\Models\Judiciary;
use App\Models\User;
use App\Support\AdvocateCaseDirectory;
use App\Support\SurfaceMeta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-E4 — Advocate console (PHASE_E_DESIGN_frontend.md §B.5; surface
 * judiciary/advocate-console).
 *
 *   GET /judiciary/advocate — the per-viewer advocate dashboard: the
 *       F-IND-015 registration card (R-21 bar entry), the viewer's own cases
 *       filed via F-ADV-001, the F-ADV-001..004 composer (case filing /
 *       motion / evidence / brief), and the append-only recent-filings log.
 *
 * Per-viewer surface — NOT court-scoped (the resolver binds /judiciary/advocate
 * to the R-21 viewer; like a personal dashboard, mirroring how
 * ExecutiveResolverController routes /executive/reporting to the holder).
 *
 * PUBLIC-READ posture (Art. II §2): the four-instrument explainer + the
 * registration form render for ANY associated resident — registration is open
 * to any R-03 (Art. I; F-IND-015). The viewer's own case list + filings are
 * the viewer's own R-21 record. Actions gate by role via `can.*` + engine 422,
 * never a page 403 — every POST runs through ConstitutionalEngine::file (the
 * global handler renders ConstitutionalViolation as errors.constitution).
 */
class AdvocateController extends Controller
{
    /** F-ADV form → the human label + the per-type composer hint (mockup verbatim). */
    private function filingTypes(): array
    {
        return [
            'F-ADV-001' => [
                'label' => __('Case filing: on behalf of client'),
                'hint' => __('Your client retains you; the retainer is recorded with the filing.'),
            ],
            'F-ADV-002' => [
                'label' => __('Motion filing'),
                'hint' => __('Motions are ruled on with written reasons, on the public record.'),
            ],
            'F-ADV-003' => [
                'label' => __('Evidence submission'),
                'hint' => __('Evidence attaches to the case’s open docket.'),
            ],
            'F-ADV-004' => [
                'label' => __('Brief / argument filing'),
                'hint' => __('Briefs are accepted until deliberation begins.'),
            ],
        ];
    }

    /** case.status → the human display state + the NEXT-ACTION line (mockup verbatim). */
    private function stateLabels(): array
    {
        return [
            CourtCase::STATUS_FILED => [__('Filed'), 'neutral', __('Awaiting acceptance and panel assignment')],
            CourtCase::STATUS_ACCEPTED => [__('Accepted'), 'info', __('Accepted. Panel assignment with conflict screening is next')],
            CourtCase::STATUS_PANELED => [__('Paneled'), 'info', __('Panel seated, motions and evidence accepted')],
            CourtCase::STATUS_JURY_EMPANELED => [__('Jury selection'), 'info', __('Voir dire under way: challenge motions only')],
            CourtCase::STATUS_HEARD => [__('Evidence docket'), 'info', __('Evidence docket open, submissions accepted')],
            CourtCase::STATUS_DELIBERATION => [__('Deliberation'), 'neutral', __('In deliberation: no filings accepted; await judgement')],
            CourtCase::STATUS_DECIDED => [__('Decided'), 'success', __('Judgement entered. Opinions and sentencing follow (court action)')],
            CourtCase::STATUS_SENTENCED => [__('Sentenced'), 'success', __('Sentenced: the order is on the public record')],
            CourtCase::STATUS_CLOSED => [__('Closed'), 'neutral', __('Closed: no further filings')],
            CourtCase::STATUS_DISMISSED => [__('Dismissed'), 'neutral', __('Dismissed: no further filings')],
            CourtCase::STATUS_APPEALED => [__('Appealed'), 'warning', __('Appealed: re-enters the lifecycle at a wider panel')],
            CourtCase::STATUS_VERDICT_STANDS => [__('Verdict stands'), 'success', __('Verdict stands: the appeal ended and the verdict is in force')],
        ];
    }

    public function __construct(private readonly ConstitutionalEngine $engine) {}

    /**
     * F-IND-015 — register with a court as an advocate. The bar is open to any
     * associated resident (R-03; Art. I); the engine re-checks association and
     * names the court (judiciary_id).
     */
    public function register(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->engine->file('F-IND-015', $request->user(), [
            'judiciary_id' => (string) $request->input('judiciary_id', ''),
            'qualifications_note' => (string) $request->input('qualifications_note', ''),
        ]);

        return back()->with(
            'status',
            __('Registered as an advocate. Your bar record is on file (Art. IV §4).')
        );
    }

    public function show(Request $request): Response
    {
        $user = $request->user();

        $advocate = $user !== null ? $this->viewerAdvocate($user) : null;

        $context = $advocate === null && $user !== null
            ? $this->registrationContext($user)
            : ['targetId' => null, 'prerequisites' => null, 'practiceOptions' => []];
        $history = null;
        $historyPage = function () use (&$history, $request, $advocate) {
            return $history ??= (new \App\Support\CivicHistoryDirectory)->page($request, 'filings', $advocate === null ? null : (string) $advocate->id, '/judiciary/advocate');
        };
        $casePages = [];
        $casePage = function (string $kind) use (&$casePages, $request, $advocate) {
            return $casePages[$kind] ??= (new AdvocateCaseDirectory)->page($request, $advocate === null ? null : (string) $advocate->id, $kind);
        };

        return Inertia::render('Judiciary/AdvocateConsole', [
            'surface' => SurfaceMeta::for('judiciary/advocate-console'),
            'advocate' => fn () => $this->advocateProps($advocate),
            'myCases' => fn () => $this->myCaseRows($casePage('roster')['cases']),
            'case_pages' => fn () => $casePage('roster')['pagination'],
            'filings' => fn () => $historyPage()['records'],
            'filing_pages' => fn () => $historyPage()['pagination'],
            'composer' => fn () => $this->composerProps(),
            'composer_cases' => Inertia::optional(fn () => $casePage('composer')['cases']->map(fn (CourtCase $case) => [
                'id' => (string) $case->id, 'title' => $case->title, 'docket_no' => $case->docket_no,
                'status' => $case->status, 'state' => $this->stateLabels()[$case->status][0] ?? \App\Support\StatusWords::word((string) $case->status), 'href' => $case->shortPath(), // lane qr-short-links: the short address
            ])->all()),
            'composer_case_pages' => Inertia::optional(fn () => $casePage('composer')['pagination']),
            'registerTargetId' => $context['targetId'],
            // The mockup's prerequisites checklist + jurisdiction-of-practice
            // selector, both built from the SAME join that used to be collapsed
            // to a single ->value('j.id'). null for an already-registered viewer.
            'prerequisites' => $context['prerequisites'],
            'practiceOptions' => $context['practiceOptions'],
            'can' => [
                'register' => $user !== null && $advocate === null,
                'file' => $advocate !== null,
                'isRegistered' => $advocate !== null,
            ],
        ]);
    }

    // -------------------------------------------------------------------------

    /** The viewer's single registered advocate row (the deepest/first one), or null. */
    private function viewerAdvocate(User $user): ?Advocate
    {
        return Advocate::query()
            ->with('judiciary:id,court_name,jurisdiction_id')
            ->where('user_id', (string) $user->getKey())
            ->where('status', Advocate::STATUS_REGISTERED)
            ->whereNull('deleted_at')
            ->orderByDesc('registered_at')
            ->first();
    }

    /** @return array<string, mixed>|null */
    private function advocateProps(?Advocate $advocate): ?array
    {
        if ($advocate === null) {
            return null;
        }

        $courtName = $advocate->judiciary?->court_name;

        return [
            'id' => (string) $advocate->id,
            'is_registered' => true,
            'persona' => ['name' => $this->displayName($advocate->user)],
            'granted_at' => $advocate->registered_at?->toIso8601String(),
            'judiciary' => [
                'id' => (string) $advocate->judiciary_id,
                'name' => $courtName ?? __('this court'),
                'href' => "/judiciaries/{$advocate->judiciary_id}",
            ],
            'practice_scope' => $courtName !== null
                ? __('every court of :court and its constituent counties', ['court' => $courtName])
                : __('every court of this judiciary and its constituent counties'),
        ];
    }

    /**
     * The viewer's cases — those they filed on behalf of a client (F-ADV-001),
     * in the directory's title/docket order. Panel size + en-banc are ENGINE
     * snapshots read off the panel row, never recomputed.
     *
     * @return list<array<string, mixed>>
     */
    private function myCaseRows(\Illuminate\Support\Collection $cases): array
    {
        // Work row W-1058: the status as a reader sees it.
        $shown = \App\Services\Judiciary\CaseStanding::shown($cases->mapWithKeys(fn (CourtCase $case) => [(string) $case->id => (string) $case->status])->all());

        return $cases->map(function (CourtCase $case) use ($shown) {
            $status = $shown[(string) $case->id] ?? (string) $case->status;
            [$stateLabel, $stateTone, $nextAction] = $this->stateLabels()[$status]
                ?? [\App\Support\StatusWords::word($status), 'neutral', __('Awaiting court action')];

            return [
                'id' => (string) $case->id,
                'docket_no' => $case->docket_no,
                'title' => $case->title,
                'kind' => \App\Support\CodeWords::of((string) $case->kind, true),
                'court' => $case->judiciary?->court_name ?? '—',
                'panel' => $this->panelSummary($case),
                'state' => $stateLabel,
                'state_tone' => $stateTone,
                'next_action' => $nextAction,
                'href' => "/cases/{$case->id}",
            ];
        })->values()->all();
    }

    /** A human panel summary read off the ENGINE-owned panel row (never computed here). */
    private function panelSummary(CourtCase $case): string
    {
        $panel = $case->panel;

        if ($panel === null) {
            return __('Pending acceptance');
        }

        if ($panel->is_en_banc) {
            return trans_choice('{1} Full court: all :size judge|[2,*] Full court: all :size judges', (int) $panel->size, ['size' => $panel->size]);
        }

        return $case->jury_entitled
            ? trans_choice('{1} :size judge + jury|[2,*] :size judges + jury', (int) $panel->size, ['size' => $panel->size])
            : trans_choice('{1} :size judge|[2,*] :size judges', (int) $panel->size, ['size' => $panel->size]);
    }

    /**
     * The filing types and hints are lightweight. Existing-case choices use
     * separate optional Inertia props so a new-case draft loads no case roster.
     *
     * @return array<string, mixed>
     */
    private function composerProps(): array
    {
        $types = [];
        foreach ($this->filingTypes() as $id => $meta) {
            $types[] = ['id' => $id, 'label' => $meta['label'], 'hint' => $meta['hint']];
        }

        return [
            'types' => $types,
            // Work row W-0936: the forms that take a photo or a file, and the most bytes of one file on this box.
            'files' => [
                'forms' => \App\Services\Judiciary\FilingAttachments::FORMS,
                'max_bytes' => app(\App\Services\Judiciary\FilingAttachments::class)->maxBytes(),
            ],
        ];
    }

    /**
     * For an unregistered viewer: the judiciary they would register with — the
     * deepest associated jurisdiction's judiciary (public read; the same
     * orderByDesc(adm_level) pattern the resolver uses). The F-IND-015 form
     * needs a judiciary_id; the engine re-checks association (Art. I).
     */
    /**
     * The mockup's registration screen — prerequisites checklist, a
     * jurisdiction-of-practice selector, and the default target — all from ONE
     * join over the courts in the viewer's association chain. This used to be
     * collapsed to a single `->value('j.id')`, discarding every fact the
     * checklist and the selector need.
     *
     * A court "operates" only in an OPERATING_STATUS (appointed | elected); a
     * forming/creating/converting court exists but cannot yet take a
     * registration, and the checklist says so rather than silently offering it.
     * Courts the viewer is already registered with are dropped from the options
     * (AdvocateService::register refuses a duplicate). The default target is the
     * most-senior operating court, falling back to the most-senior court that
     * exists so the checklist can still explain a not-yet-operating one.
     *
     * @return array{targetId: ?string, prerequisites: ?array, practiceOptions: list<array>}
     */
    private function registrationContext(User $user): array
    {
        $userId = (string) $user->getKey();

        $registeredWith = Advocate::query()
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->pluck('judiciary_id')
            ->map('strval')
            ->all();

        // Every court in the chain, most-senior jurisdiction first.
        $courts = DB::table('residency_confirmations as rc')
            ->join('judiciaries as j', 'j.jurisdiction_id', '=', 'rc.jurisdiction_id')
            ->join('jurisdictions as ju', 'ju.id', '=', 'rc.jurisdiction_id')
            ->where('rc.user_id', $userId)
            ->where('rc.is_active', true)
            ->whereNull('j.deleted_at')
            ->whereNot('j.status', Judiciary::STATUS_DISSOLVED)
            ->whereNull('ju.deleted_at')
            ->orderByDesc('ju.adm_level')
            ->get(['j.id', 'j.court_name', 'j.type', 'j.status', 'ju.name as jurisdiction', 'ju.adm_level'])
            ->map(fn ($r) => [
                'id' => (string) $r->id,
                'court_name' => $r->court_name,
                'jurisdiction' => $r->jurisdiction,
                'adm_level' => $r->adm_level,
                'type' => $r->type,
                'status' => $r->status,
                'operating' => in_array($r->status, Judiciary::OPERATING_STATUSES, true),
            ]);

        // The residency prerequisite: the most-senior jurisdiction the viewer is
        // confirmed in (met whenever they have any active confirmation at all).
        $home = DB::table('residency_confirmations as rc')
            ->join('jurisdictions as ju', 'ju.id', '=', 'rc.jurisdiction_id')
            ->where('rc.user_id', $userId)
            ->where('rc.is_active', true)
            ->whereNull('ju.deleted_at')
            ->orderByDesc('ju.adm_level')
            ->first(['ju.name', 'ju.adm_level']);

        // Options exclude courts already registered with (a duplicate is refused).
        $options = $courts->reject(fn ($c) => in_array($c['id'], $registeredWith, true))->values();

        $default = $options->firstWhere('operating', true) ?? $options->first();
        $checklistCourt = $default ?? $courts->firstWhere('operating', true) ?? $courts->first();

        return [
            'targetId' => $default['id'] ?? null,
            'prerequisites' => [
                'judiciary' => $checklistCourt === null
                    ? ['met' => false, 'court_name' => null, 'jurisdiction' => null, 'adm_level' => null, 'type' => null, 'status' => null, 'operating' => false]
                    : [
                        'met' => (bool) $checklistCourt['operating'],
                        'court_name' => $checklistCourt['court_name'],
                        'jurisdiction' => $checklistCourt['jurisdiction'],
                        'adm_level' => $checklistCourt['adm_level'],
                        'type' => $checklistCourt['type'],
                        'status' => $checklistCourt['status'],
                        'operating' => (bool) $checklistCourt['operating'],
                    ],
                'residency' => [
                    'met' => $home !== null,
                    'name' => $home->name ?? null,
                    'adm_level' => $home->adm_level ?? null,
                ],
            ],
            'practiceOptions' => $options->all(),
        ];
    }

    private function displayName(?User $user): string
    {
        if ($user === null) {
            return __('you');
        }

        return $user->display_name ?? $user->name ?? __('you');
    }
}
