<?php

namespace App\Jobs\Assistant;

use App\Services\Assistant\Brain\CodingAgent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-0564 - writes one file the coding agent proposed and the owner approved on the screen. The
 * queue worker writes it, so the file belongs to the same user the agent program runs as. Every
 * gate is checked again when the job runs.
 */
class CodingAgentWriteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $approvalId)
    {
        $this->onQueue('long-running');
    }

    public function handle(CodingAgent $agent): void
    {
        $agent->applyWrite($this->approvalId);
    }
}
