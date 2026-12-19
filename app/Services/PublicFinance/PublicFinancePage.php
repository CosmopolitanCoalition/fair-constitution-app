<?php

namespace App\Services\PublicFinance;

use App\Models\LegislatureMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lane public-finance (W-0703): what the public finance page of one place shows.
 *
 * PUBLIC to everyone, visitors included: revenue streams and their levies with what each has
 * collected in total, the budget lines, the borrowings, the grant programmes, the awarded grants
 * with their totals, and the public money movements with their ledger entry and audit number.
 *
 * PRIVATE: tax returns and tax payments. A signed-in person sees their own returns (and those of
 * organizations they act for). A treasury officer of the place sees the returns of the place.
 * Nobody else sees a return. Every list is bounded and read by an indexed key of this place.
 */
class PublicFinancePage
{
    private const LIMIT = 50;

    public function __construct(private readonly TreasuryOffice $office, private readonly BudgetDrafts $budgets) {}

    /** @return array<string, mixed> */
    public function build(object $place, ?User $viewer): array
    {
        $placeId = (string) $place->id;
        $officer = $this->office->officer($viewer, $placeId);
        $executive = $this->office->executiveFor($placeId);
        $currencyId = $this->office->rootCurrencyId();

        $streams = $this->streams($placeId);
        $lines = $this->budgetLines($executive?->id !== null ? (string) $executive->id : null);
        $grants = $this->awardedGrants(array_column($lines, 'id'));
        $borrowings = $this->borrowings($placeId);

        return [
            'place'      => ['id' => $placeId, 'name' => (string) $place->name, 'slug' => $place->slug ?? null],
            'currency'   => $this->currency($currencyId),
            'viewer'     => [
                'signed_in'       => $viewer !== null,
                'legislature_id'  => $this->memberLegislature($viewer, $placeId),
                'is_officer'      => $officer !== null,
                'organizations'   => $this->agentOrganizations($viewer),
            ],
            'streams'    => $streams,
            'pending'    => $this->pendingActs($placeId),
            // Lane xf-gaps: the budgets of the place and their state. Everyone reads them. A serving
            // member of the place's legislature drafts one and moves it to a vote (F-LEG-039).
            'budget'     => [
                'drafts'        => $this->budgets->forPlace($placeId),
                'departments'   => $this->budgets->departments($placeId),
                'has_executive' => $executive !== null,
            ],
            'lines'      => $lines,
            'programmes' => $this->programmes($placeId),
            'borrowings' => $borrowings,
            'grants'     => $grants,
            'events'     => $this->events($placeId, false),
            'totals'     => [
                'collected'  => $this->sum(array_column($streams, 'collected')),
                'budgeted'   => $this->sum(array_column($lines, 'amount')),
                'remaining'  => $this->sum(array_column($lines, 'remaining')),
                'authorised' => $this->sum(array_column($borrowings, 'principal')),
                'drawn'      => $this->sum(array_column($borrowings, 'drawn')),
                'repaid'     => $this->sum(array_column($borrowings, 'repaid')),
                'awarded'    => $this->sum(array_column($grants, 'amount')),
                'paid'       => $this->sum(array_column($grants, 'paid')),
            ],
            'my_returns' => $viewer === null ? [] : $this->myReturns($viewer, $placeId),
            'office'     => $officer === null ? null : [
                'returns'      => $this->returns($placeId),
                'applications' => $this->openApplications(array_column($lines, 'id')),
                'payments'     => $this->events($placeId, true),
            ],
        ];
    }

    // ── Public ───────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function streams(string $placeId): array
    {
        $rows = DB::table('revenue_streams')->where('jurisdiction_id', $placeId)->whereNull('deleted_at')
            ->orderByDesc('created_at')->limit(self::LIMIT)->get(['id', 'name', 'kind', 'status', 'enacting_act_id']);
        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('id')->map(fn ($id) => (string) $id)->all();
        $levies = DB::table('levies')->whereIn('revenue_stream_id', $ids)->orderBy('created_at')->get();
        $collected = $this->groupTotals('revenue_streams', $ids, ['levy_payment'], ['levy_refund']);
        $acts = $this->acts($rows->pluck('enacting_act_id')->filter()->all());

        return $rows->map(fn ($r) => [
            'id'        => (string) $r->id,
            'name'      => (string) $r->name,
            'status'    => (string) $r->status,
            'act'       => $acts[(string) $r->enacting_act_id] ?? null,
            'collected' => $collected[(string) $r->id] ?? '0',
            'levies'    => $levies->where('revenue_stream_id', $r->id)->map(fn ($l) => [
                'id'           => (string) $l->id,
                'base'         => (string) $l->base,
                'rate_percent' => ($l->amount ?? null) === null ? $this->trim(bcmul((string) $l->rate, '100', 6)) : null,
                'amount'       => ($l->amount ?? null) === null ? null : $this->trim((string) $l->amount),
                'payer_kind'   => $l->payer_kind ?? null,
                'period_kind'  => $l->period_kind ?? 'year',
                'starts_on'    => $l->starts_on ?? null,
            ])->values()->all(),
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function pendingActs(string $placeId): array
    {
        return DB::table('finance_act_schedules')->where('jurisdiction_id', $placeId)->whereIn('status', ['pending', 'lapsed'])
            ->orderByDesc('created_at')->limit(20)->get(['id', 'kind', 'schedule', 'status', 'bill_id'])
            ->map(fn ($s) => [
                'id'       => (string) $s->id,
                'kind'     => (string) $s->kind,
                'status'   => (string) $s->status,
                'bill_id'  => (string) $s->bill_id,
                'schedule' => json_decode((string) $s->schedule, true) ?: [],
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function budgetLines(?string $executiveId): array
    {
        if ($executiveId === null) {
            return [];
        }
        $rows = DB::table('appropriations')->where('executive_id', $executiveId)->whereNull('deleted_at')
            ->orderBy('line')->limit(100)->get(['id', 'line', 'amount', 'remaining', 'status', 'law_id']);
        $acts = $this->acts($rows->pluck('law_id')->filter()->all());

        return $rows->map(fn ($a) => [
            'id'        => (string) $a->id,
            'line'      => (string) $a->line,
            'amount'    => $this->trim((string) $a->amount),
            'remaining' => $this->trim((string) $a->remaining),
            'status'    => (string) $a->status,
            'act'       => $acts[(string) $a->law_id] ?? null,
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function programmes(string $placeId): array
    {
        return DB::table('grant_programmes as p')->leftJoin('appropriations as a', 'a.id', '=', 'p.appropriation_id')
            ->where('p.jurisdiction_id', $placeId)->orderByDesc('p.created_at')->limit(self::LIMIT)
            ->get(['p.id', 'p.name', 'p.description', 'p.status', 'p.appropriation_id', 'a.line'])
            ->map(fn ($p) => [
                'id'               => (string) $p->id,
                'name'             => (string) $p->name,
                'description'      => $p->description,
                'status'           => (string) $p->status,
                'appropriation_id' => (string) $p->appropriation_id,
                'line'             => $p->line,
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function borrowings(string $placeId): array
    {
        $rows = DB::table('borrowings')->where('jurisdiction_id', $placeId)->orderByDesc('created_at')->limit(self::LIMIT)->get();
        $acts = $this->acts($rows->pluck('enacting_act_id')->filter()->all());

        return $rows->map(fn ($b) => [
            'id'          => (string) $b->id,
            'purpose'     => $b->purpose ?? $b->terms,
            'term_months' => $b->term_months ?? null,
            'principal'   => $this->trim((string) $b->principal),
            'committed'   => $this->trim((string) ($b->committed ?? '0')),
            'drawn'       => $this->trim((string) ($b->drawn ?? '0')),
            'repaid'      => $this->trim((string) ($b->repaid ?? '0')),
            'status'      => (string) $b->status,
            'has_lender'  => $b->lender_account_id !== null,
            'act'         => $acts[(string) $b->enacting_act_id] ?? null,
        ])->values()->all();
    }

    /**
     * Awarded grants are public: the line, the amount, the purpose and what was paid. An
     * organization applicant is named. A person applicant is shown as "a resident".
     *
     * @param  list<string>  $lineIds
     * @return list<array<string, mixed>>
     */
    private function awardedGrants(array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }
        $rows = DB::table('grant_applications as g')->leftJoin('organizations as o', 'o.id', '=', 'g.applicant_org_id')
            ->whereIn('g.appropriation_id', $lineIds)->where('g.status', 'awarded')->whereNull('g.deleted_at')
            ->orderByDesc('g.decided_at')->limit(self::LIMIT)
            ->get(['g.id', 'g.appropriation_id', 'g.amount', 'g.purpose', 'g.decided_at', 'g.applicant_org_id', 'o.name as org_name']);
        $paid = $this->paidByApplication($rows->pluck('id')->map(fn ($id) => (string) $id)->all());

        return $rows->map(fn ($g) => [
            'id'               => (string) $g->id,
            'appropriation_id' => (string) $g->appropriation_id,
            'applicant'        => $g->applicant_org_id !== null ? ['kind' => 'organization', 'name' => $g->org_name] : ['kind' => 'person', 'name' => null],
            'amount'           => $this->trim((string) $g->amount),
            'purpose'          => (string) $g->purpose,
            'paid'             => $paid[(string) $g->id] ?? '0',
            'decided_at'       => $g->decided_at,
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function events(string $placeId, bool $private): array
    {
        return DB::table('public_finance_events')->where('jurisdiction_id', $placeId)->where('private', $private)
            ->orderByDesc('created_at')->limit(self::LIMIT)
            ->get(['id', 'kind', 'amount', 'entry_group', 'audit_seq', 'form_id', 'created_at'])
            ->map(fn ($e) => [
                'id'          => (string) $e->id,
                'kind'        => (string) $e->kind,
                'amount'      => $this->trim((string) $e->amount),
                'entry_group' => (string) $e->entry_group,
                'audit_seq'   => $e->audit_seq === null ? null : (int) $e->audit_seq,
                'form_id'     => (string) $e->form_id,
                'at'          => $e->created_at,
            ])->all();
    }

    // ── Private ──────────────────────────────────────────────────────────

    /** The returns of accounts this person owns or acts for, in this place. */
    private function myReturns(User $viewer, string $placeId): array
    {
        $owners = [['users', (string) $viewer->getKey()]];
        foreach ($this->agentOrganizations($viewer) as $org) {
            $owners[] = ['organizations', $org['id']];
        }
        $accounts = DB::table('economic_account_bindings')->where(function ($q) use ($owners) {
            foreach ($owners as [$type, $id]) {
                $q->orWhere(fn ($w) => $w->where('owner_type', $type)->where('owner_id', $id));
            }
        })->limit(100)->pluck('account_id')->map(fn ($id) => (string) $id)->all();

        if ($accounts === []) {
            return [];
        }

        return $this->returnRows(DB::table('tax_filings')->whereIn('account_id', $accounts)->where('jurisdiction_id', $placeId), true);
    }

    /** Every return of the place, for a treasury officer. */
    private function returns(string $placeId): array
    {
        return $this->returnRows(DB::table('tax_filings')->where('jurisdiction_id', $placeId), false);
    }

    private function returnRows($query, bool $withMovements): array
    {
        $rows = $query->whereNotNull('levy_id')->orderByDesc('updated_at')->limit(100)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $levyNames = DB::table('levies as l')->join('revenue_streams as r', 'r.id', '=', 'l.revenue_stream_id')
            ->whereIn('l.id', $rows->pluck('levy_id')->unique()->all())->pluck('r.name', 'l.id');
        $movements = $withMovements
            ? DB::table('public_finance_events')->where('subject_type', 'tax_filings')->whereIn('subject_id', $rows->pluck('id')->all())
                ->orderBy('created_at')->get(['subject_id', 'kind', 'amount', 'entry_group', 'audit_seq'])->groupBy('subject_id')
            : collect();

        return $rows->map(fn ($f) => [
            'id'         => (string) $f->id,
            'levy'       => $levyNames[(string) $f->levy_id] ?? null,
            'levy_id'    => (string) $f->levy_id,
            'period'     => (string) $f->period,
            'filer_kind' => $f->filer_kind ?? 'person',
            'declared'   => $this->trim((string) $f->declared),
            'assessed'   => $this->trim((string) $f->assessed),
            'paid'       => $this->trim((string) ($f->paid ?? '0')),
            'status'     => (string) $f->status,
            'amendments' => (int) ($f->amendments ?? 0),
            'movements'  => ($movements->get((string) $f->id) ?? collect())->map(fn ($m) => [
                'kind' => (string) $m->kind, 'amount' => $this->trim((string) $m->amount),
                'entry_group' => (string) $m->entry_group, 'audit_seq' => $m->audit_seq === null ? null : (int) $m->audit_seq,
            ])->values()->all(),
        ])->values()->all();
    }

    /** Submitted applications waiting for a decision, for a treasury officer. */
    private function openApplications(array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }

        return DB::table('grant_applications as g')->leftJoin('organizations as o', 'o.id', '=', 'g.applicant_org_id')
            ->leftJoin('grant_programmes as p', 'p.id', '=', 'g.programme_id')
            ->whereIn('g.appropriation_id', $lineIds)->whereIn('g.status', ['submitted', 'awarded'])->whereNull('g.deleted_at')
            ->orderBy('g.created_at')->limit(100)
            ->get(['g.id', 'g.amount', 'g.purpose', 'g.status', 'g.applicant_org_id', 'o.name as org_name', 'p.name as programme'])
            ->map(fn ($g) => [
                'id'        => (string) $g->id,
                'amount'    => $this->trim((string) $g->amount),
                'purpose'   => (string) $g->purpose,
                'status'    => (string) $g->status,
                'programme' => $g->programme,
                'applicant' => $g->applicant_org_id !== null ? $g->org_name : null,
            ])->all();
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function memberLegislature(?User $viewer, string $placeId): ?string
    {
        if ($viewer === null) {
            return null;
        }
        $ids = DB::table('legislatures')->where('jurisdiction_id', $placeId)->whereNull('deleted_at')->pluck('id')->all();
        if ($ids === []) {
            return null;
        }
        $id = DB::table('legislature_members')->whereIn('legislature_id', $ids)->where('user_id', (string) $viewer->getKey())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->value('legislature_id');

        return $id === null ? null : (string) $id;
    }

    /** @return list<array{id:string, name:string}> */
    private function agentOrganizations(?User $viewer): array
    {
        if ($viewer === null) {
            return [];
        }

        return DB::table('organizations')->where('agent_user_id', (string) $viewer->getKey())->whereNull('deleted_at')
            ->orderBy('name')->limit(20)->get(['id', 'name'])
            ->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name])->all();
    }

    /** @return array<string, array{act_number:string, title:string}> */
    private function acts(array $ids): array
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if ($ids === []) {
            return [];
        }

        return DB::table('laws')->whereIn('id', $ids)->get(['id', 'act_number', 'title', 'enacting_bill_id'])
            ->mapWithKeys(fn ($l) => [(string) $l->id => ['act_number' => (string) $l->act_number, 'title' => (string) $l->title,
                'bill_id' => $l->enacting_bill_id === null ? null : (string) $l->enacting_bill_id]])->all();
    }

    /** @return array<string, string> group id => in minus out */
    private function groupTotals(string $groupType, array $ids, array $in, array $out): array
    {
        $rows = DB::table('public_finance_events')->where('group_type', $groupType)->whereIn('group_id', $ids)
            ->whereIn('kind', array_merge($in, $out))->get(['group_id', 'kind', 'amount']);
        $totals = [];
        foreach ($rows as $r) {
            $key = (string) $r->group_id;
            $amount = bcadd((string) $r->amount, '0', 6);
            $totals[$key] = in_array($r->kind, $in, true)
                ? bcadd($totals[$key] ?? '0', $amount, 6)
                : bcsub($totals[$key] ?? '0', $amount, 6);
        }

        return array_map(fn ($v) => $this->trim($v), $totals);
    }

    /** @return array<string, string> application id => total paid */
    private function paidByApplication(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('grant_disbursements')->whereIn('application_id', $ids)->get(['application_id', 'amount']) as $d) {
            $out[(string) $d->application_id] = bcadd($out[(string) $d->application_id] ?? '0', bcadd((string) $d->amount, '0', 6), 6);
        }

        return array_map(fn ($v) => $this->trim($v), $out);
    }

    private function currency(?string $id): ?array
    {
        $row = $id === null ? null : DB::table('currencies')->where('id', $id)->first();

        return $row === null ? null : ['id' => (string) $row->id, 'code' => $row->code ?? null, 'symbol' => $row->symbol ?? '',
            'precision' => (int) ($row->precision ?? 2)];
    }

    private function sum(array $values): string
    {
        $total = '0';
        foreach ($values as $v) {
            $total = bcadd($total, bcadd((string) ($v ?? '0'), '0', 6), 6);
        }

        return $this->trim($total);
    }

    /** A decimal without trailing zeros: 120.500000 reads 120.5. */
    private function trim(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value === '' ? '0' : $value;
        }

        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }
}
