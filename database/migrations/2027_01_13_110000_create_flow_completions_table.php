<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF2: one row per person and guided flow, written when the person finishes a PRACTICE run.
 *
 * passed       the check questions of the run all passed (a flow with no check passes by finishing)
 * right_count, question_count  the check answers right, of how many
 * flow_version the version of the flow file the run was on
 * finished_at  the last finish; passed_at the first finish that passed (kept once set)
 *
 * It grants nothing. Whether a passed practice counts as a role's training is an open question for
 * the operator; App\Services\Flows\Practice\PracticeCompletions::grants() is the one seam.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flow_completions')) {
            return;
        }
        Schema::create('flow_completions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('flow_id', 40);
            $t->unsignedInteger('flow_version')->default(1);
            $t->boolean('passed')->default(false);
            $t->unsignedSmallInteger('right_count')->default(0);
            $t->unsignedSmallInteger('question_count')->default(0);
            $t->timestampTz('finished_at');
            $t->timestampTz('passed_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'flow_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_completions');
    }
};
