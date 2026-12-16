<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow 17 (W-0782): guest calls with no account.
 *
 *   guest_call_seats   one row per guest in one call. A guest has no users row. The row holds the
 *                      typed name, the room, the state (waiting, admitted, refused, removed, left),
 *                      the call identity, a hash of the browser session and a salted hash of the
 *                      address (never the address). user_id is filled when the guest makes an account.
 *   guest_call_rooms   one row per room where a host switched 'Stop new guests'.
 *
 * Both tables are new. Each create is guarded, so a second run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guest_call_seats')) {
            Schema::create('guest_call_seats', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('invite_id')->nullable()->index();
                $t->string('room_kind', 16);
                $t->uuid('room_entity_id');
                $t->string('matrix_room_id', 255)->nullable();
                $t->string('display_name', 40);
                $t->string('status', 12)->default('waiting');
                $t->string('identity', 80)->unique();
                $t->string('browser_hash', 64);
                $t->string('address_hash', 64)->nullable();
                $t->uuid('user_id')->nullable()->index();
                $t->uuid('decided_by_user_id')->nullable();
                $t->timestampTz('admitted_at')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampTz('last_seen_at')->nullable();
                $t->timestampsTz();
                $t->index(['room_kind', 'room_entity_id', 'status'], 'guest_call_seats_room_status');
                $t->index(['browser_hash', 'invite_id'], 'guest_call_seats_browser_invite');
                $t->index(['status', 'last_seen_at'], 'guest_call_seats_sweep');
            });
        }
        if (! Schema::hasTable('guest_call_rooms')) {
            Schema::create('guest_call_rooms', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('room_kind', 16);
                $t->uuid('room_entity_id');
                $t->timestampTz('stopped_at')->nullable();
                $t->uuid('stopped_by_user_id')->nullable();
                $t->timestampsTz();
                $t->unique(['room_kind', 'room_entity_id'], 'guest_call_rooms_room');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_call_rooms');
        Schema::dropIfExists('guest_call_seats');
    }
};
