<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0621 and W-0554: the music library.
 *
 *   - music_tracks          one row per sound file in a person's media folder, with the tags read
 *     from the file (title, artist, album, track number, length, how many sound tracks it holds).
 *     A bounded queued job fills it. The file stays on disk. The row only describes it.
 *   - music_scans           one row per person: where the reading of the folder stands, so a scan
 *     that stops goes on from the last finished chunk.
 *   - music_playlists       a list of tracks that one person owns. household_id set means the
 *     members of that household may read it and play it. Only the owner changes it.
 *   - music_playlist_items  the tracks of a playlist, in order.
 *   - music_rooms           a named room of a person or of a household, and the speaker in it.
 *     A room with no speaker plays on the display.
 *   - music_queues          what plays in one room: the list of tracks, the place in the list,
 *     playing or paused, and the volume.
 *
 * Every create is guarded, so a second run does nothing. It runs on Postgres and on SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('music_tracks')) {
            Schema::create('music_tracks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                // sha256 of path: a fixed-width unique key for a long path
                $t->string('path_key', 64);
                // relative to the person's media folder
                $t->string('path', 1024);
                $t->string('title', 200);
                $t->string('artist', 200)->nullable();
                $t->string('album', 200)->nullable();
                $t->unsignedInteger('track_no')->nullable();
                // seconds
                $t->unsignedInteger('duration')->nullable();
                // how many sound tracks the file holds; more than one gives the player a choice
                $t->unsignedSmallInteger('audio_streams')->default(1);
                $t->bigInteger('bytes')->default(0);
                $t->bigInteger('mtime')->default(0);
                // lower case title, artist, album and file name, for the search
                $t->string('search_text', 800);
                $t->timestampTz('scanned_at')->nullable();
                $t->timestampsTz();
                $t->unique(['user_id', 'path_key'], 'music_tracks_owner_path_unique');
                $t->index(['user_id', 'artist', 'album', 'track_no'], 'music_tracks_owner_order_idx');
                $t->index(['user_id', 'scanned_at'], 'music_tracks_owner_scanned_idx');
            });
        }

        if (! Schema::hasTable('music_scans')) {
            Schema::create('music_scans', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                // queued | running | done | failed
                $t->string('state', 16)->default('queued');
                // JSON list of folders still to read: [relative path, depth, offset]
                $t->text('pending')->nullable();
                $t->unsignedInteger('files_seen')->default(0);
                $t->unsignedInteger('chunks')->default(0);
                $t->string('error', 255)->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('music_playlists')) {
            Schema::create('music_playlists', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('name', 80);
                // null: the owner only. Set: the members of this household read and play it.
                $t->uuid('household_id')->nullable();
                $t->timestampsTz();
                $t->unique(['user_id', 'name'], 'music_playlists_owner_name_unique');
                $t->index('household_id', 'music_playlists_household_idx');
            });
        }

        if (! Schema::hasTable('music_playlist_items')) {
            Schema::create('music_playlist_items', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('playlist_id');
                $t->uuid('track_id');
                $t->unsignedInteger('position')->default(0);
                $t->timestampsTz();
                $t->index(['playlist_id', 'position'], 'music_playlist_items_order_idx');
                $t->index('track_id', 'music_playlist_items_track_idx');
            });
        }

        if (! Schema::hasTable('music_rooms')) {
            Schema::create('music_rooms', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // the person who made the room; the speaker is reached through this person's connected service
                $t->uuid('user_id');
                // null: the person's own room. Set: a room of this household.
                $t->uuid('household_id')->nullable();
                $t->string('name', 60);
                // the speaker id of the speaker output interface, or null when the room has no speaker
                $t->string('speaker_id', 160)->nullable();
                $t->string('speaker_name', 120)->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'household_id'], 'music_rooms_owner_idx');
                $t->index('household_id', 'music_rooms_household_idx');
            });
        }

        if (! Schema::hasTable('music_queues')) {
            Schema::create('music_queues', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // room:<room id>, speaker:<speaker id>:<person id> or screen:<person id>
                $t->string('room_key', 220)->unique('music_queues_room_unique');
                // the person who started what plays
                $t->uuid('user_id');
                // JSON list of track ids
                $t->text('items');
                $t->unsignedInteger('position')->default(0);
                // playing | paused | stopped
                $t->string('state', 16)->default('playing');
                $t->unsignedSmallInteger('volume')->nullable();
                // grows on every change, so a display sees that something changed
                $t->unsignedInteger('version')->default(0);
                $t->timestampsTz();
                $t->index('user_id', 'music_queues_owner_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (['music_queues', 'music_rooms', 'music_playlist_items', 'music_playlists', 'music_scans', 'music_tracks'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
