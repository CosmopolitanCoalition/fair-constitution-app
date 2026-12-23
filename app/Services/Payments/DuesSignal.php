<?php

namespace App\Services\Payments;

use App\Jobs\Payments\StopDuesPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1104: the one call that every end of a membership and every change of its level makes. It reads
 * one small table and queues the job that speaks to the payment provider. It names no code that
 * reaches the network, so the practice scan of a form that ends a membership reads only this class.
 */
final class DuesSignal
{
    public const READY_KEY = 'payments.subscriptions.ready';

    /** True when this box has the table. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('payment_subscriptions');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    /** A membership ended or changed its level. A membership with no repeat payment costs one small read and no job. */
    public static function changed(string $membershipId): void
    {
        if (self::ready() && DB::table('payment_subscriptions')->where('subject_id', $membershipId)->whereIn('state', ['active', 'ending', 'stop'])->exists()) {
            StopDuesPayment::dispatch($membershipId)->afterCommit();
        }
    }
}
