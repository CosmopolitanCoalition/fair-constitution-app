<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0755 - the workflow editor. A routine is a trigger and a graph of steps.
 *
 * A routine may belong to a person, a household or an organization. It may start again every
 * few minutes, and it may start from an incoming hook address. Only the hash of the hook secret
 * is kept.
 *
 * A run keeps the place it stopped at, the values of its earlier steps, how many steps it took
 * and the time it wakes at. So a run goes on after a restart at the step it stopped on.
 * Each step record keeps the step id, its input and its output.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('routines') && ! Schema::hasColumn('routines', 'owner_kind')) {
            Schema::table('routines', function (Blueprint $t) {
                $t->string('owner_kind', 16)->default('person'); // person|household|organization
                $t->uuid('owner_id')->nullable(); // the household or organization; null for a person
                $t->unsignedInteger('repeat_minutes')->nullable(); // start again every this many minutes
                $t->timestampTz('next_repeat_at')->nullable();
                $t->string('hook_hash', 64)->nullable(); // sha256 of the secret of the hook address
                $t->string('hook_hint', 8)->nullable(); // the last four letters of the secret, to tell addresses apart
                $t->index(['owner_kind', 'owner_id']);
                $t->index(['enabled', 'next_repeat_at']);
                $t->unique('hook_hash');
            });
        }
        if (Schema::hasTable('routine_runs') && Schema::hasColumn('routine_runs', 'status') && ! Schema::hasColumn('routine_runs', 'flow_cursor')) {
            Schema::table('routine_runs', function (Blueprint $t) {
                $t->unsignedSmallInteger('flow_cursor')->nullable(); // the place in the stored steps of the step the run waits at
                $t->text('flow_values')->nullable(); // the values of earlier steps, as JSON
                $t->unsignedInteger('steps_taken')->default(0);
                $t->timestampTz('wake_at')->nullable(); // a wait step goes on at this time
                $t->string('waiting_kind', 12)->nullable(); // approval|time|question
                $t->uuid('question_id')->nullable(); // the question a choice step waits for
                $t->text('trigger_data')->nullable(); // what started the run, as JSON (a hook sends checked values)
                $t->index(['status', 'wake_at']);
            });
        }
        if (Schema::hasTable('routine_step_runs') && ! Schema::hasColumn('routine_step_runs', 'step_id')) {
            Schema::table('routine_step_runs', function (Blueprint $t) {
                $t->string('step_id', 40)->nullable();
                $t->text('input')->nullable(); // JSON
                $t->text('output')->nullable(); // JSON
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('routine_step_runs') && Schema::hasColumn('routine_step_runs', 'step_id')) {
            Schema::table('routine_step_runs', fn (Blueprint $t) => $t->dropColumn(['step_id', 'input', 'output']));
        }
        if (Schema::hasTable('routine_runs') && Schema::hasColumn('routine_runs', 'flow_cursor')) {
            Schema::table('routine_runs', function (Blueprint $t) {
                $t->dropIndex(['status', 'wake_at']);
                $t->dropColumn(['flow_cursor', 'flow_values', 'steps_taken', 'wake_at', 'waiting_kind', 'question_id', 'trigger_data']);
            });
        }
        if (Schema::hasTable('routines') && Schema::hasColumn('routines', 'owner_kind')) {
            Schema::table('routines', function (Blueprint $t) {
                $t->dropUnique(['hook_hash']);
                $t->dropIndex(['owner_kind', 'owner_id']);
                $t->dropIndex(['enabled', 'next_repeat_at']);
                $t->dropColumn(['owner_kind', 'owner_id', 'repeat_minutes', 'next_repeat_at', 'hook_hash', 'hook_hint']);
            });
        }
    }
};
