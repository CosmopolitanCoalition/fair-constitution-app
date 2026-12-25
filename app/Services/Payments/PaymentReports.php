<?php

namespace App\Services\Payments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0750, W-1046: the one record of a payment a provider reported.
 *
 * Two paths tell the node that a payment was made: the provider's signed notice, and the answer of
 * the provider when the payer comes back to the node. Both name the same payment (the checkout
 * session, the invoice or the capture), and payment_reports keeps one row for it, so a payment
 * that is reported twice is counted once. The row belongs to the owner of the account: a gift to
 * an organization is a record of that organization.
 */
class PaymentReports
{
    /** The months a gift chart shows. */
    public const CHART_MONTHS = 12;

    /** The columns of W-1046 and W-1104. Only a true answer is kept. */
    private static bool $kinds = false;

    /** The columns of a refund. Only a true answer is kept. */
    private static bool $refunds = false;

    /** The column of W-1120. Only a true answer is kept. */
    private static bool $tests = false;

    public static function refundsReady(): bool
    {
        if (self::$refunds && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$refunds = Schema::hasTable('payment_reports') && Schema::hasColumn('payment_reports', 'refunded_minor');
    }

    /** W-1120: is_test, for the open accounts. */
    public static function testsReady(): bool
    {
        if (self::$tests && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$tests = Schema::hasTable('payment_reports') && Schema::hasColumn('payment_reports', 'is_test');
    }

    public static function kindsReady(): bool
    {
        if (self::$kinds && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$kinds = Schema::hasTable('payment_reports') && Schema::hasColumn('payment_reports', 'kind')
            && Schema::hasTable('payment_buttons') && Schema::hasColumn('payment_buttons', 'kind');
    }

    /**
     * Keep one payment. False when it was kept before, or when it is no payment the node can read.
     *
     * @param  string  $payment  the provider's id of the payment, the same on both paths
     * @param  string|null  $notice  the provider's id of the notice, when a notice brought it
     * @param  array{amount_minor: int, currency: string, ref: ?string, button: ?string, subject: ?string, payer: ?string, paid_at: int}  $report
     */
    public function record(object $account, string $payment, ?string $notice, array $report): bool
    {
        if ($payment === '' || $report['amount_minor'] <= 0 || ! Money::known($report['currency']) || ! Schema::hasTable('payment_reports')) {
            return false;
        }
        $kinds = self::kindsReady();
        $button = $report['button'] !== null && Str::isUuid($report['button']) && Schema::hasTable('payment_buttons')
            ? DB::table('payment_buttons')->where('id', $report['button'])->where('account_id', $account->id)->first()
            : null;
        // A row kept before the payment itself was the key carries the id of its notice.
        if ($notice !== null && $notice !== $payment && DB::table('payment_reports')->where('account_id', $account->id)->where('event_id', $notice)->exists()) {
            return false;
        }
        $kind = $kinds ? ($button->kind ?? null) : null;
        $subject = $kinds && $kind === 'dues' && $report['subject'] !== null && Str::isUuid($report['subject']) ? strtolower($report['subject']) : null;
        $paidAt = Carbon::createFromTimestamp($report['paid_at'], 'UTC');

        // The report and what it changes for the membership are kept together: a retried notice does both or neither.
        return DB::transaction(function () use ($account, $button, $report, $payment, $paidAt, $kinds, $kind, $subject) {
            $kept = $this->keep($account, $button, $report, $payment, $paidAt, ($kinds ? ['kind' => $kind, 'subject_id' => $subject] : [])
                + (self::refundsReady() ? ['invoice_ref' => $report['invoice'] ?? null] : [])
                + (self::testsReady() ? ['is_test' => ($account->mode ?? 'live') !== 'live'] : []));
            if ($kept && $subject !== null && (string) $account->owner_type === 'organization' && $button->level_id !== null) {
                app(\App\Services\Organizations\OrgDues::class)->paid((string) $account->owner_id, $subject, (string) $button->level_id, (string) $button->interval, $report['amount_minor'], $report['currency'], $paidAt);
            }
            if ($button !== null && ($report['repeat'] ?? null) !== null) {
                app(PaymentSubscriptions::class)->keep((string) $account->id, (string) $button->id, $report['repeat'], $subject);
            }

            return $kept;
        });
    }

    /**
     * W-1046: the owner gave back this much of a payment so far. A gift chart and the raised sum go
     * down by it. Dues that were given back whole count as not paid.
     *
     * @param  array{refs: list<string>, amount_minor: int, currency: string}  $refund
     * @return bool|null null when no payment is kept under these ids; false when it was known before
     */
    public function refund(object $account, array $refund): ?bool
    {
        if (! self::refundsReady() || $refund['refs'] === [] || $refund['amount_minor'] <= 0) {
            return null;
        }

        return DB::transaction(function () use ($account, $refund) {
            $row = DB::table('payment_reports')->where('account_id', $account->id)->where('currency', $refund['currency'])
                ->where(fn ($q) => $q->whereIn('event_id', $refund['refs'])->orWhereIn('provider_ref', $refund['refs'])->orWhereIn('invoice_ref', $refund['refs']))
                ->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $minor = min((int) $row->amount_minor, $refund['amount_minor']);
            if ($minor <= (int) $row->refunded_minor) {
                return false; // the same notice again, or an older one
            }
            DB::table('payment_reports')->where('id', $row->id)->update(['refunded_minor' => $minor]);
            if ($minor === (int) $row->amount_minor && ($row->kind ?? null) === 'dues' && $row->subject_id !== null) {
                app(\App\Services\Organizations\OrgDues::class)->refunded((string) $row->subject_id, Carbon::parse($row->paid_at));
            }

            return true;
        });
    }

    /** One row for one payment: the provider's id of the payment is unique for the account. */
    private function keep(object $account, ?object $button, array $report, string $payment, Carbon $paidAt, array $more): bool
    {
        return DB::table('payment_reports')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'account_id' => $account->id, 'button_id' => $button?->id,
            'owner_type' => $account->owner_type, 'owner_id' => $account->owner_id, 'provider' => $account->provider,
            'amount_minor' => $report['amount_minor'], 'currency' => $report['currency'], 'event_id' => mb_substr($payment, 0, 120),
            'provider_ref' => $report['ref'],
            'payer_name' => $account->payer_names && $report['payer'] !== null ? mb_substr($report['payer'], 0, 120) : null,
            'paid_at' => $paidAt, 'created_at' => now(),
        ] + $more) > 0;
    }

    /**
     * W-1046: what one donation button received: the sum, the number of gifts and each of the last
     * months, the oldest first. The months before the first gift are left out. No giver is named.
     *
     * @return array{raised: int, gifts: int, months: list<array{month: string, minor: int}>}
     */
    public function gifts(string $ownerType, string $ownerId, string $buttonId, string $currency, ?Carbon $from = null, ?Carbon $until = null): array
    {
        if (! self::kindsReady()) {
            return ['raised' => 0, 'gifts' => 0, 'months' => []];
        }
        $first = now('UTC')->startOfMonth()->subMonths(self::CHART_MONTHS - 1);
        // A refund lowers the sum and its month. A gift that was given back whole is no gift.
        $net = self::refundsReady() ? '(amount_minor - COALESCE(refunded_minor, 0))' : 'amount_minor';
        $select = "COALESCE(SUM(CASE WHEN $net > 0 THEN 1 ELSE 0 END), 0) AS gifts, COALESCE(SUM($net), 0) AS raised";
        $bind = [];
        for ($i = 0; $i < self::CHART_MONTHS; $i++) {
            $select .= ", COALESCE(SUM(CASE WHEN paid_at >= ? AND paid_at < ? THEN $net ELSE 0 END), 0) AS m$i";
            array_push($bind, $first->copy()->addMonths($i), $first->copy()->addMonths($i + 1));
        }
        // Read by the index of the owner and the day.
        $row = DB::table('payment_reports')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('button_id', $buttonId)->where('currency', $currency)
            ->when($from !== null, fn ($q) => $q->where('paid_at', '>=', $from))->when($until !== null, fn ($q) => $q->where('paid_at', '<', $until))
            ->selectRaw($select, $bind)->first();
        $months = [];
        for ($i = 0; $i < self::CHART_MONTHS; $i++) {
            $minor = (int) $row->{"m$i"};
            if ($months !== [] || $minor > 0) {
                $months[] = ['month' => $first->copy()->addMonths($i)->format('Y-m'), 'minor' => $minor];
            }
        }

        return ['raised' => (int) $row->raised, 'gifts' => (int) $row->gifts, 'months' => $months];
    }
}
