<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resource offers between linked nodes, and the resource settings of a node (W-0506).
 *
 * resource_offer_wires: one offer that travels over the signed peer channel. A row with
 * direction "out" is an offer this node sent to a linked node. A row with direction "in" is an
 * offer another node sent to this node. An incoming row is a marked copy: it names its source
 * node and never changes a local offer.
 *
 * resource_settings: one row per node. The community targets (copies per item of data, the
 * share per member, the least a member host must offer) and the node owner's own lower limits
 * on what the box may lend. Every limit is a number of bytes, set by a person, or empty.
 *
 * community_node_roles: the roles a community gives to larger member nodes: backup host, relay
 * or compute helper. One row per link and role.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('resource_offer_wires')) {
            Schema::create('resource_offer_wires', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id'); // the same value on both nodes
                $t->string('direction', 3); // out | in
                $t->uuid('offer_id')->nullable(); // out: the local offer
                $t->uuid('link_id'); // the peer_links row on this node
                $t->uuid('peer_server_id'); // the other node
                $t->string('peer_name', 160)->nullable();
                $t->string('resource', 12); // storage | backup | model | relay
                $t->unsignedBigInteger('amount'); // bytes offered
                $t->unsignedBigInteger('taken')->default(0); // bytes taken
                $t->uuid('use_id')->nullable(); // out: the resource_offer_uses row made by the answer
                $t->string('status', 10); // offered | taken | declined | withdrawn | ended
                $t->string('owed', 10)->nullable(); // offer | answer | withdraw | end: a message not delivered yet
                $t->uuid('sent_by_user_id')->nullable();
                $t->timestampsTz();
                $t->unique(['direction', 'peer_server_id', 'wire_id']);
                $t->index(['link_id', 'status']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('resource_settings')) {
            Schema::create('resource_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->unsignedSmallInteger('replication_target')->nullable(); // copies of each item of data the community aims for
                $t->unsignedBigInteger('member_quota')->nullable(); // bytes of storage one member may hold at most
                $t->unsignedBigInteger('member_minimum')->nullable(); // bytes of storage a member host offers at least
                $t->unsignedBigInteger('own_disk_limit')->nullable(); // the owner's own ceiling on lent disk
                $t->unsignedBigInteger('own_memory_limit')->nullable(); // the owner's own ceiling on lent memory
                $t->uuid('updated_by_user_id')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('community_node_roles')) {
            Schema::create('community_node_roles', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id'); // the community link of the member node
                $t->string('role', 16); // backup_host | relay | compute_helper
                $t->uuid('set_by_user_id')->nullable();
                $t->timestampsTz();
                $t->unique(['link_id', 'role']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('community_node_roles');
        Schema::dropIfExists('resource_settings');
        Schema::dropIfExists('resource_offer_wires');
    }
};
