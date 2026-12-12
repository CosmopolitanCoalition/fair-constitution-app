<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's broadcast of a room. The node's stream server receives it and sends it on to the
 * places the person chose. The addresses of those places hold stream keys, so they are stored sealed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_broadcasts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('room', 255)->nullable(); // the call room; empty when the picture comes from another tool
            $t->string('title', 160);
            $t->string('source', 8)->default('browser'); // browser (this app sends the room) | push (another tool or node sends RTMP)
            $t->string('framing', 10)->default('landscape'); // landscape | portrait
            $t->string('status', 10)->default('starting'); // starting | live | ended
            $t->boolean('on_node')->default(true); // people may watch on this node
            $t->jsonb('targets'); // [{key, name}] for display; never an address
            $t->text('sealed_addresses')->nullable();
            $t->string('push_token_hash', 64)->nullable();
            $t->string('ended_by', 12)->nullable(); // owner | host | operator | call
            $t->timestampTz('relay_seen_at')->nullable();
            $t->timestampTz('last_chunk_at')->nullable();
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('ended_at')->nullable();
            $t->timestampsTz();
            $t->index(['room', 'status']);
            $t->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_broadcasts');
    }
};
