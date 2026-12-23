<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0545: the host of a private room ended a person's broadcast. While this row stands, that
 * person cannot broadcast this room. The host takes the row away, and the person can start again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_broadcast_refusals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('room', 255);
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUuid('refused_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampsTz();
            $t->unique(['room', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_broadcast_refusals');
    }
};
