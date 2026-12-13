<?php

namespace App\Jobs\Node;

use App\Services\Node\NodeMeasure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-0514 - a queue worker measures the container it runs in and stores one row.
 * `node:measure` sends this job, because a container can read only its own memory and process count.
 * One try: a missed sample is replaced by the next run.
 */
class MeasureSelfJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function handle(NodeMeasure $measure): void
    {
        if ($measure->ready()) {
            $measure->sampleSelf();
        }
    }
}
