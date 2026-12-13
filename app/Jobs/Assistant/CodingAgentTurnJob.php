<?php

namespace App\Jobs\Assistant;

use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Brain\CodingAgent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-0564 - runs one assistant turn with the owner's coding agent. The web process files the run
 * and puts this job on the queue. The queue worker starts the agent program. It runs on the
 * long-running queue, whose workers set no time limit of their own: the owner's time limit stops
 * the program. The job is tried once, so a run never starts the program twice.
 */
class CodingAgentTurnJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $runId)
    {
        $this->onQueue('long-running');
    }

    public function handle(AssistantService $assistant): void
    {
        $assistant->agentTurn($this->runId);
    }

    /** A job that broke leaves its run closed as failed, never open. */
    public function failed(?\Throwable $e): void
    {
        app(CodingAgent::class)->finish($this->runId, 'failed', ['reason' => 'job-error']);
    }
}
