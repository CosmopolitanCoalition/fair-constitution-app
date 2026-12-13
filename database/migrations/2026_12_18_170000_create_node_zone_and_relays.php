<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The DNS zone of this node (W-0497) and the relay tunnels it serves or uses (W-0499).
 *
 * node_zone holds one row: the addresses of this box, the service records the operator switched
 * on, and the relay settings. The records of the zone are built from this row, from the approved
 * community links and from the live relays. A delegation is never stored, so it cannot outlive
 * its link.
 *
 * node_relays holds one row per relay tunnel on this box. role "relay": this box passes traffic
 * on for a linked box. role "client": this box is reached through a relay. The row holds public
 * keys and the address plan. The private key of this box is in the credential vault. secret_id
 * names that vault row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_zone')) {
            Schema::create('node_zone', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('ipv4', 45)->nullable(); // the public address of this box
                $t->string('ipv6', 45)->nullable();
                $t->string('lan_ipv4', 45)->nullable(); // the address of this box inside the home
                $t->json('services')->nullable(); // the service records that are on
                $t->json('child_addresses')->nullable(); // box id => the address of that child's name server
                $t->unsignedInteger('ttl')->default(3600);
                $t->string('relay_host', 253)->nullable(); // where a relayed box connects to
                $t->unsignedInteger('relay_port')->nullable();
                $t->string('relay_network', 18)->nullable(); // the private range of the tunnels, for example 10.88.0.0/24
                $t->uuid('updated_by')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('node_relays')) {
            Schema::create('node_relays', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id'); // the wire_id of the peer link this relay belongs to
                $t->uuid('link_id'); // the peer_links row on this node
                $t->string('role', 8); // relay | client
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->string('status', 8)->default('offered'); // offered | asked | active | ended
                $t->string('public_key', 64)->nullable(); // the tunnel public key of this box
                // The row in user_secrets that holds the tunnel private key of this box. It is never sent.
                $t->uuid('secret_id')->nullable();
                $t->string('peer_public_key', 64)->nullable();
                $t->string('network', 18)->nullable();
                $t->string('my_address', 45)->nullable();
                $t->string('peer_address', 45)->nullable();
                $t->string('endpoint', 260)->nullable(); // host:port of the relaying box
                $t->string('relayed_name', 255)->nullable(); // the tree name of the relayed box
                // Set to "end" while the other box has not yet been told that the relay ended.
                $t->string('owed', 8)->nullable();
                $t->uuid('created_by')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->unique(['wire_id', 'role']);
                $t->index(['role', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('node_relays');
        Schema::dropIfExists('node_zone');
    }
};
