<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane middle-layer (W-0710): the closing of a dissolved middle layer.
 *
 * A passed disintermediation (F-LEG-030) dissolves a middle layer. Its children re-point to the
 * level above and its laws fold into each child (DisintermediationService). This migration adds
 * the closing that follows, as a bounded, resumable job:
 *
 * - layer_closures: one row per passed process. Its state is running, waiting or done.
 * - layer_closure_steps: one step per institution and per former child, with a count, a state and
 *   a resume cursor. Each batch of a step is one engine filing (F-LEG-046).
 * - layer_closure_marks: what the closing closed. A legislature, an executive, a court, or a judge's
 *   seat whose appointment ended. Each mark holds the date and the status the row had before.
 * - layer_record_copies: one copy of one record of the closed layer for one former child. A copy is
 *   made once (unique per child, kind and source). The original stays under the closed layer.
 * - layer_closure_cases: each open case of the closed court. It waits until its justices move it to
 *   the court of one former child by a recorded order (F-JDG-021).
 *
 * All five are new and small. No existing table is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('layer_closures')) {
            Schema::create('layer_closures', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('process_id')->unique();
                $t->uuid('intermediary_jurisdiction_id')->index();
                $t->uuid('encompassing_jurisdiction_id')->nullable();
                // The former children, as a JSON list of jurisdiction ids.
                $t->text('constituent_ids');
                // running, waiting (only people can finish what is left) or done.
                $t->string('status', 12)->default('running');
                $t->date('closed_on');
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('layer_closure_steps')) {
            Schema::create('layer_closure_steps', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('closure_id');
                $t->unsignedSmallInteger('position');
                $t->string('step_key', 80);
                // close_legislature, close_executive, close_judiciary, end_appointments,
                // copy_laws, copy_committees, copy_orders, copy_cases or list_cases.
                $t->string('kind', 24);
                // The former child a copy step writes to. Null for a step of the closed layer itself.
                $t->uuid('target_jurisdiction_id')->nullable();
                // pending, running, waiting or done.
                $t->string('state', 12)->default('pending');
                $t->unsignedInteger('done_count')->default(0);
                $t->unsignedInteger('total_count')->default(0);
                $t->unsignedInteger('batches')->default(0);
                // The last source id a batch finished. The next batch starts after it.
                $t->string('cursor', 64)->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->unique(['closure_id', 'step_key']);
                $t->index(['closure_id', 'position']);
            });
        }

        if (! Schema::hasTable('layer_closure_marks')) {
            Schema::create('layer_closure_marks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('closure_id');
                // legislature, executive, judiciary or judicial_seat.
                $t->string('subject_type', 24);
                $t->uuid('subject_id');
                // For a judicial seat: its court.
                $t->uuid('parent_id')->nullable();
                $t->uuid('jurisdiction_id')->nullable();
                // For a judicial seat: the judge whose appointment ended.
                $t->uuid('user_id')->nullable();
                $t->string('previous_status', 24)->nullable();
                $t->date('closed_on');
                $t->timestampsTz();
                $t->unique(['subject_type', 'subject_id']);
                $t->index(['closure_id', 'subject_type']);
                $t->index('user_id');
            });
        }

        if (! Schema::hasTable('layer_record_copies')) {
            Schema::create('layer_record_copies', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('closure_id');
                $t->uuid('process_id');
                // committee, executive_order or court_case.
                $t->string('source_type', 24);
                $t->uuid('source_id');
                $t->uuid('source_jurisdiction_id');
                $t->uuid('target_jurisdiction_id');
                $t->string('title', 255);
                $t->string('source_status', 24)->nullable();
                // The record and its history as JSON, as it stood on the day of the copy.
                $t->longText('snapshot');
                $t->timestampTz('copied_at');
                $t->timestampsTz();
                $t->unique(['target_jurisdiction_id', 'source_type', 'source_id'], 'layer_record_copies_once');
                $t->index(['closure_id', 'source_type', 'target_jurisdiction_id'], 'layer_record_copies_step');
                $t->index(['source_type', 'source_id']);
            });
        }

        if (! Schema::hasTable('layer_closure_cases')) {
            Schema::create('layer_closure_cases', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('closure_id');
                $t->uuid('case_id')->unique();
                $t->uuid('from_judiciary_id');
                $t->string('from_docket_no', 24)->nullable();
                // waiting or moved.
                $t->string('state', 12)->default('waiting');
                $t->uuid('to_jurisdiction_id')->nullable();
                $t->uuid('to_judiciary_id')->nullable();
                $t->string('new_docket_no', 24)->nullable();
                $t->uuid('ordered_by_user_id')->nullable();
                $t->timestampTz('ordered_at')->nullable();
                $t->text('reason')->nullable();
                $t->timestampsTz();
                $t->index(['closure_id', 'state']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('layer_closure_cases');
        Schema::dropIfExists('layer_record_copies');
        Schema::dropIfExists('layer_closure_marks');
        Schema::dropIfExists('layer_closure_steps');
        Schema::dropIfExists('layer_closures');
    }
};
