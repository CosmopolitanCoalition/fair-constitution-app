<?php

namespace Database\Seeders;

use App\Services\Workouts\ExerciseLibrary;
use Illuminate\Database\Seeder;

/**
 * Lane workout-model (W-0626): writes the shared exercise library. Safe to run again.
 *
 *   php artisan db:seed --class=WorkoutLibrarySeeder
 */
class WorkoutLibrarySeeder extends Seeder
{
    public function run(): void
    {
        app(ExerciseLibrary::class)->seed();
    }
}
