<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two-node check (W-0620, lane two-node-check).
 *
 * two_node_runs keeps one run of the check against one linked node: both node names, who ran
 * it, and when. two_node_steps keeps the result of each step of a run: seen working, the fault
 * found, not installed on this node, or not run with the reason. two_node_test_rows marks each
 * row the check made in another table, so the check removes only its own rows and a later run
 * finishes a removal that could not end.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('two_node_runs')) {
            Schema::create('two_node_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160);
                $t->string('here_name', 160);
                $t->uuid('by_user_id')->nullable();
                $t->string('by_name', 160)->nullable();
                $t->string('status', 10)->default('running'); // running | done
                $t->timestampTz('started_at');
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index('started_at');
            });
        }

        if (! Schema::hasTable('two_node_steps')) {
            Schema::create('two_node_steps', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('run_id')->index();
                $t->unsignedSmallInteger('position');
                $t->string('step', 32);
                $t->string('status', 14); // seen_working | fault | not_installed | skipped
                $t->string('detail', 600);
                $t->timestampTz('at');
                $t->timestampTz('created_at');
            });
        }

        if (! Schema::hasTable('two_node_test_rows')) {
            Schema::create('two_node_test_rows', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('run_id')->index();
                $t->string('table_name', 40);
                $t->string('row_id', 64);
                $t->string('note', 300)->nullable();
                $t->timestampTz('cleaned_at')->nullable();
                $t->timestampTz('created_at');
                $t->index(['cleaned_at', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('two_node_test_rows');
        Schema::dropIfExists('two_node_steps');
        Schema::dropIfExists('two_node_runs');
    }
};
