<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane workout-model (W-0625, W-0626, W-0627): exercises, programs, days, sessions and sets.
 *
 * workout_exercises        the exercise library. A row with no user_id is part of the shared
 *                          library of plain facts (seeded by "workouts:library"). A row with a
 *                          user_id is a person's own entry. "slug" keys the shared rows so the
 *                          seed runs again without making copies.
 * workout_exercise_links   the address of a public video that one person put on one exercise.
 *                          Each person keeps their own link, so the shared library stays plain.
 * workout_programs         a program a person owns. Deleting one sets deleted_at. Its audience
 *                          is set through App\Services\Sharing\Audience (kind "program").
 * workout_program_days     the days of a program, in order.
 * workout_day_exercises    the exercises of one day, in order, with the plan: sets, repetitions,
 *                          weight or time, and the rest time. The exercise name is kept on the
 *                          row, so a day still reads when an exercise entry is removed.
 * workout_sessions         one run of a day by one person: started, ended and its state
 *                          (running, done, stopped). The program name and the day name are
 *                          kept on the row, so a session reads after its program is deleted.
 * workout_sets             what was done in a session: one row for each set, with the exercise
 *                          name kept on the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workout_exercises')) {
            Schema::create('workout_exercises', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id')->nullable();
                $t->string('slug', 80)->nullable()->unique('workout_exercises_slug_unique');
                $t->string('name', 120);
                $t->string('muscles', 200)->default('');
                $t->string('equipment', 120)->default('');
                $t->string('measure', 8)->default('reps');
                $t->string('description', 600)->default('');
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['user_id', 'name'], 'workout_exercises_user_name_idx');
            });
        }
        if (! Schema::hasTable('workout_exercise_links')) {
            Schema::create('workout_exercise_links', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->uuid('exercise_id');
                $t->string('url', 500);
                $t->timestampsTz();
                $t->unique(['user_id', 'exercise_id'], 'workout_exercise_links_user_ex_unique');
            });
        }
        if (! Schema::hasTable('workout_programs')) {
            Schema::create('workout_programs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('name', 120);
                $t->string('description', 600)->default('');
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['user_id', 'deleted_at'], 'workout_programs_user_idx');
            });
        }
        if (! Schema::hasTable('workout_program_days')) {
            Schema::create('workout_program_days', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('program_id');
                $t->unsignedSmallInteger('position')->default(0);
                $t->string('name', 80);
                $t->timestampsTz();
                $t->index(['program_id', 'position'], 'workout_program_days_program_idx');
            });
        }
        if (! Schema::hasTable('workout_day_exercises')) {
            Schema::create('workout_day_exercises', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('day_id');
                $t->uuid('exercise_id')->nullable();
                $t->string('exercise_name', 120);
                $t->unsignedSmallInteger('position')->default(0);
                $t->unsignedSmallInteger('sets')->default(1);
                $t->unsignedSmallInteger('reps')->nullable();
                $t->decimal('weight_kg', 7, 2)->nullable();
                $t->unsignedInteger('seconds')->nullable();
                $t->unsignedInteger('rest_seconds')->nullable();
                $t->string('note', 200)->default('');
                $t->timestampsTz();
                $t->index(['day_id', 'position'], 'workout_day_exercises_day_idx');
            });
        }
        if (! Schema::hasTable('workout_sessions')) {
            Schema::create('workout_sessions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->uuid('program_id')->nullable();
                $t->uuid('day_id')->nullable();
                $t->string('program_name', 120)->default('');
                $t->string('day_name', 80)->default('');
                $t->string('state', 12)->default('running');
                $t->timestampTz('started_at');
                $t->timestampTz('ended_at')->nullable();
                $t->string('note', 600)->default('');
                $t->timestampsTz();
                $t->index(['user_id', 'started_at'], 'workout_sessions_user_started_idx');
                $t->index(['user_id', 'state'], 'workout_sessions_user_state_idx');
            });
        }
        if (! Schema::hasTable('workout_sets')) {
            Schema::create('workout_sets', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('session_id');
                $t->uuid('exercise_id')->nullable();
                $t->string('exercise_name', 120);
                $t->unsignedSmallInteger('position')->default(0);
                $t->unsignedSmallInteger('set_number')->default(1);
                $t->unsignedSmallInteger('reps')->nullable();
                $t->decimal('weight_kg', 7, 2)->nullable();
                $t->unsignedInteger('seconds')->nullable();
                $t->timestampTz('done_at');
                $t->timestampsTz();
                $t->index(['session_id', 'position'], 'workout_sets_session_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (['workout_sets', 'workout_sessions', 'workout_day_exercises', 'workout_program_days', 'workout_programs', 'workout_exercise_links', 'workout_exercises'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
