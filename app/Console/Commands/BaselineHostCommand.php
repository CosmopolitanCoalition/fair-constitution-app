<?php

namespace App\Console\Commands;

use App\Services\Node\BaselineLoad;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * W-0794 - `baseline:host` is the door between the host step and the map baseline load. The web
 * process never runs the load program. scripts/ops/bundle_supervisor.py runs this command inside
 * the app container and runs the fixed load program itself on the host:
 *
 *   php artisan baseline:host claim               takes a fetched run; prints {"id": ..., "action": "baseline_load"} or {}
 *   php artisan baseline:host claim --no-load     the host step follows no load now: a run left in
 *                                                 `loading` is handed out again first, with "reclaimed": true
 *   php artisan baseline:host status <id>         prints {"stop": true} when the load must end
 *   php artisan baseline:host report <id> [--failed] --message=..   closes the run
 */
class BaselineHostCommand extends Command
{
    protected $signature = 'baseline:host
        {step : claim, status or report}
        {id? : The run id, for status and report}
        {--no-load : With claim: the host step follows no load now}
        {--failed : The load did not succeed}
        {--message= : One plain line about what happened}';

    protected $description = 'Hand the map baseline load to the host step and store what it reports';

    public function handle(BaselineLoad $load): int
    {
        $step = (string) $this->argument('step');
        if ($step === 'claim') {
            $plan = $load->claim((bool) $this->option('no-load'));
            $this->line($plan === null ? '{}' : (string) json_encode($plan, JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $id = (string) ($this->argument('id') ?? '');
        if (! Str::isUuid($id)) {
            $this->error(__('The run id is missing or not valid.'));

            return self::FAILURE;
        }
        if ($step === 'status') {
            $this->line((string) json_encode(['stop' => $load->shouldStop($id)]));

            return self::SUCCESS;
        }
        if ($step !== 'report') {
            $this->error(__('The step must be claim, status or report.'));

            return self::FAILURE;
        }
        $problem = $load->report($id, ! $this->option('failed'), mb_substr((string) ($this->option('message') ?? ''), 0, 300));
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $this->line('Stored.');

        return self::SUCCESS;
    }
}
