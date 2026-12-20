<?php

namespace App\Http\Controllers\Executive;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Forms\Support\ExecutiveActor;
use App\Http\Controllers\Controller;
use App\Models\Appropriation;
use App\Models\Department;
use App\Models\EmergencyPower;
use App\Models\Executive;
use App\Models\ExecutiveInvestigation;
use App\Models\ExecutiveMember;
use App\Models\ExecutiveOrder;
use App\Models\GrantApplication;
use App\Models\Law;
use App\Models\Organization;
use App\Models\PolicyProposal;
use App\Models\PublicRecord;
use App\Services\Executive\GrantService;
use App\Support\SurfaceMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-D4 — Executive/Actions (PHASE_D_DESIGN_frontend.md §B.5; surface
 * executive/executive-actions) — THE order-rejection exit surface.
 *
 *   GET  /executives/{executive}/actions — the hardened scope-validation
 *        rails banner, the order register (issued + rejected_pre_issuance
 *        rows — rejections ARE public record), policy proposals,
 *        investigations, and grants/appropriations.
 *
 * POSTs (all public-read, composer gated R-14/15/16 of THIS executive):
 *   /executives/{e}/orders          — F-EXE-005 (engine; preflight scope
 *        validation persists the rejected_pre_issuance row + record BEFORE
 *        the 422 — exit criterion 1: the rejection surfaces verbatim and
 *        the row appears at the TOP of the register).
 *   /executives/{e}/policy-proposals — F-EXE-002 (engine).
 *   /executives/{e}/investigations   — F-EXE-004 (engine).
 *   /appropriations/{a}/applications  — GrantService::apply (a direct
 *        service call: no F-* form exists for an application; the
 *        ConstitutionalViolation it may throw surfaces as 422 through the
 *        global handler, the same as any engine filing).
 *
 * Every threshold/seat/`remaining` here is a row snapshot — the engine
 * owns the arithmetic (ExecutiveOrderService preflight, GrantService FOR
 * UPDATE). This controller only reads rows and opens the door.
 */
class ExecutiveActionController extends Controller
{
    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly GrantService $grants,
    ) {}

    // =========================================================================
    // GET /executives/{executive}/actions
    // =========================================================================

    public function index(Request $request, Executive $executive): Response
    {
        $executive->loadMissing('jurisdiction', 'delegationLaw');

        $viewerMember = $this->viewerMember($executive, $request->user());
        $isPrincipal = $viewerMember !== null && $viewerMember->role === ExecutiveMember::ROLE_PRINCIPAL;

        $departments = Department::query()
            ->where('executive_id', $executive->id)
            ->whereNot('status', Department::STATUS_DISSOLVED)
            ->orderBy('name')
            ->get();

        $canCompose = $isPrincipal && in_array(
            $executive->status,
            [Executive::STATUS_DELEGATED, Executive::STATUS_ELECTED],
            true
        );

        return Inertia::render('Executive/Actions', [
            'surface' => SurfaceMeta::for('executive/executive-actions'),
            'executive' => $this->executiveHeader($executive),
            'orderMachine' => $this->orderMachine(),
            'scopeBanner' => $this->scopeBanner($executive),
            'orders' => $this->orderRows($executive, $request->user()),
            'orderForm' => [
                'departmentOptions' => $departments
                    ->map(fn (Department $d) => ['id' => (string) $d->id, 'name' => $d->name])
                    ->values()
                    ->all(),
                'enablingOptions' => $this->enablingOptions($executive),
            ],
            'proposals' => $this->proposalRows($executive),
            'investigations' => $this->investigationRows($executive),
            'appropriations' => $this->appropriationRows($executive),
            'applications' => $this->applicationRows($executive),
            'grantForm' => [
                // The applicant is found by name with a search-as-you-type lookup, never a preloaded list.
                'lookupUrl' => '/executives/'.$executive->id.'/organization-lookup',
                'minChars' => \App\Support\GrantApplicantLookup::MIN_CHARS,
            ],
            'can' => [
                'issueOrder' => $canCompose,
                'propose' => $canCompose,
                'investigate' => $canCompose,
                'administerGrants' => $isPrincipal && $viewerMember?->status === ExecutiveMember::STATUS_SEATED,
            ],
        ]);
    }

    // =========================================================================
    // POSTs
    // =========================================================================

    /**
     * F-EXE-005 — issue an order. On an out-of-scope order the engine's
     * validator stage (ExecutiveOrderService::preflight) has already
     * committed the rejected_pre_issuance row + its public record before
     * rethrowing; the 422 surfaces as errors.constitution (the citation
     * verbatim) and the rejected row reloads at the top of the register.
     */
    public function storeOrder(Request $request, Executive $executive): RedirectResponse
    {
        // The pre-issuance check (ExecutiveOrderService::preflight, the validator stage) reads the
        // issuing seat from the payload. The seat is the signed-in person's own seat on THIS
        // executive, found here (ExecutiveActor::seatOf), never taken from the request. No seat:
        // no member id, and the check refuses the filing.
        $seat = $request->user() !== null ? ExecutiveActor::seatOf((string) $request->user()->getKey(), (string) $executive->id) : null;

        $this->engine->file('F-EXE-005', $request->user(), [
            'action' => 'issue',
            'executive_id' => (string) $executive->id,
            'issued_by_member_id' => $seat !== null ? (string) $seat->id : null,
            'jurisdiction_id' => (string) $executive->jurisdiction_id,
            'department_id' => $request->input('department_id') ?: null,
            'title' => (string) $request->input('title', ''),
            'body' => (string) $request->input('body', ''),
            'enabling_type' => (string) $request->input('enabling_type', ''),
            'enabling_id' => (string) $request->input('enabling_id', ''),
            'target_domain' => (string) $request->input('target_domain', ''),
        ]);

        return back()->with(
            'status',
            __('Order issued: scope validated pre-issuance; judicially reviewable at any time (Art. IV §5).')
        );
    }

    /** F-EXE-002 — propose a policy; the department BOARD decides. */
    public function storeProposal(Request $request, Executive $executive): RedirectResponse
    {
        $this->engine->file('F-EXE-002', $request->user(), [
            'executive_id' => (string) $executive->id,
            'jurisdiction_id' => (string) $executive->jurisdiction_id,
            'department_id' => (string) $request->input('department_id', ''),
            'title' => (string) $request->input('title', ''),
            'text' => (string) $request->input('text', ''),
        ]);

        return back()->with(
            'status',
            __('Policy proposed. The board adopts, amends, or declines; proposals never bypass the board.')
        );
    }

    /** F-EXE-004 — order an investigation over an overseen department. */
    public function storeInvestigation(Request $request, Executive $executive): RedirectResponse
    {
        $this->engine->file('F-EXE-004', $request->user(), [
            'action' => 'open',
            'executive_id' => (string) $executive->id,
            'jurisdiction_id' => (string) $executive->jurisdiction_id,
            'department_id' => $request->input('department_id') ?: null,
            'scope' => (string) $request->input('scope', ''),
            'records_access' => (array) $request->input('records_access', []),
        ]);

        return back()->with(
            'status',
            __('Investigation opened: full and equal investigative power; findings publish to the public record.')
        );
    }

    /**
     * Grant application against an appropriation line. There is no F-*
     * form for an application — GrantService::apply runs directly and any
     * ConstitutionalViolation surfaces as 422 through the global handler.
     */
    public function storeApplication(Request $request, Appropriation $appropriation): RedirectResponse
    {
        $org = Organization::query()->findOrFail((string) $request->input('applicant_org_id'));

        $this->grants->apply(
            $appropriation,
            $org,
            (float) $request->input('amount', 0),
            (string) $request->input('purpose', ''),
        );

        return back()->with('status', __('Grant application submitted against :line.', ['line' => $appropriation->line]));
    }

    // =========================================================================
    // Props assembly
    // =========================================================================

    /** The viewer's member row of THIS executive (any status), or null. */
    private function viewerMember(Executive $executive, $user): ?ExecutiveMember
    {
        if ($user === null) {
            return null;
        }

        return ExecutiveMember::query()
            ->where('executive_id', $executive->id)
            ->where('user_id', (string) $user->getKey())
            ->whereIn('status', [ExecutiveMember::STATUS_SEATED])
            ->first();
    }

    /** §B.1 header shape (carried by every Executive page). */
    private function executiveHeader(Executive $executive): array
    {
        $jurisdiction = $executive->jurisdiction;

        return [
            'id' => (string) $executive->id,
            'type' => $executive->type,
            'status' => $executive->status,
            'jurisdiction' => $jurisdiction !== null ? [
                'id' => (string) $jurisdiction->id,
                'name' => $jurisdiction->name,
                'href' => '/jurisdictions/'.($jurisdiction->slug ?? $jurisdiction->id),
            ] : null,
            'delegated_scope_text' => $executive->delegated_scope,
        ];
    }

    /** ESM-* — the ORDER lifecycle (model constants), PHP-owned. */
    private function orderMachine(): array
    {
        return [
            ExecutiveOrder::STATUS_DRAFTED,
            ExecutiveOrder::STATUS_SCOPE_VALIDATED,
            ExecutiveOrder::STATUS_ISSUED,
            ExecutiveOrder::STATUS_REJECTED_PRE_ISSUANCE,
            ExecutiveOrder::STATUS_UNDER_REVIEW,
            ExecutiveOrder::STATUS_STRUCK,
            ExecutiveOrder::STATUS_REVOKED,
        ];
    }

    /**
     * The delegation act + the LIVE emergency powers whose declared area
     * covers this executive's jurisdiction (the only instruments that
     * widen delegated scope — Art. II §7).
     */
    private function scopeBanner(Executive $executive): array
    {
        $delegationAct = null;

        if ($executive->delegationLaw !== null) {
            $law = $executive->delegationLaw;
            $delegationAct = [
                'label' => __(':act: delegation', ['act' => $law->act_number]),
                'href' => $this->lawHref($law),
            ];
        }

        $activePowers = EmergencyPower::query()
            ->whereIn('status', [EmergencyPower::STATUS_ACTIVE, EmergencyPower::STATUS_RENEWED])
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->with('areaJurisdiction:id,name')
            ->get()
            ->filter(fn (EmergencyPower $power) => \App\Services\Executive\EnablingInstruments::jurisdictionCovers(
                (string) $power->area_jurisdiction_id,
                (string) $executive->jurisdiction_id,
            ))
            ->map(fn (EmergencyPower $power) => [
                'label' => $power->label,
                'area' => $power->areaJurisdiction?->name,
                'expires_at' => $power->expires_at?->toDateString(),
                'href' => '/legislatures/'.$power->legislature_id.'/emergency-powers',
            ])
            ->values()
            ->all();

        return [
            'delegation_act' => $delegationAct,
            // Work row W-1073: the opening at the breakpoint, when no act delegated the office.
            'opening' => $delegationAct === null
                ? app(\App\Services\Institutions\InstitutionOpenings::class)->openingOf('executive', (string) $executive->jurisdiction_id, (string) $executive->id)
                : null,
            'active_powers' => $activePowers,
        ];
    }

    /**
     * The order register — OrderScopeCard props, newest first so a freshly
     * rejected_pre_issuance row lands at the top (exit criterion 1).
     *
     * @return list<array<string, mixed>>
     */
    private function orderRows(Executive $executive, $viewer = null): array
    {
        // Ruling 2026-12-19 (`legislature-answers-order`): a serving member of the legislature of
        // this place may move to strike an order in force. The engine decides; this only shows the control.
        $legislature = \App\Models\Legislature::ofPlace((string) $executive->jurisdiction_id);
        $mayStrike = $viewer !== null && $legislature !== null && \App\Models\LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->where('user_id', (string) $viewer->getKey())
            ->whereIn('status', \App\Models\LegislatureMember::CURRENT_STATUSES)
            ->exists();
        $strikeVotes = \App\Models\ChamberVoteProposal::query()
            ->where('proposal_kind', \App\Services\Executive\OrderStrikeActs::KIND)
            ->where('status', \App\Models\ChamberVoteProposal::STATUS_OPEN)
            ->when($legislature !== null, fn ($q) => $q->where('legislature_id', $legislature->id), fn ($q) => $q->whereRaw('1 = 0'))
            ->limit(200)
            ->get(['id', 'payload', 'vote_id'])
            ->keyBy(fn ($p) => (string) (((array) $p->payload)['order_id'] ?? ''));

        $orders = ExecutiveOrder::query()
            ->where('executive_id', $executive->id)
            ->with('department:id,name')
            ->orderByDesc('created_at')
            ->get();

        // Resolve enabling labels (law/charter act_number or power label)
        // and the public-record seq for the chip, in batch.
        $lawIds = $orders->whereIn('enabling_type', [ExecutiveOrder::ENABLING_LAW, ExecutiveOrder::ENABLING_CHARTER])
            ->pluck('enabling_id')->filter()->unique();
        $powerIds = $orders->where('enabling_type', ExecutiveOrder::ENABLING_EMERGENCY_POWER)
            ->pluck('enabling_id')->filter()->unique();
        $recordIds = $orders->pluck('record_id')->filter()->unique();

        $laws = Law::query()->whereIn('id', $lawIds)->get()->keyBy('id');
        $powers = EmergencyPower::query()->whereIn('id', $powerIds)->get()->keyBy('id');
        $seqs = PublicRecord::query()->whereIn('id', $recordIds)->pluck('seq', 'id');
        // Lane court-paths: each order's court review facts (case link, struck date, in force).
        $reviews = app(\App\Http\Presenters\CourtPathPresenter::class)->orderReviews($orders, (string) $executive->jurisdiction_id);

        return $orders->map(function (ExecutiveOrder $order) use ($laws, $powers, $seqs, $reviews, $legislature, $mayStrike, $strikeVotes) {
            $strikable = in_array($order->status, \App\Services\Executive\OrderStrikeActs::STRIKABLE, true);
            $openStrike = $strikeVotes->get((string) $order->id);

            $enabling = $this->orderEnabling($order, $laws, $powers);

            $seq = $order->record_id !== null ? ($seqs[$order->record_id] ?? null) : null;

            return [
                'id_display' => $order->order_no ?? __('EO: pending'),
                'title' => $order->title,
                'department' => $order->department !== null ? ['name' => $order->department->name] : null,
                'issued_at_display' => $order->issued_at?->format('Y-m-d H:i')
                    ?? $order->created_at?->format('Y-m-d H:i'),
                'status' => $order->status,
                'enabling' => $enabling,
                'rejection_citation' => $order->rejection_citation,
                'note' => $order->status === ExecutiveOrder::STATUS_ISSUED
                    ? __('Within delegated scope · validated pre-issuance')
                    : null,
                'public_record' => $seq !== null
                    ? ['seq' => (int) $seq, 'href' => '/system/public-records?seq='.$seq]
                    : null,
                'review' => $reviews[(string) $order->id] ?? null,
                'strike' => [
                    'struck_by' => $order->struckBy(),
                    'vote_open' => $openStrike !== null,
                    'votes_href' => $legislature !== null ? '/legislatures/'.$legislature->id.'/session' : null,
                    'url' => $strikable && $mayStrike && $openStrike === null ? '/executive-orders/'.$order->id.'/strike' : null,
                ],
            ];
        })->values()->all();
    }

    /** @return array{type: string, label: string, href: string}|null */
    private function orderEnabling(ExecutiveOrder $order, $laws, $powers): ?array
    {
        if ($order->enabling_type === ExecutiveOrder::ENABLING_EMERGENCY_POWER) {
            $power = $powers[$order->enabling_id] ?? null;

            return [
                'type' => 'emergency_power',
                'label' => $power?->label ?? __('Emergency power'),
                'href' => $power !== null
                    ? '/legislatures/'.$power->legislature_id.'/emergency-powers'
                    : '#',
            ];
        }

        $law = $laws[$order->enabling_id] ?? null;

        if ($law === null) {
            return null;
        }

        return [
            'type' => 'law',
            'label' => $order->enabling_type === ExecutiveOrder::ENABLING_CHARTER
                ? __(':act: charter function', ['act' => $law->act_number])
                : __(':act: delegation', ['act' => $law->act_number]),
            'href' => $this->lawHref($law),
        ];
    }

    /**
     * Order composer enabling options: the delegation/charter laws this
     * executive may cite + LIVE emergency powers covering its jurisdiction.
     *
     * @return list<array{type: string, id: string, label: string}>
     */
    private function enablingOptions(Executive $executive): array
    {
        $options = [];

        if ($executive->delegationLaw !== null) {
            $options[] = [
                'type' => ExecutiveOrder::ENABLING_LAW,
                'id' => (string) $executive->delegationLaw->id,
                'label' => __(':act: delegation act', ['act' => $executive->delegationLaw->act_number]),
            ];
        }

        // Department charters this executive oversees.
        $charters = Law::query()
            ->where('kind', Law::KIND_CHARTER)
            ->whereIn('status', [Law::STATUS_IN_FORCE, Law::STATUS_AMENDED])
            ->whereIn('id', Department::query()
                ->where('executive_id', $executive->id)
                ->whereNotNull('charter_law_id')
                ->pluck('charter_law_id'))
            ->get();

        foreach ($charters as $charter) {
            $options[] = [
                'type' => ExecutiveOrder::ENABLING_CHARTER,
                'id' => (string) $charter->id,
                'label' => __(':act: charter', ['act' => $charter->act_number]),
            ];
        }

        $powers = EmergencyPower::query()
            ->whereIn('status', [EmergencyPower::STATUS_ACTIVE, EmergencyPower::STATUS_RENEWED])
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->get()
            ->filter(fn (EmergencyPower $power) => \App\Services\Executive\EnablingInstruments::jurisdictionCovers(
                (string) $power->area_jurisdiction_id,
                (string) $executive->jurisdiction_id,
            ));

        foreach ($powers as $power) {
            $options[] = [
                'type' => ExecutiveOrder::ENABLING_EMERGENCY_POWER,
                'id' => (string) $power->id,
                'label' => __(':label, emergency power', ['label' => $power->label]),
            ];
        }

        return $options;
    }

    /** @return list<array<string, mixed>> */
    private function proposalRows(Executive $executive): array
    {
        return PolicyProposal::query()
            ->where('executive_id', $executive->id)
            ->with('department:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (PolicyProposal $proposal) => [
                'title' => $proposal->title,
                'department' => $proposal->department !== null
                    ? ['name' => $proposal->department->name, 'href' => '/departments/'.$proposal->department->id]
                    : null,
                'status' => $proposal->decision,
                'decided_at' => $proposal->decided_at?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function investigationRows(Executive $executive): array
    {
        return ExecutiveInvestigation::query()
            ->where('executive_id', $executive->id)
            ->with('department:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->map(function (ExecutiveInvestigation $investigation) {
                $findingsHref = null;

                if ($investigation->findings_record_id !== null) {
                    $seq = PublicRecord::query()->where('id', $investigation->findings_record_id)->value('seq');
                    $findingsHref = $seq !== null ? '/system/public-records?seq='.$seq : '/system/public-records';
                }

                return [
                    'title' => __('Investigation: :scope', ['scope' => \Illuminate\Support\Str::limit($investigation->scope, 60)]),
                    'department' => $investigation->department?->name,
                    'scope' => $investigation->scope,
                    'status' => $investigation->outcome,
                    'outcome' => $investigation->outcome === ExecutiveInvestigation::OUTCOME_OPEN
                        ? null
                        : $investigation->outcome,
                    'findings_record_href' => $findingsHref,
                ];
            })
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function appropriationRows(Executive $executive): array
    {
        return Appropriation::query()
            ->where('executive_id', $executive->id)
            ->with('law:id,act_number,enacting_bill_id')
            ->orderBy('line')
            ->get()
            ->map(fn (Appropriation $appropriation) => [
                'id' => (string) $appropriation->id,
                'line' => $appropriation->line,
                'act' => $appropriation->law !== null
                    ? ['act_number' => $appropriation->law->act_number, 'href' => $this->lawHref($appropriation->law)]
                    : null,
                'appropriated' => (float) $appropriation->amount,
                'remaining' => (float) $appropriation->remaining,
                'status' => $appropriation->status,
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function applicationRows(Executive $executive): array
    {
        return GrantApplication::query()
            ->whereIn('appropriation_id', Appropriation::query()
                ->where('executive_id', $executive->id)
                ->pluck('id'))
            ->with(['applicant:id,name,slug', 'appropriation:id,line', 'disbursements'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (GrantApplication $application) => [
                'id' => (string) $application->id,
                'org' => $application->applicant !== null ? [
                    'name' => $application->applicant->name,
                    'href' => '/organizations/'.($application->applicant->slug ?? $application->applicant->id),
                ] : null,
                'line' => $application->appropriation?->line,
                'amount' => (float) $application->amount,
                'purpose' => $application->purpose,
                'status' => $application->status,
                'disbursements' => $application->disbursements
                    ->map(fn ($disbursement) => [
                        'amount' => (float) $disbursement->amount,
                        'at' => $disbursement->disbursed_at?->toDateString(),
                        'audit_seq' => $this->disbursementSeq($disbursement),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /** The audit_seq sealing a disbursement's public record (chip text). */
    private function disbursementSeq($disbursement): ?int
    {
        $record = PublicRecord::query()
            ->where('subject_type', 'grant_disbursements')
            ->where('subject_id', (string) $disbursement->id)
            ->first();

        return $record?->audit_seq;
    }

    /**
     * GET /executives/{executive}/organization-lookup?q= — the grant form's
     * applicant search. Organizations registered in this executive's place,
     * inside it or above it, by name prefix. The page no longer loads a list
     * of the register (a name sort over the whole table timed out).
     */
    public function organizationLookup(Request $request, Executive $executive, \App\Support\GrantApplicantLookup $lookup): JsonResponse
    {
        $values = $request->validate([
            'q' => ['required', 'string', 'min:'.\App\Support\GrantApplicantLookup::MIN_CHARS, 'max:120'],
        ]);

        return response()->json([
            'organizations' => $lookup->search((string) $executive->jurisdiction_id, $values['q']),
        ]);
    }

    /** Acts anchor on their enacting bill; direct adoptions on public records. */
    private function lawHref(?Law $law): string
    {
        if ($law === null) {
            return '/system/public-records';
        }

        return $law->enacting_bill_id !== null
            ? '/bills/'.$law->enacting_bill_id
            : '/system/public-records';
    }
}
