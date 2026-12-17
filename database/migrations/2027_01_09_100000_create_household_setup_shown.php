<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V2, lane people (W-0778, design S9.5). The step list hides some person steps
 * from a child by default (hidden_for). The head of a household switches each one on for the
 * children of that household. One row is one step switched on in one household, with the head
 * who set it. No row means the default of the step list.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('households') || Schema::hasTable('household_setup_shown')) {
            return;
        }
        Schema::create('household_setup_shown', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $t->string('step_id', 16); // a step id of resources/js/registry/setupSteps.json
            $t->uuid('set_by');
            $t->timestampsTz();
            $t->unique(['household_id', 'step_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_setup_shown');
    }
};
