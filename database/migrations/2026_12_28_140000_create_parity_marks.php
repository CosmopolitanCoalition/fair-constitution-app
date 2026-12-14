<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane parity-page (W-0632). The mark the node operator set on each row of the parity page:
 * seen or not seen, the day of the look, a short note, who set it and when.
 * One row for each feature. feature_id is an id of resources/registry/assistant_parity.json.
 * The table holds no personal data beyond the id of the operator who set the mark.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('parity_marks')) {
            return;
        }
        Schema::create('parity_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('feature_id', 80)->unique();
            $t->string('state', 12); // seen|not_seen
            // The day the operator looked at the feature for real.
            $t->date('looked_on')->nullable();
            $t->string('note', 300)->nullable();
            $t->uuid('marked_by');
            $t->timestampTz('marked_at');
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parity_marks');
    }
};
