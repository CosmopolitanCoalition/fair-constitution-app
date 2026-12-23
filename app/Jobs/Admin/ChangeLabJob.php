<?php

namespace App\Jobs\Admin;

use App\Services\Admin\Lab\ChangeLab;
use App\Services\Admin\Lab\LabAgentBrain;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * W-0553, W-0564 - one step of the change lab that talks to box_admin: stage, apply, rollback or a
 * coding agent run. The queue worker does it, never the web request, the same as the coding agent
 * brain. Each step claims its row first, so a step never runs twice. The job is tried once.
 */
class ChangeLabJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $step, public readonly string $id, public readonly ?string $userId = null)
    {
        $this->onQueue('long-running');
    }

    public function handle(ChangeLab $lab): void
    {
        match ($this->step) {
            'stage' => $lab->stageNow($this->id),
            'apply' => $lab->applyNow($this->id),
            'rollback' => $lab->rollbackNow($this->id, (string) $this->userId),
            'agent' => app(LabAgentBrain::class)->runFiled($this->id),
            default => null,
        };
    }

    /** A step that broke leaves its row in a state the page can read, never in the middle. */
    public function failed(?\Throwable $e): void
    {
        $why = __('The step stopped with an error.');
        match ($this->step) {
            'stage' => DB::table('change_lab_proposals')->where('id', $this->id)->where('status', 'staging')->update(['status' => 'failed', 'result' => $why, 'updated_at' => now()]),
            'apply' => DB::table('change_lab_proposals')->where('id', $this->id)->whereIn('status', ['approved', 'applying'])->update(['status' => 'apply_failed', 'result' => $why.' '.__('Check the live code before you try again.'), 'updated_at' => now()]),
            'rollback' => DB::table('change_lab_proposals')->where('id', $this->id)->where('status', 'rolling_back')->update(['status' => 'applied', 'result' => $why.' '.__('The change may still be applied.'), 'updated_at' => now()]),
            'agent' => DB::table('coding_agent_runs')->where('id', $this->id)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'reason' => 'job-error', 'finished_at' => now(), 'updated_at' => now()]),
            default => null,
        };
    }
}
