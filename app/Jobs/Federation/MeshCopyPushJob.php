<?php

namespace App\Jobs\Federation;

use App\Services\Federation\Copy\MeshCopy;
use App\Services\Federation\Handover\AuthorityHandovers;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Work row W-0996: sends the community rows that wait to the nodes this box copies to.
 *
 * Each filing starts this job after its commit (MeshCopy::kick), and the scheduler starts it each
 * minute (federation:copy:push). One job waits in the queue at a time; a filing made while a job
 * runs queues the next one. A run sends a bounded number of chunks to each node and commits the
 * mark after each chunk, so a stop costs one chunk. When rows still wait after a run, the job
 * queues itself again.
 */
class MeshCopyPushJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public readonly ?string $serverId = null) {}

    public function uniqueId(): string
    {
        return 'mesh-copy-push:'.($this->serverId ?? 'all');
    }

    public function handle(MeshCopy $copy, AuthorityHandovers $handovers): void
    {
        if (! MeshCopy::ready() || ! $handovers->federationOn()) {
            return;
        }
        $more = false;
        foreach ($copy->run($this->serverId) as $result) {
            // Rows are left and the other node answers: the next run continues. A node that does
            // not answer is tried again by the scheduler, not in a tight loop.
            $more = $more || (! $result['drained'] && $result['error'] === null);
        }
        if ($more) {
            self::dispatch($this->serverId);
        }
    }
}
