<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1119, lane 5: the streams that other tools send into a call. The one owner of this table is
 * App\Services\Rooms\StreamsIn.
 *
 *   status            open   the send address works
 *                     ended  it works no more. The row stays as the record of who sent and who let it in
 *   token_hash        the hash of the stream key. The key itself is shown one time and is never stored
 *   pull_hash         the hash of the one password the program of the call reads this stream with
 *   admitted_at       the host let it in. Null while it waits at the door
 *   seen_at           the last sign of life of the stream. Null while nothing was sent
 *   ingress_id        the tile in the call, from the call server. Null while there is none
 *   entered_at        when that tile was asked for
 *   entry_failed_at   when the last try to make the tile failed
 *
 * Cost: one new, empty table. No existing row of any table is read or written. No backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('room_streams_in')) {
            return;
        }
        Schema::create('room_streams_in', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('room', 255);
            $t->string('room_kind', 20);
            $t->uuid('room_id');
            $t->uuid('user_id');
            $t->string('name', 80);
            $t->string('status', 8);
            $t->string('token_hash', 64);
            $t->string('pull_hash', 64)->nullable();
            $t->boolean('muted')->default(false);
            $t->uuid('admitted_by_user_id')->nullable();
            $t->timestampTz('admitted_at')->nullable();
            $t->timestampTz('seen_at')->nullable();
            $t->string('ingress_id', 64)->nullable();
            $t->timestampTz('entered_at')->nullable();
            $t->timestampTz('entry_failed_at')->nullable();
            $t->uuid('ended_by_user_id')->nullable();
            $t->string('end_reason', 12)->nullable();
            $t->timestampTz('ended_at')->nullable();
            $t->timestampsTz();
            $t->index(['room_kind', 'room_id', 'status'], 'room_streams_in_room_index');
            $t->index(['status', 'created_at'], 'room_streams_in_status_index');
            $t->index(['user_id'], 'room_streams_in_user_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_streams_in');
    }
};
