<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1119, lane 3: the recording of a call or a meeting. The one owner of this table is
 * App\Services\Recordings\MeetingRecordings.
 *
 *   status    on       the browser of the person who records sends pieces now
 *             saving   it ended; the box makes one file of its parts
 *             ready    it ended and its files are in place
 *   parts     the files, in order: number, file name, type, bytes, and the times each one covers.
 *             A person who comes back after a reload goes on in a new part
 *   publish   what happens at the end of a public meeting: auto (the default) or manual. never for a private room
 *
 * Cost: one new, empty table. No existing row of any table is read or written. No backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meeting_recordings')) {
            return;
        }
        Schema::create('meeting_recordings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('room_kind', 20);
            $t->uuid('room_id');
            $t->string('title', 255);
            $t->boolean('is_private')->default(false);
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('status', 12);
            $t->text('parts')->nullable();
            $t->unsignedBigInteger('bytes')->default(0);
            $t->unsignedInteger('seconds')->default(0);
            $t->uuid('started_by_user_id')->nullable();
            $t->timestampTz('started_at');
            $t->timestampTz('last_piece_at')->nullable();
            $t->uuid('ended_by_user_id')->nullable();
            $t->timestampTz('ended_at')->nullable();
            $t->string('end_reason', 12)->nullable();
            $t->string('publish', 8);
            $t->uuid('published_by_user_id')->nullable();
            $t->timestampTz('published_at')->nullable();
            $t->uuid('public_record_id')->nullable();
            $t->uuid('project_id')->nullable();
            $t->timestampsTz();
            $t->index(['room_kind', 'room_id', 'status'], 'meeting_recordings_room_index');
            $t->index(['published_at'], 'meeting_recordings_published_index');
            $t->index(['status', 'updated_at'], 'meeting_recordings_status_index');
            $t->index(['started_by_user_id'], 'meeting_recordings_starter_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_recordings');
    }
};
