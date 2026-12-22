<?php

namespace App\Http\Presenters;

use App\Models\CourtCase;
use App\Models\ExecutiveOrder;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Law;
use App\Models\Organization;
use App\Models\User;
use App\Services\Judiciary\CourtDissolutionService;
use App\Services\Judiciary\CourtPathService;
use Illuminate\Support\Collection;

/**
 * The page facts of the three court paths (lane court-paths). Every method reads a bounded
 * set of rows: the orders of one executive, the dissolved organizations on one page, one court,
 * one case. Pages are readable by everyone; the filing links are shown to everyone and the
 * engine decides who may file.
 */
class CourtPathPresenter
{
    /** The court of a place that is hearing cases, or null. */
    public function operatingCourt(?string $jurisdictionId): ?Judiciary
    {
        if ($jurisdictionId === null || $jurisdictionId === '') {
            return null;
        }

        return Judiciary::query()->general()
            ->where('jurisdiction_id', $jurisdictionId)
            ->whereIn('status', Judiciary::OPERATING_STATUSES)
            ->first(['id', 'court_name', 'status', 'jurisdiction_id']);
    }

    /**
     * The court review facts of each order, keyed by order id: status, whether it is in force,
     * the review case link, the outcome, the struck date, and where to file a challenge.
     *
     * @param  Collection<int, ExecutiveOrder>  $orders
     * @return array<string, array<string, mixed>>
     */
    public function orderReviews(Collection $orders, ?string $jurisdictionId): array
    {
        $caseIds = $orders->pluck('judicial_review_case_id')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all();
        $cases = $caseIds === [] ? collect() : CourtCase::query()->whereIn('id', $caseIds)->get(['id', 'docket_no', 'status'])->keyBy('id');
        $court = $this->operatingCourt($jurisdictionId);

        $out = [];
        foreach ($orders as $order) {
            $case = $order->judicial_review_case_id !== null ? $cases->get((string) $order->judicial_review_case_id) : null;
            $out[(string) $order->id] = [
                'status' => (string) $order->status,
                'in_force' => $order->inForce(),
                'suspended' => $order->suspended_at !== null,
                'outcome' => $order->review_outcome ?? null,
                'struck_at' => $order->struck_at?->toDateString(),
                'struck_by' => $order->struckBy(),
                'case' => $case !== null ? [
                    'docket_no' => (string) $case->docket_no,
                    'status' => (string) $case->status,
                    'href' => '/cases/'.$case->id,
                ] : null,
                'file' => $order->status === ExecutiveOrder::STATUS_ISSUED && $court !== null ? [
                    'url' => '/judiciaries/'.$court->id.'/cases',
                    'court_name' => (string) $court->court_name,
                    'kind' => CourtCase::KIND_ORDER_REVIEW,
                    'executive_order_id' => (string) $order->id,
                ] : null,
            ];
        }

        return $out;
    }

    /**
     * How each dissolved organization was dissolved: judicial with the case link, or voluntary.
     *
     * @param  Collection<int, Organization>  $orgs
     * @return array<string, array{kind: string, case: array<string, string>|null}>
     */
    public function dissolutionKinds(Collection $orgs): array
    {
        $caseIds = $orgs->pluck('dissolved_by_case_id')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all();
        $cases = $caseIds === [] ? collect() : CourtCase::query()->whereIn('id', $caseIds)->get(['id', 'docket_no'])->keyBy('id');

        $out = [];
        foreach ($orgs as $org) {
            $caseId = $org->getAttribute('dissolved_by_case_id');
            $case = $caseId !== null ? $cases->get((string) $caseId) : null;
            $out[(string) $org->id] = [
                'kind' => $caseId !== null ? 'judicial' : 'voluntary',
                'case' => $case !== null ? ['docket_no' => (string) $case->docket_no, 'href' => '/cases/'.$case->id] : null,
            ];
        }

        return $out;
    }

    /**
     * Where a resident asks the court to dissolve this organization, or null when the
     * organization is dissolved or its place has no court hearing cases.
     *
     * @return array<string, string>|null
     */
    public function orgFiling(Organization $org): ?array
    {
        if ($org->status === Organization::STATUS_DISSOLVED) {
            return null;
        }

        $court = $this->operatingCourt((string) $org->jurisdiction_id);

        return $court === null ? null : [
            'url' => '/judiciaries/'.$court->id.'/cases',
            'court_name' => (string) $court->court_name,
            'kind' => CourtCase::KIND_ORG_DISSOLUTION,
            'organization_id' => (string) $org->id,
        ];
    }

    /**
     * A dissolved court: the date, the act, the judges whose terms closed, and the open cases
     * that need a new court. Null for a court that is not dissolved.
     *
     * @return array<string, mixed>|null
     */
    public function courtDissolution(Judiciary $judiciary): ?array
    {
        if ($judiciary->status !== Judiciary::STATUS_DISSOLVED) {
            return null;
        }

        $law = $judiciary->getAttribute('dissolution_law_id') !== null
            ? Law::query()->find((string) $judiciary->getAttribute('dissolution_law_id'))
            : null;

        $seats = JudicialSeat::query()
            ->where('judiciary_id', (string) $judiciary->id)
            ->where('status', JudicialSeat::STATUS_TERM_ENDED)
            ->whereNotNull('user_id')
            ->orderBy('seat_number')
            ->limit(CourtDissolutionService::OPEN_CASE_LIST_LIMIT)
            ->get(['id', 'user_id', 'seat_number', 'term_ends_on']);
        $names = User::query()->whereIn('id', $seats->pluck('user_id')->filter()->unique()->values()->all())
            ->get(['id', 'name', 'display_name'])->keyBy('id');

        $dissolvedAt = $judiciary->getAttribute('dissolved_at');

        return [
            'dissolved_on' => $dissolvedAt !== null ? \Illuminate\Support\Carbon::parse($dissolvedAt)->toDateString() : null,
            'act' => $law !== null ? [
                'act_number' => (string) $law->act_number,
                'href' => $law->enacting_bill_id !== null ? '/bills/'.$law->enacting_bill_id : '/system/public-records',
            ] : null,
            'judges' => $seats->map(fn (JudicialSeat $seat) => [
                'seat_number' => (int) $seat->seat_number,
                'name' => (string) ($names->get((string) $seat->user_id)?->display_name ?: $names->get((string) $seat->user_id)?->name ?? ''),
                'term_ended_on' => $seat->term_ends_on !== null ? \Illuminate\Support\Carbon::parse($seat->term_ends_on)->toDateString() : null,
            ])->values()->all(),
            'open_cases' => CourtDissolutionService::openCases($judiciary)->map(fn (CourtCase $case) => [
                'docket_no' => (string) $case->docket_no,
                'title' => (string) $case->title,
                'status' => (string) $case->status,
                'href' => '/cases/'.$case->id,
            ])->values()->all(),
        ];
    }

    /**
     * The subject of a court-path case for its page: the challenged order or the organization,
     * with its link and its present state. Null for any other case.
     *
     * @return array<string, mixed>|null
     */
    public function caseSubject(CourtCase $case): ?array
    {
        $subject = app(CourtPathService::class)->subjectOf($case);

        if ($subject === null) {
            return null;
        }

        if ($subject['type'] === CourtPathService::REF_ORDER) {
            $order = ExecutiveOrder::query()->find($subject['id']);

            return $order === null ? null : [
                'type' => 'executive_order',
                'label' => (string) ($order->order_no ?? $order->title),
                'title' => (string) $order->title,
                'status' => (string) $order->status,
                'in_force' => $order->inForce(),
                'struck_at' => $order->struck_at?->toDateString(),
                'href' => '/executives/'.$order->executive_id.'/actions',
            ];
        }

        $org = Organization::query()->find($subject['id']);

        return $org === null ? null : [
            'type' => 'organization',
            'label' => (string) $org->name,
            'title' => (string) $org->name,
            'status' => (string) $org->status,
            'in_force' => null,
            'struck_at' => null,
            'href' => '/organizations/'.$org->id,
        ];
    }
}
