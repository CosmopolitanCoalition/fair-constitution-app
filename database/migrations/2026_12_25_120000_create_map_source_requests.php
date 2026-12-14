<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0610 - map data from a linked node.
 *
 * One row is one request to copy the map data from a node this node is linked to. The node
 * operator makes the request on the map data page. A queued step copies the map in bounded
 * pages through the existing foundation transfer (FoundationDrainService) and writes its
 * progress here. A request never starts by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('map_source_requests')) {
            return;
        }
        Schema::create('map_source_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id'); // the linked node the map comes from
            $t->string('node_name', 160)->nullable();
            $t->uuid('requested_by')->nullable();
            // requested | copying | done | failed | stopped
            $t->string('state', 12)->default('requested');
            $t->string('reason', 60)->nullable(); // why a request failed or stopped
            $t->json('tables')->nullable(); // per table: status, rows copied, rows in all
            $t->bigInteger('rows_copied')->default(0);
            $t->integer('steps')->default(0);
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            $t->index(['state', 'created_at']);
            $t->index('server_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('map_source_requests');
    }
};
