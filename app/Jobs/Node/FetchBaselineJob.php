<?php

namespace App\Jobs\Node;

use App\Services\Node\BaselineFetch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;

/**
 * W-0794 - one bounded step of a map baseline fetch from a linked node.
 *
 * Each run fetches pages until its step time is used up (BaselineFetch::step), writing each page
 * to disk as it arrives. When more remains, the job sends itself again. A stopped worker loses at
 * most one page: the next run resumes from the size of the partial file. Only a fetch the node
 * operator started sends this job.
 */
class FetchBaselineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One try. A failed step is written on the run, and the operator starts it again. */
    public int $tries = 1;

    /** No time limit of the queue: the step bounds itself (config cga.baseline.step_seconds). */
    public int $timeout = 0;

    public function __construct(public readonly string $fetchId)
    {
        $this->onConnection('redis-long');
        $this->onQueue('long-running');
    }

    public function handle(BaselineFetch $fetch): void
    {
        if ($fetch->step($this->fetchId)) {
            // A busy source asked for a pause: the next step comes after it, and no worker waits.
            $next = self::dispatch($this->fetchId);
            if ($fetch->pause > 0) {
                $next->delay($fetch->pause);
            }
        }
    }

    public function failed(?\Throwable $e): void
    {
        // The message of a killed worker, handed out again by the queue hours later. The download
        // went on without it (BaselineFetch::wake), so it says nothing about the run of now.
        if ($e instanceof MaxAttemptsExceededException) {
            return;
        }
        app(BaselineFetch::class)->fail($this->fetchId, 'step_failed');
    }
}
