<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0545, between two boxes: a person on another box asks to broadcast a room of this box.
 *
 * "in" is a request that came to this box, which holds the room. Its host allows or refuses it.
 * "out" is the request of a person of this box for a room that another box holds.
 * Both boxes keep one row with the same ref. The row also says whether that person is live now.
 *
 * A new table, and one empty column on room_broadcasts. No existing row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_cohosts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('direction', 3); // in | out
            $t->uuid('ref'); // the id the asking box gave the request; the same on both boxes
            $t->uuid('peer_server_id');
            $t->string('peer_name', 160);
            $t->string('room', 255);
            $t->string('room_title', 160)->nullable(); // out only: the name of the room, given with a yes
            $t->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete(); // out only: the person who asked
            $t->string('person', 255)->nullable(); // in only: the name the person has in the room, as the other box gave it
            $t->string('person_name', 160);
            $t->string('status', 10)->default('asked'); // asked | allowed | refused | withdrawn (withdrawn on the asking box only)
            $t->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampTz('told_at')->nullable(); // in only: when the other box took the newest decision
            $t->uuid('broadcast_id')->nullable(); // the broadcast that runs under this request, as the asking box names it
            $t->text('places')->nullable(); // in only: the kinds of place the broadcast goes to
            $t->string('watch_url', 500)->nullable(); // in only: the page on the other box where people watch
            $t->timestampTz('live_since')->nullable();
            $t->timestampTz('lease_until')->nullable(); // until when the broadcast counts as live without news; the asking box stops it then
            $t->timestampsTz();
            $t->unique(['direction', 'peer_server_id', 'ref']);
            // One request a person and room: "person" is empty on the asking box, "user_id" is empty on the box of the room.
            $t->unique(['peer_server_id', 'room', 'person']);
            $t->unique(['user_id', 'room']);
            $t->index(['direction', 'room', 'status']);
        });
        Schema::table('room_broadcasts', function (Blueprint $t) {
            // On the asking box: the request this broadcast runs under.
            $t->uuid('cohost_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_broadcasts', fn (Blueprint $t) => $t->dropColumn('cohost_id'));
        Schema::dropIfExists('room_cohosts');
    }
};
