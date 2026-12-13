<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;
use Illuminate\Support\Facades\Queue;

/** Reads how many jobs wait on the queue and how many failed. */
class QueueState extends AdminAction
{
    public function id(): string
    {
        return 'queue_state';
    }

    public function name(): string
    {
        return 'Show queue state';
    }

    public function description(): string
    {
        return 'Shows how many background jobs wait and how many failed.';
    }

    public function changes(): bool
    {
        return false;
    }

    public function preview(array $args): string
    {
        return 'Count the waiting jobs on the default queue and the rows in the failed jobs list.';
    }

    public function phrases(): array
    {
        return ['queue state', 'queue status'];
    }

    public function run(array $args): string
    {
        $connection = (string) config('queue.default');
        $queue = (string) (config("queue.connections.$connection.queue") ?: 'default');
        try {
            $waiting = 'Waiting jobs on "'.$queue.'": '.Queue::size($queue).'.';
        } catch (\Throwable) {
            $waiting = 'The queue could not be reached.';
        }
        $failed = FailedJobs::table();

        return 'Queue connection: '.$connection.".\n".$waiting."\n"
            .($failed === null ? 'The failed jobs list cannot be read on this node.' : 'Failed jobs: '.$failed->count().'.');
    }
}
