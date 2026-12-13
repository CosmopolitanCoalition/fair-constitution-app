<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Join requests and peer links.
 *
 * A join request asks for a link to one of four kinds of target: a community, a household, an
 * organization, or one person. The target is on this node or on another node. The approver of
 * the target approves it, refuses it, or approves it with fewer permissions.
 *
 * A peer link is the approved permission. Both sides hold a row with the same wire_id. Either
 * side can end it. A link moves no data by itself.
 *
 * join_link_events keeps every step: sent, received, approved, refused, withdrawn, ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('join_requests')) {
            Schema::create('join_requests', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The same value on both nodes. A second message with this value never makes a second row.
                $t->uuid('wire_id')->unique();
                $t->string('direction', 8); // local | outgoing | incoming
                $t->string('kind', 12); // community | household | organization | person
                $t->uuid('target_id')->nullable(); // the household, organization or person on this node
                $t->string('target_ref', 190)->nullable(); // what the sender typed to name a target on another node
                $t->string('target_label', 160);
                $t->uuid('requester_user_id')->nullable(); // set when the person who asks is on this node
                $t->string('requester_name', 160);
                $t->uuid('peer_server_id')->nullable(); // the other node, for outgoing and incoming rows
                $t->string('peer_name', 160)->nullable();
                $t->json('scopes'); // what is asked for
                $t->json('granted_scopes')->nullable(); // what the approver allowed
                $t->string('message', 500)->nullable();
                $t->string('status', 10)->default('pending'); // pending | approved | refused | withdrawn
                $t->uuid('decided_by_user_id')->nullable();
                $t->string('decided_by_name', 160)->nullable();
                $t->string('decision_note', 300)->nullable();
                $t->timestampTz('decided_at')->nullable();
                // The message this node still has to deliver to the other node: request | decision | withdraw.
                $t->string('owed', 10)->nullable();
                $t->timestampsTz();
                $t->index(['requester_user_id', 'status']);
                $t->index(['kind', 'target_id', 'status']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('peer_links')) {
            Schema::create('peer_links', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique(); // the wire_id of the request that made this link
                $t->uuid('join_request_id');
                $t->string('direction', 8); // local | outgoing | incoming
                $t->string('kind', 12);
                $t->uuid('target_id')->nullable();
                $t->string('target_label', 160);
                $t->uuid('requester_user_id')->nullable();
                $t->string('requester_name', 160);
                $t->uuid('peer_server_id')->nullable();
                $t->string('peer_name', 160)->nullable();
                $t->json('scopes'); // what the link allows
                $t->string('status', 8)->default('active'); // active | ended
                $t->string('ended_side', 10)->nullable(); // requester | target
                $t->uuid('ended_by_user_id')->nullable();
                $t->string('ended_by_name', 160)->nullable();
                $t->timestampTz('ended_at')->nullable();
                // Set to "end" while the other node has not yet been told that the link ended.
                $t->string('owed', 10)->nullable();
                $t->timestampsTz();
                $t->index(['requester_user_id', 'status']);
                $t->index(['kind', 'target_id', 'status']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('join_link_events')) {
            Schema::create('join_link_events', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->index();
                $t->string('event', 20);
                $t->uuid('actor_user_id')->nullable();
                $t->string('actor_name', 160)->nullable();
                $t->uuid('actor_server_id')->nullable();
                $t->json('detail')->nullable();
                $t->timestampTz('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('join_link_events');
        Schema::dropIfExists('peer_links');
        Schema::dropIfExists('join_requests');
    }
};
