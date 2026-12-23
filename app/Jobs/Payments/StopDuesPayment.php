<?php

namespace App\Jobs\Payments;

use App\Services\Payments\PaymentSubscriptions;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-1104: ends the repeat payment of a membership that ended or moved to another level. A provider
 * that does not answer is asked again; a refusal is left for the officers with one plain line.
 */
class StopDuesPayment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $membershipId) {}

    /** @return list<int> the waits between the tries, in seconds */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(PaymentSubscriptions $subscriptions): void
    {
        $retry = $subscriptions->settle($this->membershipId);
        if ($retry && $this->job !== null && $this->attempts() < $this->tries) {
            $this->release($this->backoff()[min($this->attempts(), 4) - 1] ?? 1800);
        }
    }
}
