<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane scheduled-stream (W-0645). A planned broadcast of a room: a start time, an end time, the
 * picture shape, the scene, and the places it goes. It belongs to a person or an organization.
 * user_id is the person whose connections send it and whose broadcast the scheduler starts.
 * The places are stored by name only. Their addresses are found at the start time, through the
 * same path a broadcast started by hand uses. A row never holds an address or a key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('broadcast_schedules')) {
            return;
        }
        Schema::create('broadcast_schedules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('owner_type', 16)->default('user'); // user | organization
            $t->uuid('owner_id');
            $t->string('room', 255);
            $t->uuid('jurisdiction_id')->nullable(); // set for a public room
            $t->string('title', 160);
            $t->string('framing', 10)->default('landscape'); // landscape | portrait
            $t->string('scene_id', 40)->nullable(); // one of the person's saved scenes
            $t->boolean('on_node')->default(true);
            $t->jsonb('targets'); // [{key, name}] for display; never an address
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->string('status', 12)->default('scheduled'); // scheduled | running | done | cancelled | failed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestampTz('next_try_at')->nullable();
            $t->string('last_error', 300)->nullable();
            $t->uuid('broadcast_id')->nullable(); // the room_broadcasts row the schedule started
            $t->string('stopped_by', 12)->nullable(); // schedule | owner | host | operator | call
            $t->uuid('cancelled_by')->nullable();
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            $t->index(['status', 'starts_at']);
            $t->index(['room', 'status', 'starts_at']);
            $t->index(['user_id', 'starts_at']);
            $t->index(['owner_type', 'owner_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_schedules');
    }
};
