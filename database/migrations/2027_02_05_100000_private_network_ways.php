<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1112 - the ways over the private network.
 *
 * node_network (one row): places is JSON, the address of each linked box as the meeting point gives it, with
 * the key that box proved. doors is JSON, what each linked box said about letting this box come in through it.
 * way_* is the box this box comes in through. carries is true while linked boxes may come in through this box.
 * node_network_members.way_in names the box a member comes in through: the rules open one port for that pair.
 * node_network_entries has one row for each box that comes in through this box.
 * The columns are empty or hold a fixed value, so no existing row is written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_network') && ! Schema::hasColumn('node_network', 'places')) {
            Schema::table('node_network', function (Blueprint $t) {
                $t->text('places')->nullable();
                $t->text('doors')->nullable();
                $t->boolean('carries')->default(false);
                $t->uuid('way_server_id')->nullable();
                $t->string('way_name', 200)->nullable();
                $t->string('way_host', 253)->nullable();
                $t->integer('way_port')->nullable();
                $t->string('way_state', 20)->nullable();
                $t->string('way_dns', 12)->nullable();
                $t->timestampTz('way_at')->nullable();
            });
        }
        if (Schema::hasTable('node_network_members') && ! Schema::hasColumn('node_network_members', 'way_in')) {
            Schema::table('node_network_members', function (Blueprint $t) {
                $t->uuid('way_in')->nullable();
            });
        }
        if (! Schema::hasTable('node_network_entries')) {
            Schema::create('node_network_entries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('server_id')->unique();
                $t->string('name', 200)->nullable();
                $t->text('names')->nullable();
                $t->integer('port')->unique();
                $t->string('status', 12)->default('active');
                $t->timestampTz('asked_at')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('node_network_entries');
        if (Schema::hasTable('node_network_members') && Schema::hasColumn('node_network_members', 'way_in')) {
            Schema::table('node_network_members', fn (Blueprint $t) => $t->dropColumn('way_in'));
        }
        if (Schema::hasTable('node_network') && Schema::hasColumn('node_network', 'places')) {
            Schema::table('node_network', fn (Blueprint $t) => $t->dropColumn(['places', 'doors', 'carries', 'way_server_id', 'way_name', 'way_host', 'way_port', 'way_state', 'way_dns', 'way_at']));
        }
    }
};
