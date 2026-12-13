<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0601 - a routine step may call a tool of the assistant.
 * A run keeps its state, so it can wait at a step for the owner's approval and go on later.
 * Each step of a run gets one record with its outcome.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('routine_runs') && ! Schema::hasColumn('routine_runs', 'status')) {
            Schema::table('routine_runs', function (Blueprint $t) {
                $t->string('status', 12)->default('done'); // done|waiting|resuming|rejected|expired|timeout|stopped
                $t->uuid('waiting_approval_id')->nullable(); // the approval request the run waits for
                $t->text('steps_left')->nullable(); // the steps from the waiting step on, as they were when the run started
                $t->unsignedSmallInteger('step_offset')->default(0); // the place of the first of those steps in the routine
                $t->index(['status', 'created_at']);
            });
        }
        if (Schema::hasTable('routine_runs') && ! Schema::hasTable('routine_step_runs')) {
            Schema::create('routine_step_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('routine_run_id')->constrained('routine_runs')->cascadeOnDelete();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->unsignedSmallInteger('position'); // 0 is the first step
                $t->string('kind', 16); // the step kind: say, events, ..., tool
                $t->string('tool', 64)->nullable(); // the tool id for a tool step
                $t->string('outcome', 16); // ran|ran_preapproved|approved|waiting|skipped|rejected|expired|failed|timeout
                $t->string('reason', 64)->nullable(); // why a step was skipped or did not run
                $t->text('said')->nullable(); // what the step answered
                $t->unsignedInteger('ms')->default(0); // how long the step took
                $t->uuid('approval_id')->nullable();
                $t->timestampsTz();
                $t->index(['routine_run_id', 'position']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('routine_step_runs');
        if (Schema::hasTable('routine_runs') && Schema::hasColumn('routine_runs', 'status')) {
            Schema::table('routine_runs', function (Blueprint $t) {
                $t->dropIndex(['status', 'created_at']);
                $t->dropColumn(['status', 'waiting_approval_id', 'steps_left', 'step_offset']);
            });
        }
    }
};
