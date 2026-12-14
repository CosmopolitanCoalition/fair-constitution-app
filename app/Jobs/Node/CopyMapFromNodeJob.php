<?php

namespace App\Jobs\Node;

use App\Services\Node\MapSourceCopy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-0610 - one bounded step of a map copy from a linked node.
 *
 * Each run copies a bounded number of pages (MapSourceCopy::step) and commits them. When more
 * pages remain, the job sends itself again. A stopped worker loses at most one step: the next
 * run resumes from the saved cursor. Only a request the node operator made sends this job.
 */
class CopyMapFromNodeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One try. A failed step is written on the request, and the operator asks again. */
    public int $tries = 1;

    public function __construct(public readonly string $requestId) {}

    public function handle(MapSourceCopy $copy): void
    {
        if ($copy->step($this->requestId)) {
            self::dispatch($this->requestId);
        }
    }

    public function failed(?\Throwable $e): void
    {
        app(MapSourceCopy::class)->fail($this->requestId, 'step_failed');
    }
}
