<?php

namespace App\Jobs\Media;

use App\Services\Media\Details\MediaDetails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Lane media-details (W-0727): runs ONE step of a person's details run, then queues the next
 * step. A short pause between catalogue calls is held here. A long wait, asked for by the
 * catalogue, is a delayed job, so no worker sits idle through it.
 *
 * The step is committed before the next job is queued. A worker that stops loses one step at most.
 */
class LookUpMediaDetailsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** The longest pause held inside a job. A longer wait becomes a delayed job. */
    private const HOLD_MS = 2000;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public string $userId) {}

    public function handle(MediaDetails $details): void
    {
        $out = $details->step($this->userId);
        if (! $out['more']) {
            return;
        }
        $wait = max(0, (int) $out['wait_ms']);
        if ($wait <= self::HOLD_MS) {
            if ($wait > 0) {
                usleep($wait * 1000);
            }
            self::dispatch($this->userId);

            return;
        }
        // A queue that runs jobs at once cannot wait. The run stays "waiting" and Start, or the next
        // step after the time shown, goes on with it.
        if (config('queue.default') === 'sync') {
            return;
        }
        self::dispatch($this->userId)->delay(now()->addSeconds((int) ceil($wait / 1000)));
    }

    /** The last try failed. The run is marked as stopped. The person starts it again from the page. */
    public function failed(?\Throwable $e): void
    {
        app(MediaDetails::class)->halt($this->userId, 'stopped', 'The lookup stopped before the end. Press Start to go on.');
    }
}
