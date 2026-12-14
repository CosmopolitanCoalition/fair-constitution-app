<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0614 - a request between two nodes that do not know each other yet.
 *
 * The owner of one node enters the address of another node. Each node keeps one row for the
 * request, with the same wire_id. The row holds the other node's public key and the short
 * fingerprint made from both keys. The owners read the fingerprint to each other. The other node
 * becomes a known node (a federation_peers row) only when the owners of both nodes confirm. A
 * refusal, a key that changed or a fingerprint that does not match leaves no known-node row.
 *
 * join_requests is not used for this step: a join request travels only between nodes that
 * already know each other, and this row is the step that makes them know each other.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_connections')) {
            return;
        }
        Schema::create('node_connections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // The same value on both nodes. A message that arrives twice never makes a second row.
            $t->uuid('wire_id')->unique();
            $t->string('direction', 8); // outgoing | incoming
            $t->uuid('peer_server_id');
            $t->string('peer_name', 160)->nullable();
            $t->string('peer_url', 500)->nullable();
            $t->text('peer_public_key');
            // The fingerprint of the two keys, as the digits both owners read.
            $t->string('fingerprint', 64);
            $t->string('status', 10)->default('pending'); // pending | approved | refused
            $t->timestampTz('confirmed_here_at')->nullable();
            $t->uuid('confirmed_by_user_id')->nullable();
            $t->string('confirmed_by_name', 160)->nullable();
            $t->timestampTz('confirmed_there_at')->nullable();
            $t->string('refused_side', 6)->nullable(); // here | there
            $t->string('reason', 20)->nullable(); // refused | key_changed | mismatch | not_found | other_class
            $t->uuid('started_by_user_id')->nullable();
            $t->timestampTz('decided_at')->nullable();
            // The message this node still has to deliver to the other node: request | confirm | refuse.
            $t->string('owed', 8)->nullable();
            $t->timestampsTz();
            $t->index(['peer_server_id', 'status']);
            $t->index('owed');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_connections');
    }
};
