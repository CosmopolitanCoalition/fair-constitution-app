<?php

namespace Tests\Feature\Flows\Concerns;

use App\Services\Flows\FlowRuns;
use App\Services\Flows\Offers\FlowProgress;
use App\Services\Flows\Offers\LessonPractice;
use App\Services\Flows\Offers\OfferFacts;
use Illuminate\Support\Facades\Schema;

/**
 * The one builder of the tables the practice path of a guided flow reads and writes. Every flows test
 * that walks a practice run makes them here, so each test holds the same columns as a box that has run
 * its database update:
 *   flow_runs                                      the run
 *   flow_completions (with the first-try counts)   PracticeCompletions::record writes them on the first finish
 *   education_tracks, education_modules            PracticeTraining reads the lesson that names the flow
 *                                                  (education_modules.practice_flow, key, ordering); FlowLessons reads its title and the order of the track
 * A new column of the practice path is added here, once.
 */
trait PracticeTables
{
    protected function makePracticeTables(): void
    {
        foreach (['flow_runs', 'flow_completions', 'education_modules', 'education_tracks'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2027_01_13_100000_create_flow_runs_table',
            '2027_01_13_110000_create_flow_completions_table',
            '2027_01_14_100100_add_first_try_to_flow_completions',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The two tables the training gate reads to know a training is published (TrainingGateService::hasLiveTraining).
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('key')->nullable();
            $t->string('title')->nullable();
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_14_100200_add_practice_flow_to_education_modules.php'))->up();
        self::forgetPracticeAnswers();
    }

    protected function dropPracticeTables(): void
    {
        foreach (['flow_runs', 'flow_completions', 'education_modules', 'education_tracks'] as $table) {
            Schema::dropIfExists($table);
        }
        self::forgetPracticeAnswers();
    }

    /** Every kept "the table is there" answer of the practice path is read again. */
    protected static function forgetPracticeAnswers(): void
    {
        FlowRuns::forget();
        FlowProgress::reset();
        LessonPractice::reset();
        OfferFacts::reset();
    }
}
