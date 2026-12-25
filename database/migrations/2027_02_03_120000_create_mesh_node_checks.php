<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1116 - the last answer of each linked node to the short question "are you there"
 * (App\Services\Mesh\NodeChecks). One row for each node. No row of another table is read or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mesh_node_checks')) {
            return;
        }
        Schema::create('mesh_node_checks', function (Blueprint $t) {
            $t->uuid('server_id')->primary();
            $t->string('result', 12); // answers | no_answer | refused | links_off | fault
            $t->timestampTz('since'); // when this result was first seen
            $t->timestampTz('checked_at');
            // What the node said about its version, null when it said nothing.
            $t->string('rules_version', 120)->nullable();
            $t->string('app_release', 120)->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mesh_node_checks');
    }
};
