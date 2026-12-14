<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rooms of a household (W-0560, W-0562, W-0563, room-behaviour lane).
 *
 * home_rooms          one room of a household, with the rules the household sets for it
 * home_room_devices   a screen, a microphone, a speaker or a TV placed in a room
 * home_wake_windows   one short window in which the microphones of a household report one wake word
 * home_wake_reports   one microphone heard the wake word: its sound level, nothing it heard
 * home_room_turns     one turn of the assistant in a room, and the sound levels to return after it
 *
 * No row holds audio or words a person said. Wake windows and reports are removed after an hour.
 * Closed turns are removed after a day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('home_rooms')) {
            Schema::create('home_rooms', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id');
                $t->string('name', 60);
                // Rooms on the same floor count as near each other when two microphones tie.
                $t->smallInteger('floor')->nullable();
                $t->string('timezone', 64)->default('UTC');
                // Quiet hours as HH:MM in the room's time zone. Both empty means no quiet hours.
                $t->string('quiet_from', 5)->nullable();
                $t->string('quiet_to', 5)->nullable();
                $t->boolean('no_listening')->default(false);
                $t->boolean('no_camera')->default(false);
                // The volume, 0 to 100, the room's speakers and TV go down to while the assistant listens.
                $t->unsignedSmallInteger('duck_level')->default(15);
                $t->uuid('created_by');
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['household_id', 'deleted_at']);
            });
        }
        if (! Schema::hasTable('home_room_devices')) {
            Schema::create('home_room_devices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('room_id');
                $t->uuid('household_id');
                // screen, microphone, speaker or tv.
                $t->string('kind', 12);
                // A paired screen or microphone (device_pairings.id). Null for a speaker or a TV.
                $t->uuid('device_id')->nullable();
                // A speaker or a TV as the sound output names it, for example ha:media_player.kitchen.
                $t->string('speaker_id', 160)->nullable();
                // The person whose pairing or whose connected service reaches the device.
                $t->uuid('owner_id');
                $t->string('name', 80);
                $t->timestampsTz();
                $t->index('room_id');
                $t->index(['device_id', 'kind']);
                $t->index(['household_id', 'speaker_id']);
            });
        }
        if (! Schema::hasTable('home_wake_windows')) {
            Schema::create('home_wake_windows', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id');
                // Milliseconds since 1970, so a window shorter than a second is exact on every database.
                $t->bigInteger('opened_ms');
                $t->bigInteger('closes_ms');
                $t->uuid('winner_report_id')->nullable();
                $t->uuid('turn_id')->nullable();
                // loudest, nearest or lowest-id: the rule that chose the winner.
                $t->string('decided_by', 12)->nullable();
                $t->timestampTz('decided_at')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->index(['household_id', 'closes_ms']);
                $t->index('created_at');
            });
        }
        if (! Schema::hasTable('home_wake_reports')) {
            Schema::create('home_wake_reports', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('window_id');
                $t->uuid('household_id');
                $t->uuid('room_id');
                $t->uuid('device_id');
                // The owner of the microphone's key.
                $t->uuid('user_id');
                // Decibels above the room's own noise when the wake word was heard.
                $t->float('level');
                // waiting, takes or yields.
                $t->string('outcome', 8)->default('waiting');
                $t->timestampTz('created_at')->nullable();
                $t->index('window_id');
                $t->index('created_at');
            });
        }
        if (! Schema::hasTable('home_room_turns')) {
            Schema::create('home_room_turns', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id');
                $t->uuid('room_id');
                // The microphone that took the turn, and the owner of its key.
                $t->uuid('device_id');
                $t->uuid('user_id');
                // open, done, failed or timed_out.
                $t->string('status', 10)->default('open');
                $t->timestampTz('started_at');
                // An open turn past this time is closed by the sweep and its sound is returned.
                $t->timestampTz('ends_by');
                $t->timestampTz('ended_at')->nullable();
                // A JSON list: each speaker or TV, the level it had, and whether it was lowered and returned.
                $t->text('sound')->nullable();
                $t->timestampTz('restored_at')->nullable();
                $t->index(['status', 'ends_by']);
                $t->index(['household_id', 'started_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('home_room_turns');
        Schema::dropIfExists('home_wake_reports');
        Schema::dropIfExists('home_wake_windows');
        Schema::dropIfExists('home_room_devices');
        Schema::dropIfExists('home_rooms');
    }
};
