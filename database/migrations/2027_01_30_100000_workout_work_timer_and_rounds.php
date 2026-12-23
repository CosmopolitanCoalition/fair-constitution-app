<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workout routines (W-0628): a timed work step and rounds.
 *
 * workout_sessions.work_ends_at       the server end time of the timed step that runs now, or null.
 * workout_sessions.work_left_seconds  the seconds of work that were left when the workout was paused.
 * workout_program_days.rounds         how many times the list of exercises of the day is done, from 1.
 *
 * Existing rows need no work: the two session columns start empty and every day starts at one round.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('workout_sessions')) {
            if (! Schema::hasColumn('workout_sessions', 'work_ends_at')) {
                Schema::table('workout_sessions', function (Blueprint $t) {
                    $t->timestampTz('work_ends_at')->nullable();
                });
            }
            if (! Schema::hasColumn('workout_sessions', 'work_left_seconds')) {
                Schema::table('workout_sessions', function (Blueprint $t) {
                    $t->unsignedInteger('work_left_seconds')->nullable();
                });
            }
        }
        if (Schema::hasTable('workout_program_days') && ! Schema::hasColumn('workout_program_days', 'rounds')) {
            Schema::table('workout_program_days', function (Blueprint $t) {
                $t->unsignedSmallInteger('rounds')->default(1);
            });
        }
    }

    public function down(): void
    {
        foreach (['workout_sessions' => ['work_ends_at', 'work_left_seconds'], 'workout_program_days' => ['rounds']] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $t) use ($column) {
                        $t->dropColumn($column);
                    });
                }
            }
        }
    }
};
