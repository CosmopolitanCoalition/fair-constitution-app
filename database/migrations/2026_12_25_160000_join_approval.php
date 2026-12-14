<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approval of a new node by the body it joins (W-0615, operator ruling 2026-12-13).
 *
 * A node that reaches this one for the first time sends a join request in its handshake. The
 * request is a row in join_requests with node_join set. The key the node presented waits on the
 * request until the body approves. Then the node becomes a known node with that key.
 *
 * join_approval_settings keeps how each body takes new requests: "approve" (the default, the
 * body's own rule decides) or "open" (accepted at once). A change adds a row. The newest row for
 * a body (the highest seq) is its setting. Each row says who changed it and when.
 *
 * Only columns and a table are added. No link and no known node is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('join_requests')) {
            Schema::table('join_requests', function (Blueprint $t) {
                if (! Schema::hasColumn('join_requests', 'node_join')) {
                    // True when a whole node asks to join, in its handshake.
                    $t->boolean('node_join')->default(false);
                }
                if (! Schema::hasColumn('join_requests', 'node_public_key')) {
                    // The key the node presented. It is pinned only when the request is approved.
                    $t->text('node_public_key')->nullable();
                }
            });
        }

        if (! Schema::hasTable('join_approval_settings')) {
            Schema::create('join_approval_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('kind', 12); // community | household | organization | person
                $t->uuid('target_id')->nullable(); // null for the community of this node
                $t->string('mode', 8); // approve | open
                // The order of the changes of one body. The highest is the setting. Two changes in the same second still have an order.
                $t->unsignedBigInteger('seq')->default(1);
                $t->uuid('changed_by_user_id')->nullable();
                $t->string('changed_by_name', 160)->nullable();
                $t->timestampTz('created_at');
                $t->index(['kind', 'target_id', 'seq']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('join_approval_settings');
        if (Schema::hasTable('join_requests')) {
            foreach (['node_join', 'node_public_key'] as $column) {
                if (Schema::hasColumn('join_requests', $column)) {
                    Schema::table('join_requests', fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
