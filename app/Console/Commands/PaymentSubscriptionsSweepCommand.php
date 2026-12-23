<?php

namespace App\Console\Commands;

use App\Services\Payments\PaymentSubscriptions;
use Illuminate\Console\Command;

/**
 * W-1104: payments:subscriptions-sweep asks the providers again to end the repeat payments they
 * have not ended yet. One payment per step, a bounded number per run, one line per 25 payments.
 */
class PaymentSubscriptionsSweepCommand extends Command
{
    protected $signature = 'payments:subscriptions-sweep {--limit=100 : the most payments one run asks about}';

    protected $description = 'End the repeat payments of memberships that ended (W-1104)';

    public function handle(PaymentSubscriptions $subscriptions): int
    {
        $start = microtime(true);
        $out = $subscriptions->sweep((int) $this->option('limit'), function (int $done, int $total) use ($start) {
            if ($done % 25 === 0 || $done === $total) {
                $spent = microtime(true) - $start;
                $this->line(sprintf('%d/%d  spent %ds  left about %ds', $done, $total, (int) $spent, (int) ($spent / $done * ($total - $done))));
            }
        });
        $this->line(sprintf('Done. %d payments asked about, %d ended, %d with a problem.', $out['done'], $out['ended'], $out['problems']));

        return self::SUCCESS;
    }
}
