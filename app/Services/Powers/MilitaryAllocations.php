<?php

namespace App\Services\Powers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\AuditService;
use App\Services\Economy\BudgetService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0715: a military resource allocation (Art. V §5), "for a period not to exceed a regular
 * Legislative term".
 *
 * An allocation is a budget line. F-LEG-046 drafts a budget with that one line through
 * BudgetService::draft and records the allocation with its last day. The last day may not be
 * later than the end of the current legislative term (legislatures.term_ends_on). The budget is
 * then enacted like any other budget (F-LEG-039), so the money moves only by an act that both
 * chambers adopt.
 *
 * The allocation ends by itself. The scheduler runs powers:end-allocations every minute (the
 * pattern of the constitutional clock sweep). An allocation whose last day has passed ends, and
 * the appropriation its line became is marked lapsed, so nothing more is paid from it. An
 * appropriation enacted after its allocation ended lapses on the next run.
 */
class MilitaryAllocations
{
    public const OPEN = 'open';

    public const ENDED = 'ended';

    /** Rows handled per pass of the sweep. Each row commits on its own. */
    private const CHUNK = 200;

    /** The purpose becomes the budget line, and budget_lines.line holds 160 characters. */
    public const PURPOSE_MAX = 160;

    public function __construct(
        private readonly PowerRegistry $powers,
        private readonly BudgetService $budgets,
        private readonly AuditService $audit,
    ) {}

    /**
     * Draft the budget line and record the allocation.
     *
     * @return array<string, mixed>
     */
    public function file(Legislature $legislature, LegislatureMember $member, array $payload): array
    {
        $jurisdictionId = (string) $legislature->jurisdiction_id;
        $this->powers->assertMayUse('military_allocation', $jurisdictionId, 'F-LEG-046');

        $purpose = trim((string) ($payload['purpose'] ?? ''));
        // budget_lines.line is varchar(160): the purpose becomes the budget line.
        if ($purpose === '' || mb_strlen($purpose) > self::PURPOSE_MAX) {
            throw new ConstitutionalViolation(trans_choice('{1} An allocation names what the money is for, in at most :max character.|[2,*] An allocation names what the money is for, in at most :max characters.', self::PURPOSE_MAX, ['max' => self::PURPOSE_MAX]), 'CGA Forms Catalog (F-LEG-046)');
        }
        // military_allocations.amount and appropriations.amount are numeric(18,2).
        $amount = trim((string) ($payload['amount'] ?? ''));
        if (preg_match('/^\d{1,16}(\.\d{1,2})?$/', $amount) !== 1 || (float) $amount <= 0) {
            throw new ConstitutionalViolation(__('An allocation carries a positive amount, with at most two decimal places.'), 'CGA Forms Catalog (F-LEG-046)');
        }

        $endsOn = $this->date($payload['ends_on'] ?? null);
        if ($endsOn === null) {
            throw new ConstitutionalViolation(__('An allocation names its last day, as year, month and day.'), 'CGA Forms Catalog (F-LEG-046)');
        }
        $today = CarbonImmutable::now('UTC')->startOfDay();
        if ($endsOn->lessThan($today)) {
            throw new ConstitutionalViolation(__('The last day of an allocation cannot be in the past.'), 'CGA Forms Catalog (F-LEG-046)');
        }

        $termEnd = $this->termEnd($legislature);
        if ($termEnd === null) {
            throw new ConstitutionalViolation(
                __('This legislature has no term end on record, so an allocation cannot be bounded by the term.'),
                'Art. V §5'
            );
        }
        if ($endsOn->greaterThan($termEnd)) {
            throw new ConstitutionalViolation(
                __('A military allocation may not run past the end of the current legislative term (:date). Choose a last day on or before that date.', ['date' => $termEnd->toDateString()]),
                'Art. V §5'
            );
        }

        $currencyId = $this->currencyId($payload);
        $budgetId = $this->budgets->draft(
            $jurisdictionId,
            $currencyId,
            // budgets.fiscal_label is varchar(64).
            mb_substr(__('Military resources: :purpose', ['purpose' => $purpose]), 0, 64),
            [['line' => $purpose, 'amount' => $amount]],
            (string) $legislature->id,
        );
        $lineId = (string) DB::table('budget_lines')->where('budget_id', $budgetId)->value('id');

        $id = (string) Str::uuid();
        DB::table('military_allocations')->insert([
            'id' => $id,
            'jurisdiction_id' => $jurisdictionId,
            'legislature_id' => (string) $legislature->id,
            'budget_id' => $budgetId,
            'budget_line_id' => $lineId,
            'filed_by_member_id' => (string) $member->id,
            'purpose' => $purpose,
            'amount' => $amount,
            'ends_on' => $endsOn->toDateString(),
            // The allocation runs through its last day and ends when the next day begins (UTC).
            'ends_at' => $endsOn->addDay(),
            'status' => self::OPEN,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'action' => 'military_allocation_drafted',
            'allocation_id' => $id,
            'budget_id' => $budgetId,
            'budget_line_id' => $lineId,
            'legislature_id' => (string) $legislature->id,
            'ends_on' => $endsOn->toDateString(),
            'term_ends_on' => $termEnd->toDateString(),
            'note' => __('The budget line is drafted. It is appropriated only when the chamber enacts the budget (F-LEG-039).'),
        ];
    }

    /**
     * End every allocation whose last day has passed, and lapse the appropriation of each.
     * Bounded and resumable: chunks of CHUNK rows, each row in its own transaction.
     *
     * @return array{ended: int, lapsed: int}
     */
    public function endDue(?DateTimeInterface $now = null, ?callable $progress = null): array
    {
        $now = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC');
        $ended = 0;
        $lapsed = 0;

        while (true) {
            $rows = DB::table('military_allocations')->where('status', self::OPEN)->where('ends_at', '<=', $now)
                ->orderBy('ends_at')->orderBy('id')->limit(self::CHUNK)->get(['id', 'jurisdiction_id', 'budget_line_id', 'ends_on']);
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $row) {
                DB::transaction(function () use ($row, $now, &$ended, &$lapsed) {
                    $lapsed += $this->lapseLine((string) $row->budget_line_id);
                    DB::table('military_allocations')->where('id', $row->id)->where('status', self::OPEN)
                        ->update(['status' => self::ENDED, 'ended_at' => $now, 'updated_at' => now()]);
                    $this->audit->append(
                        module: 'legislature',
                        event: 'military_allocation.ended',
                        payload: ['allocation_id' => (string) $row->id, 'ends_on' => (string) $row->ends_on],
                        ref: 'F-LEG-046',
                        jurisdictionId: (string) $row->jurisdiction_id,
                    );
                    $ended++;
                });
            }
            if ($progress !== null) {
                $progress($ended, $lapsed);
            }
            if ($rows->count() < self::CHUNK) {
                break;
            }
        }

        // An appropriation enacted after its allocation ended lapses now.
        $lastId = '00000000-0000-0000-0000-000000000000';   // the lowest id: an empty text is not an id on PostgreSQL
        while (true) {
            $late = DB::table('military_allocations as a')
                ->join('budget_lines as l', 'l.id', '=', 'a.budget_line_id')
                ->join('appropriations as p', 'p.id', '=', 'l.appropriation_id')
                ->where('a.status', self::ENDED)->where('p.status', 'active')->where('a.id', '>', $lastId)
                ->orderBy('a.id')->limit(self::CHUNK)->get(['a.id', 'a.budget_line_id']);
            if ($late->isEmpty()) {
                break;
            }
            foreach ($late as $row) {
                $lapsed += $this->lapseLine((string) $row->budget_line_id);
                $lastId = (string) $row->id;
            }
            if ($late->count() < self::CHUNK) {
                break;
            }
        }

        return ['ended' => $ended, 'lapsed' => $lapsed];
    }

    /** Lapse the active appropriation of one budget line. Returns 1 when one lapsed. */
    private function lapseLine(string $lineId): int
    {
        $appropriationId = DB::table('budget_lines')->where('id', $lineId)->value('appropriation_id');
        if ($appropriationId === null) {
            return 0;
        }

        return DB::table('appropriations')->where('id', $appropriationId)->where('status', 'active')
            ->update(['status' => 'lapsed', 'updated_at' => now()]) > 0 ? 1 : 0;
    }

    /** The last day of the current term, or null when none is on record. */
    private function termEnd(Legislature $legislature): ?CarbonImmutable
    {
        $raw = $legislature->getRawOriginal('term_ends_on');

        return $raw !== null && $raw !== '' ? CarbonImmutable::parse(substr((string) $raw, 0, 10), 'UTC')->startOfDay() : null;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->startOfDay();
    }

    /** The named currency, or the currency of the most encompassing jurisdiction (Art. V §5). */
    private function currencyId(array $payload): string
    {
        if (isset($payload['currency_id']) && is_string($payload['currency_id'])) {
            $id = DB::table('currencies')->where('id', $payload['currency_id'])->whereNull('deleted_at')->value('id');
            if ($id !== null) {
                return (string) $id;
            }
        }
        $rootId = DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')->value('id');
        $id = $rootId === null ? null : DB::table('currencies')->where('jurisdiction_id', $rootId)->whereNull('deleted_at')->value('id');
        if ($id === null) {
            throw new ConstitutionalViolation(
                __('This world has no currency yet. The root jurisdiction defines one (Art. V §5).'),
                'Art. V §5'
            );
        }

        return (string) $id;
    }
}
