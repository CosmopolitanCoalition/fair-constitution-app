<?php

namespace App\Jobs\Federation;

use App\Services\Federation\Copy\MeshCopyRestore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Work row W-0996: opens the rows this node keeps for another node, in bounded committed chunks.
 * With a place, the node that held the place is gone and this node takes the place when every
 * row is open (MeshCopyRestore::finishOpen). Without one, a handover brought the place already
 * and the rows written in between are opened. A run that leaves rows queues the next run.
 */
class MeshCopyApplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $serverId,
        public readonly ?string $rootId = null,
        public readonly ?string $userId = null,
        public readonly int $run = 1,
    ) {}

    public function handle(MeshCopyRestore $restore): void
    {
        if ($this->rootId !== null) {
            // finishOpen queues the next run itself while rows are left.
            $restore->finishOpen($this->serverId, $this->rootId, $this->userId);

            return;
        }
        $left = $restore->applyFrom($this->serverId, null)['left'];
        // A run that opens nothing more would repeat without end. The run count bounds the chain.
        if ($left > 0 && $this->run < 10000) {
            self::dispatch($this->serverId, null, null, $this->run + 1);
        }
    }
}
