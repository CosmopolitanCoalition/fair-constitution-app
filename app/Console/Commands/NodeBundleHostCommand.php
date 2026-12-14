<?php

namespace App\Console\Commands;

use App\Services\Node\BundlePrograms;
use Illuminate\Console\Command;

/**
 * W-0526 - `node:bundle-host` is the door between the host step and the requests the page records.
 * The web process never runs docker. The host step (scripts/ops/bundle_supervisor.py) runs this
 * command inside the app container, and runs docker itself on the host:
 *
 *   php artisan node:bundle-host list                    every program with its compose profile, services and data folders, as JSON
 *   php artisan node:bundle-host claim                   takes the oldest waiting request and prints its plan as JSON, or {} when none waits
 *   php artisan node:bundle-host report <id> --state=..  closes a request with what the host did and saw
 *   php artisan node:bundle-host report --program=<id> --state=..   a report the host makes on its own timer
 *
 * --state is JSON: {"services": {"mediamtx": {"running": true, "health": "healthy", "memory": "45MiB / 7.6GiB", "processes": 12}},
 * "folders": {"storage/app/broadcast": 12345}}. --failed marks a request that did not succeed.
 */
class NodeBundleHostCommand extends Command
{
    protected $signature = 'node:bundle-host
        {step : list, claim or report}
        {id? : The request id, for report}
        {--program= : The program, for a report the host makes on its own}
        {--failed : The host step did not succeed}
        {--message= : One plain line about what happened}
        {--state= : What the host saw, as JSON}';

    protected $description = 'Hand bundle program requests to the host step and store what it reports';

    public function handle(BundlePrograms $programs): int
    {
        $step = (string) $this->argument('step');
        if ($step === 'list') {
            $this->line((string) json_encode(BundlePrograms::plans(), JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if (! $programs->ready()) {
            $this->error('The table for the requests is missing. Run the database update first: php artisan migrate');

            return self::FAILURE;
        }
        if ($step === 'claim') {
            $plan = $programs->claim();
            $this->line($plan === null ? '{}' : (string) json_encode($plan, JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if ($step !== 'report') {
            $this->error('The step must be list, claim or report.');

            return self::FAILURE;
        }

        $state = json_decode((string) ($this->option('state') ?? '{}'), true);
        if (! is_array($state)) {
            $this->error('The state is not valid JSON.');

            return self::FAILURE;
        }
        $id = $this->argument('id');
        $problem = $programs->report(
            $id === null ? null : (string) $id,
            $this->option('program') === null ? null : (string) $this->option('program'),
            ! $this->option('failed'),
            (string) ($this->option('message') ?? ''),
            $state,
        );
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $this->line('Stored.');

        return self::SUCCESS;
    }
}
