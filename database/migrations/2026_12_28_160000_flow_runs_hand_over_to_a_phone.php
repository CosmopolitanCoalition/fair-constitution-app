<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The first start goes on, on a phone: the hand-over code of a run the box holds
 * (App\Services\Flows\BoxClaim::offer). Three empty columns; no row is changed.
 *
 * On a new box this file runs before the one that makes the table (2027_01_13_100000), which has the
 * columns itself. Here they are added to a table that is there already.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flow_runs') || Schema::hasColumn('flow_runs', 'handover_hash')) {
            return;
        }
        Schema::table('flow_runs', function (Blueprint $t) {
            $t->string('handover_hash', 64)->nullable();
            $t->timestampTz('handover_ends_at')->nullable();
            $t->string('handover_by', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('flow_runs') && Schema::hasColumn('flow_runs', 'handover_hash')) {
            Schema::table('flow_runs', fn (Blueprint $t) => $t->dropColumn(['handover_hash', 'handover_ends_at', 'handover_by']));
        }
    }
};
