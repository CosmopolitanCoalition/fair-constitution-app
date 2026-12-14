<?php

namespace App\Jobs\Media;

use App\Services\Media\Worker\MediaWorker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Lane media-worker (W-0633). Runs ONE step of one media job, then MediaWorker queues the next
 * step with a new ticket. A kill loses the step in progress and nothing else.
 *
 * The ticket names the message that may run the next step. A message whose ticket is no longer
 * the job's ticket does nothing, so a job never runs in two chains at once.
 *
 * It rides the long-running queue on its own connection when the node has one, like the media
 * pulls, so a long step is not delivered twice. $tries = 1 and $timeout = 0: the step has its
 * own time limit in the runner, and the worker's kick sends a new message for a job whose message
 * was lost.
 */
class RunMediaJobStep implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $jobId, public readonly ?string $ticket = null)
    {
        if (config('queue.default') !== 'sync' && config('queue.connections.redis-long') !== null) {
            $this->onConnection('redis-long');
            $this->onQueue('long-running');
        }
    }

    public function handle(MediaWorker $worker): void
    {
        $result = $worker->step($this->jobId, $this->ticket);
        // Lane content-board (W-0639): a step that moved the job tells the open content boards. A plain step is spaced out per project.
        if (in_array($result, ['stepped', 'done', 'failed', 'stopped'], true)) {
            app(\App\Services\Media\Board\ContentBoardFeed::class)->jobMoved($this->jobId, $result === 'stepped');
        }
    }
}
