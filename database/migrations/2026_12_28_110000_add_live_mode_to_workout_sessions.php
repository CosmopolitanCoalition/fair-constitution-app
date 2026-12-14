<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane workout-mode (W-0628, W-0629): the live state of a running workout, kept on the node so the
 * TV and the phone show the same session.
 *
 * live_index        the place of the current exercise in the plan of the day, from 0.
 * live_set          the number of the current set of that exercise, from 1.
 * live_rev          a count that goes up with each change, so two screens that act at the same
 *                   moment do not both record a set.
 * paused_at         when the person paused the workout, or null.
 * rest_ends_at      the server end time of the rest between two sets, or null.
 * rest_left_seconds the seconds of rest that were left when the workout was paused.
 * rest_timer_id     the timer (person_timers) that rings at the end of the rest, or null.
 *
 * workout_sessions_one_running  a partial unique index: one running session per person, so two
 *                   screens that start a workout at the same moment cannot both start one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workout_sessions')) {
            return;
        }
        $add = [
            'live_index' => fn (Blueprint $t) => $t->unsignedSmallInteger('live_index')->default(0),
            'live_set' => fn (Blueprint $t) => $t->unsignedSmallInteger('live_set')->default(1),
            'live_rev' => fn (Blueprint $t) => $t->unsignedInteger('live_rev')->default(0),
            'paused_at' => fn (Blueprint $t) => $t->timestampTz('paused_at')->nullable(),
            'rest_ends_at' => fn (Blueprint $t) => $t->timestampTz('rest_ends_at')->nullable(),
            'rest_left_seconds' => fn (Blueprint $t) => $t->unsignedInteger('rest_left_seconds')->nullable(),
            'rest_timer_id' => fn (Blueprint $t) => $t->uuid('rest_timer_id')->nullable(),
        ];
        foreach ($add as $column => $make) {
            if (! Schema::hasColumn('workout_sessions', $column)) {
                Schema::table('workout_sessions', function (Blueprint $t) use ($make) {
                    $make($t);
                });
            }
        }
        // PostgreSQL and SQLite both take a partial unique index. A running session closes the old way
        // (state set to done or stopped), so the index holds at most one row per person.
        if (in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            Schema::getConnection()->statement("CREATE UNIQUE INDEX IF NOT EXISTS workout_sessions_one_running ON workout_sessions (user_id) WHERE state = 'running'");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('workout_sessions')) {
            return;
        }
        if (in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            Schema::getConnection()->statement('DROP INDEX IF EXISTS workout_sessions_one_running');
        }
        foreach (['live_index', 'live_set', 'live_rev', 'paused_at', 'rest_ends_at', 'rest_left_seconds', 'rest_timer_id'] as $column) {
            if (Schema::hasColumn('workout_sessions', $column)) {
                Schema::table('workout_sessions', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
