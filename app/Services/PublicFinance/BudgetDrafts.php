<?php

namespace App\Services\PublicFinance;

use App\Models\ChamberVoteProposal;
use Illuminate\Support\Facades\DB;

/**
 * Lane xf-gaps: the budgets of one place, as the public finance page shows them.
 *
 * A budget is drafted and moved to a vote with F-LEG-039 (Handlers\BudgetAct). This class only
 * reads. It writes nothing and holds no rule. Everyone reads the budgets, visitors included: a
 * budget is a public act of the legislature (Art. II §9).
 *
 * The state of a budget, in the words of the page:
 *   draft        drafted, no vote yet
 *   in_vote      a vote on its enactment is open
 *   vote_failed  the last vote on it did not adopt it; it is still a draft and may be moved again
 *   enacted      adopted; its lines are appropriations
 *   closed       its period is closed
 *
 * Every list is bounded and read by an indexed key of this place.
 */
class BudgetDrafts
{
    private const LIMIT = 20;

    /** @return list<array<string, mixed>> the newest budgets of the place, each with its lines and its state */
    public function forPlace(string $placeId): array
    {
        $budgets = DB::table('budgets')->where('jurisdiction_id', $placeId)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'legislature_id', 'fiscal_label', 'total', 'status', 'enacted_at', 'created_at']);
        if ($budgets->isEmpty()) {
            return [];
        }
        $ids = $budgets->pluck('id')->map(fn ($id) => (string) $id)->all();
        // The lines of one draft are written in the same second and have no position column. They
        // are listed by purpose, so the order is the same on every read.
        $lines = DB::table('budget_lines')->whereIn('budget_id', $ids)->orderBy('line')->orderBy('id')
            ->get(['id', 'budget_id', 'line', 'amount', 'department_id'])->groupBy('budget_id');
        $departments = $this->departmentNames($lines->flatten(1)->pluck('department_id')->filter()->unique()->all());
        $proposals = $this->newestProposals($budgets->pluck('legislature_id')->filter()->unique()->all());

        return $budgets->map(function ($b) use ($lines, $departments, $proposals) {
            $proposal = $proposals[(string) $b->id] ?? null;

            return [
                'id'             => (string) $b->id,
                'legislature_id' => $b->legislature_id === null ? null : (string) $b->legislature_id,
                'fiscal_label'   => (string) $b->fiscal_label,
                'total'          => self::trim((string) $b->total),
                'state'          => self::state((string) $b->status, $proposal),
                'vote_id'        => $proposal !== null && $proposal['status'] === ChamberVoteProposal::STATUS_OPEN ? $proposal['vote_id'] : null,
                'lines'          => ($lines->get($b->id) ?? collect())->map(fn ($l) => [
                    'id'         => (string) $l->id,
                    'line'       => (string) $l->line,
                    'amount'     => self::trim((string) $l->amount),
                    'department' => $l->department_id === null ? null : ($departments[(string) $l->department_id] ?? null),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /** @return list<array{id: string, name: string}> the departments of the place a budget line may name */
    public function departments(string $placeId): array
    {
        return DB::table('departments')->where('jurisdiction_id', $placeId)->where('status', '!=', 'dissolved')->whereNull('deleted_at')
            ->orderBy('name')->limit(100)->get(['id', 'name'])
            ->map(fn ($d) => ['id' => (string) $d->id, 'name' => (string) $d->name])->all();
    }

    /** True when a vote on the enactment of this budget is open in this chamber. */
    public function inVote(string $legislatureId, string $budgetId): bool
    {
        $newest = $this->newestProposals([$legislatureId], [ChamberVoteProposal::STATUS_OPEN])[$budgetId] ?? null;

        return $newest !== null;
    }

    private static function state(string $status, ?array $proposal): string
    {
        if ($status !== 'draft') {
            return $status;
        }

        return match ($proposal['status'] ?? null) {
            ChamberVoteProposal::STATUS_OPEN => 'in_vote',
            ChamberVoteProposal::STATUS_REJECTED => 'vote_failed',
            default => 'draft',
        };
    }

    /**
     * The newest enactment proposal of each budget of these chambers: budget id => [status, vote_id].
     *
     * @param  list<string>  $legislatureIds
     * @param  list<string>|null  $statuses
     * @return array<string, array{status: string, vote_id: ?string}>
     */
    private function newestProposals(array $legislatureIds, ?array $statuses = null): array
    {
        if ($legislatureIds === []) {
            return [];
        }
        $rows = DB::table('chamber_vote_proposals')->whereIn('legislature_id', $legislatureIds)
            ->where('proposal_kind', ChamberVoteProposal::KIND_BUDGET_ENACTMENT)
            ->when($statuses !== null, fn ($q) => $q->whereIn('status', $statuses))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get(['payload', 'status', 'vote_id']);
        $out = [];
        foreach ($rows as $row) {
            $payload = is_string($row->payload) ? json_decode($row->payload, true) : (array) $row->payload;
            $budget = (string) ($payload['budget_id'] ?? '');
            if ($budget !== '' && ! isset($out[$budget])) {
                $out[$budget] = ['status' => (string) $row->status, 'vote_id' => $row->vote_id === null ? null : (string) $row->vote_id];
            }
        }

        return $out;
    }

    /** @return array<string, string> department id => name */
    private function departmentNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('departments')->whereIn('id', $ids)->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(string) $id => (string) $name])->all();
    }

    /** A decimal without trailing zeros: 120.500000 reads 120.5. */
    private static function trim(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value === '' ? '0' : $value;
        }

        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }
}
