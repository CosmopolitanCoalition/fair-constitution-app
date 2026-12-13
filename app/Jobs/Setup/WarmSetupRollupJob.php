<?php

namespace App\Jobs\Setup;

use App\Http\Controllers\SetupController;
use App\Services\Setup\SetupProgressRollup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Warm one setup progress snapshot off the request thread (G3).
 *
 * Dispatched on a COLD MISS by a poll handler so the whole-world scan happens
 * on the queue, never inside the poll request. The scheduled refresher keeps
 * the copies warm while a viewer is present; this only covers the first poll
 * after a restart or cache flush, so the page shows real numbers within a few
 * seconds instead of blocking on a planet scan.
 *
 * 'step4' | 'summary' | 'jurisdictions' | 'world' recompute through
 * SetupProgressRollup. 'autoscale' recomputes the Step 3 dashboard snapshot
 * through the existing viewer-gated refresher
 * (SetupController::refreshProgressSnapshot).
 *
 * WHY IT RUNS ON THE LONG QUEUE. The job used to ride the default queue. That
 * queue's connection hands a reserved job to a second worker after 90 seconds
 * (config/queue.php, redis retry_after), while this job allowed itself 120
 * seconds. A whole-world scan on a large or slow box passes 90 seconds, the
 * second delivery counted as attempt two of one, and the job was recorded as
 * failed while the first copy was still scanning. The long-running queue is
 * read through the redis-long connection (retry_after 4 hours), which is the
 * queue made for scans of this size. The timeout stays well below that.
 *
 * ONE SCAN PER KIND. The dispatch guard in the poll path lasts one minute. A
 * scan that takes longer would be queued again by the next poll. The lock in
 * handle() makes the second copy return at once instead of scanning beside
 * the first.
 */
class WarmSetupRollupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Seconds one scan may take. Must stay below the redis-long retry_after. */
    public const SCAN_SECONDS = 900;

    public int $tries = 1;

    public int $timeout = self::SCAN_SECONDS;

    public function __construct(public readonly string $kind)
    {
        $this->onQueue('long-running');
    }

    public function handle(SetupProgressRollup $rollups): void
    {
        // A kind this job does not know is dropped. Nothing to compute.
        if ($this->kind !== 'autoscale' && ! in_array($this->kind, SetupProgressRollup::KINDS, true)) {
            return;
        }

        // The lock expires on its own a little after the timeout, so a worker
        // killed mid-scan cannot block the next warm for long.
        $lock = Cache::lock('setup.rollup.scan.'.$this->kind, self::SCAN_SECONDS + 60);
        if (! $lock->get()) {
            return; // another copy is scanning this kind right now
        }

        try {
            if ($this->kind === 'autoscale') {
                app(SetupController::class)->refreshProgressSnapshot();

                return;
            }

            $rollups->refresh($this->kind);
        } finally {
            $lock->release();
        }
    }
}
