<?php

namespace App\Jobs\Timers;

use App\Services\Timers\Timers;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Lane timers (W-0623): rings the timers that are due. A timer that starts asks for this job with
 * a delay that ends one second after its end time, so the queue wakes at that moment and does not
 * poll. The job runs one bounded pass of Timers::fireDue(). A pass that finds nothing due does
 * nothing, so an early or a second run is harmless.
 */
class RingTimersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function handle(Timers $timers): void
    {
        $timers->fireDue();
    }
}
