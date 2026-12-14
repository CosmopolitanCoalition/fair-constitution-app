<?php

namespace App\Console\Commands;

use App\Services\Workouts\ExerciseLibrary;
use Illuminate\Console\Command;

/**
 * Lane workout-model (W-0626): writes the shared exercise library.
 *
 *   php artisan workouts:library
 *
 * The rows come from App\Services\Workouts\ExerciseCatalogue. A row that is already there is
 * updated by its key, so the command can run again without making copies. The workouts page
 * also writes the library once, the first time it is opened on a node with no library yet.
 */
class WorkoutLibraryCommand extends Command
{
    protected $signature = 'workouts:library';

    protected $description = 'Write the shared exercise library. Safe to run again.';

    public function handle(ExerciseLibrary $library): int
    {
        if (! $library->ready()) {
            $this->error('The workout tables are missing. Run the migrations first.');

            return self::FAILURE;
        }
        $this->info('Exercises written: '.$library->seed());

        return self::SUCCESS;
    }
}
