<?php

namespace App\Jobs\Notifications;

use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\WebPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends the notifications that wait in the outbox (W-0548). It is the one queue job that sends.
 * A new notification starts it, so a call rings at once and does not wait for the next minute.
 * One run sends a bounded batch for a bounded time. What is left stays in the outbox, and the
 * scheduled command sends it on the next minute. One job waits in the queue at a time.
 */
class DeliverPushJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** Seconds the waiting lock lasts when no worker takes the job. */
    public int $uniqueFor = 60;

    /** Seconds one run may spend on sending. */
    private const SECONDS = 20;

    public function handle(AppNotificationService $notifications, WebPushService $transport): void
    {
        $notifications->deliverBatch($transport, self::SECONDS);
    }
}
