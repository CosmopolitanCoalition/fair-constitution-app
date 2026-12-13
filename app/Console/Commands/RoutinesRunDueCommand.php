<?php

namespace App\Console\Commands;

use App\Services\Routines\Routines;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class RoutinesRunDueCommand extends Command
{
    protected $signature = 'routines:run-due';

    protected $description = 'Start each routine whose time of day has come, once per day';

    public function handle(Routines $routines): int
    {
        // A node that has not made the routines table yet has nothing to run.
        if (! Schema::hasTable('routines')) {
            return self::SUCCESS;
        }
        $this->info('Routines started: '.$routines->runDue());

        return self::SUCCESS;
    }
}
