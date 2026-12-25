<?php

namespace App\Services\PublicFinance;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Bill;
use App\Models\Law;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\BillService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane public-finance (W-0703): the schedule of a revenue act or a borrowing act.
 *
 * A member files the schedule (F-TRE-005). The schedule rides an ordinary bill through the
 * existing bill path: committee, floor vote, and for a bicameral legislature the agreement of
 * both chambers, all as the bill code already does it. Nothing exists in the treasury until the
 * bill is enacted. On enactment BillService calls onBillResolved, and only then the revenue
 * stream with its levy, or the borrowing authority, is written under the enacting act. A bill
 * that fails leaves the schedule lapsed and writes nothing.
 */
class FinanceActSchedules
{
    public const FORM = 'F-TRE-005';

    public const BASES = ['income', 'transaction', 'property', 'per_capita', 'custom'];

    public const PAYERS = ['residents', 'organizations'];

    public const PERIODS = ['year', 'quarter', 'month'];

    public function __construct(
        private readonly BillService $bills,
        private readonly TreasuryOffice $office,
    ) {}

    /**
     * File a schedule and introduce its bill.
     *
     * @return array{schedule_id:string, bill_id:string, kind:string, status:string}
     */
    public function propose(Legislature $legislature, LegislatureMember $member, string $kind, array $input): array
    {
        $schedule = match ($kind) {
            'revenue'   => $this->revenueSchedule($input),
            'borrowing' => $this->borrowingSchedule($input),
            default     => throw new ConstitutionalViolation(__('A finance act is a revenue act or a borrowing act.'), 'CGA Forms Catalog ('.self::FORM.')'),
        };

        $currencyId = isset($input['currency_id']) && DB::table('currencies')->where('id', (string) $input['currency_id'])->exists()
            ? (string) $input['currency_id']
            : $this->office->rootCurrencyId();

        if ($currencyId === null) {
            throw new ConstitutionalViolation(__('This world has no currency yet. The root jurisdiction defines one first.'), 'Art. V §5');
        }

        [$title, $text] = $kind === 'revenue' ? $this->revenueText($schedule) : $this->borrowingText($schedule);

        $bill = $this->bills->introduce($legislature, $member, [
            'title'    => $title,
            'law_text' => $text,
            'act_type' => Bill::TYPE_ORDINARY,
        ]);

        $id = (string) Str::uuid();
        DB::table('finance_act_schedules')->insert([
            'id'              => $id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'legislature_id'  => (string) $legislature->id,
            'bill_id'         => (string) $bill->id,
            'kind'            => $kind,
            'schedule'        => json_encode($schedule),
            'currency_id'     => $currencyId,
            'status'          => 'pending',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return ['schedule_id' => $id, 'bill_id' => (string) $bill->id, 'kind' => $kind, 'status' => 'pending'];
    }

    /**
     * Called by BillService when a floor vote on a bill closes. An enacted bill puts its schedule
     * in force. A failed bill lapses it. A bill with no schedule is left alone.
     */
    public function onBillResolved(Bill $bill, ?Law $law): void
    {
        if (! self::ready()) {
            return;
        }

        $row = DB::table('finance_act_schedules')->where('bill_id', (string) $bill->id)->where('status', 'pending')->lockForUpdate()->first();

        if ($row === null) {
            return;
        }

        if ($law === null || $bill->status !== Bill::STATUS_ENACTED) {
            DB::table('finance_act_schedules')->where('id', $row->id)->update(['status' => 'lapsed', 'updated_at' => now()]);

            return;
        }

        $schedule = json_decode((string) $row->schedule, true) ?: [];
        $resultId = $row->kind === 'revenue'
            ? $this->writeRevenue($row, $schedule, $law)
            : $this->writeBorrowing($row, $schedule, $law);

        if ($row->kind === 'revenue') {
            // Lane milestones (W-0706): the place's first revenue stream. A savepoint keeps a
            // milestone failure from undoing the enactment.
            try {
                DB::transaction(fn () => app(\App\Services\Milestones\PlaceMilestones::class)
                    ->afterRevenueStream((string) $row->jurisdiction_id, $resultId));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        DB::table('finance_act_schedules')->where('id', $row->id)->update([
            'status'     => 'in_force',
            'law_id'     => (string) $law->id,
            'result_id'  => $resultId,
            'updated_at' => now(),
        ]);
    }

    /**
     * Lane place-links: a bill that is withdrawn or tabled never reaches a floor vote, so
     * onBillResolved is never called for it. Its pending schedule lapses here and writes nothing.
     * Called by the Bill model when a bill's status changes to withdrawn or tabled.
     * A bill with no pending schedule is left alone.
     */
    public static function onBillEnded(Bill $bill): void
    {
        if (! self::ready() || ! in_array($bill->status, [Bill::STATUS_WITHDRAWN, Bill::STATUS_TABLED], true)) {
            return;
        }

        DB::table('finance_act_schedules')->where('bill_id', (string) $bill->getKey())->where('status', 'pending')
            ->update(['status' => 'lapsed', 'updated_at' => now()]);
    }

    /** True when the schedule table exists. Test fixtures that never load it skip the hook. */
    public static function ready(): bool
    {
        return Schema::hasTable('finance_act_schedules');
    }

    // ── Schedules ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function revenueSchedule(array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 160) {
            throw new ConstitutionalViolation(__('A revenue act names its revenue stream (up to 160 letters).'), 'Art. II §9 · as implemented');
        }

        $base = (string) ($in['base'] ?? '');
        if (! in_array($base, self::BASES, true)) {
            throw new ConstitutionalViolation(__('A levy names what it is measured on: income, transaction, property, per person or another base.'), 'Art. II §9 · as implemented');
        }

        $hasRate = isset($in['rate_percent']) && trim((string) $in['rate_percent']) !== '';
        $hasAmount = isset($in['amount']) && trim((string) $in['amount']) !== '';
        if ($hasRate === $hasAmount) {
            throw new ConstitutionalViolation(__('A levy has a rate or a fixed amount, and not both.'), 'Art. II §9 · as implemented');
        }
        if ($base === 'per_capita' && ! $hasAmount) {
            throw new ConstitutionalViolation(__('A levy per person is a fixed amount.'), 'Art. II §9 · as implemented');
        }

        $rate = '0';
        $amount = null;
        if ($hasRate) {
            $percent = TreasuryOffice::money($in['rate_percent'], true);
            if (bccomp($percent, '100', 6) === 1) {
                throw new ConstitutionalViolation(__('A rate is at most 100 percent.'), 'Art. II §9 · as implemented');
            }
            $rate = bcdiv($percent, '100', 6);
        } else {
            $amount = TreasuryOffice::money($in['amount']);
        }

        $payer = (string) ($in['payer_kind'] ?? '');
        if (! in_array($payer, self::PAYERS, true)) {
            throw new ConstitutionalViolation(__('A levy says who owes it: residents or organizations of the place.'), 'Art. II §9 · as implemented');
        }

        $period = (string) ($in['period_kind'] ?? '');
        if (! in_array($period, self::PERIODS, true)) {
            throw new ConstitutionalViolation(__('A levy is owed each year, each quarter or each month.'), 'Art. II §9 · as implemented');
        }

        return [
            'name'        => $name,
            'base'        => $base,
            'rate'        => $rate,
            'amount'      => $amount,
            'payer_kind'  => $payer,
            'period_kind' => $period,
            'starts_on'   => $this->date($in['starts_on'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function borrowingSchedule(array $in): array
    {
        $purpose = trim((string) ($in['purpose'] ?? ''));
        if ($purpose === '' || mb_strlen($purpose) > 240) {
            throw new ConstitutionalViolation(__('A borrowing act states its purpose (up to 240 letters).'), 'Art. II §9 · as implemented');
        }

        $months = (int) ($in['term_months'] ?? 0);
        if ($months < 1 || $months > 600) {
            throw new ConstitutionalViolation(__('A borrowing act states its term in months, from 1 to 600.'), 'Art. II §9 · as implemented');
        }

        return [
            'amount'      => TreasuryOffice::money($in['amount'] ?? ''),
            'term_months' => $months,
            'purpose'     => $purpose,
        ];
    }

    private function date(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return CarbonImmutable::now('UTC')->toDateString();
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) || ! checkdate((int) substr($text, 5, 2), (int) substr($text, 8, 2), (int) substr($text, 0, 4))) {
            throw new ConstitutionalViolation(__('A start date is written as year-month-day, for example 2027-01-01.'), 'Art. II §9 · as implemented');
        }

        return $text;
    }

    /** @return array{0:string, 1:string} */
    private function revenueText(array $s): array
    {
        $measure = $s['amount'] !== null
            ? __('a fixed amount of :amount', ['amount' => $s['amount']])
            : __(':value percent of the declared :value_2', ['value' => (rtrim(rtrim(bcmul($s['rate'], '100', 6), '0'), '.') ?: '0'), 'value_2' => \App\Support\CodeWords::of($s['base'])]);

        return [
            __('Revenue act: :name', ['name' => $s['name']]),
            __('This act creates the revenue stream ":name" with one levy. The levy is :measure. It is owed by :payer_kind of this jurisdiction, once each :period_kind, from :starts_on. A return is filed for each period. Filing or paying is never a condition of voting or candidacy, and the levy never attaches to the exercise of a civic right.', ['name' => $s['name'], 'measure' => $measure, 'payer_kind' => \App\Support\CodeWords::of($s['payer_kind']), 'period_kind' => \App\Support\CodeWords::of($s['period_kind']), 'starts_on' => $s['starts_on']]),
        ];
    }

    /** @return array{0:string, 1:string} */
    private function borrowingText(array $s): array
    {
        return [
            __('Borrowing act: :purpose', ['purpose' => $s['purpose']]),
            trans_choice('{1} This act authorises the treasury of this jurisdiction to borrow up to :amount for :term_months month, for this purpose: :purpose. The treasury officers may draw only what a lender has committed and never more than this amount.|[2,*] This act authorises the treasury of this jurisdiction to borrow up to :amount for :term_months months, for this purpose: :purpose. The treasury officers may draw only what a lender has committed and never more than this amount.', (int) $s['term_months'], ['amount' => $s['amount'], 'term_months' => $s['term_months'], 'purpose' => $s['purpose']]),
        ];
    }

    // ── Writes on enactment ──────────────────────────────────────────────

    private function writeRevenue(object $row, array $s, Law $law): string
    {
        $streamId = (string) Str::uuid();
        $now = now();

        DB::table('revenue_streams')->insert([
            'id'              => $streamId,
            'jurisdiction_id' => (string) $row->jurisdiction_id,
            'currency_id'     => (string) $row->currency_id,
            'name'            => (string) ($s['name'] ?? __('Revenue')),
            'kind'            => 'levy',
            'status'          => 'active',
            'enacting_act_id' => (string) $law->id,
            'schedule_id'     => (string) $row->id,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        DB::table('levies')->insert([
            'id'                => (string) Str::uuid(),
            'revenue_stream_id' => $streamId,
            'base'              => (string) ($s['base'] ?? 'custom'),
            'rate'              => (string) ($s['rate'] ?? '0'),
            'amount'            => $s['amount'] ?? null,
            // Art. II §8: a levy never attaches to the exercise of a civic right.
            'civic_exempt'      => true,
            'enacting_act_id'   => (string) $law->id,
            'payer_kind'        => (string) ($s['payer_kind'] ?? 'residents'),
            'period_kind'       => (string) ($s['period_kind'] ?? 'year'),
            'starts_on'         => (string) ($s['starts_on'] ?? $now->toDateString()),
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        return $streamId;
    }

    private function writeBorrowing(object $row, array $s, Law $law): string
    {
        $id = (string) Str::uuid();

        DB::table('borrowings')->insert([
            'id'              => $id,
            'jurisdiction_id' => (string) $row->jurisdiction_id,
            'currency_id'     => (string) $row->currency_id,
            'principal'       => (string) ($s['amount'] ?? '0'),
            'terms'           => sprintf('%d months. %s', (int) ($s['term_months'] ?? 0), (string) ($s['purpose'] ?? '')),
            'status'          => 'authorised',
            'enacting_act_id' => (string) $law->id,
            'committed'       => 0,
            'drawn'           => 0,
            'repaid'          => 0,
            'term_months'     => (int) ($s['term_months'] ?? 0),
            'purpose'         => (string) ($s['purpose'] ?? ''),
            'schedule_id'     => (string) $row->id,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return $id;
    }
}
