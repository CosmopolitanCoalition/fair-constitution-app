<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF1 (one guided-flow engine): one row per run of a guided flow, per holder AND per flow.
 * The holder is 'person:<user id>' (or 'box' for a flow a box runs before any account). A run is
 * keyed by holder, flow, run mode (real | practice) and subject (one bill, case or vote; '' for
 * none), so two flows of one person, or a practice and a real run of one flow, never mix.
 *
 * at        the step on screen, for resume
 * answers   the answers by step id
 * acts      the acts of the act steps by step id: status, pass and the engine's answer. An accepted
 *           act of the current pass is never filed again (reload, double submit).
 * pass      raised by a restart: the acts of an earlier pass stay as history.
 *
 * The first start keeps its own table (first_start_runs) for now; its step list is a flow file.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flow_runs')) {
            return;
        }
        Schema::create('flow_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('flow_id', 40);
            $t->unsignedInteger('flow_version')->default(1);
            $t->string('holder', 60);
            $t->uuid('user_id')->nullable()->index();
            $t->string('mode', 10)->default('real');
            $t->string('subject_ref', 120)->default('');
            $t->string('at', 40)->nullable();
            $t->jsonb('answers')->nullable();
            $t->jsonb('acts')->nullable();
            $t->unsignedInteger('pass')->default(1);
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            // The one lookup of the engine: a holder's run of a flow in a mode for a subject.
            $t->unique(['holder', 'flow_id', 'mode', 'subject_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_runs');
    }
};
