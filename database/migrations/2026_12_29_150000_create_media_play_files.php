<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane player-gaps (W-0745). How each file of an owner's media folder plays in a browser.
 *
 *   media_play_files   one row per file that was opened in the player or probed. It keeps what the
 *                      probe program read (container, video codec, sound codec) and the answer:
 *                      "direct" (the browser plays the file) or "convert" (the browser needs a copy).
 *                      The size and the change time of the file are kept, so a changed file is
 *                      probed again and a file that did not change is probed once.
 *                      A file that needs a copy also keeps its copy: the job that makes it, the
 *                      size of the copy, and the last time it was played. The copy is a file in the
 *                      play cache folder inside the owner's media folder. The oldest copy leaves
 *                      first when the cache is past its limit.
 *
 * media_files (W-0448) is the integrity record of the node's video library under one library
 * root. It is not used here: these files belong to one owner and live in that owner's folder.
 * No table holds a media file.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_play_files')) {
            return;
        }
        Schema::create('media_play_files', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // The owner of the file: a person or an organization (MediaOwnerFolder::OWNER_KINDS).
            $t->string('owner_kind', 12);
            $t->uuid('owner_id');
            // sha256 of the path: a fixed-width key for a long path.
            $t->string('path_key', 64);
            // The file, relative to the owner's media folder. Never an absolute path.
            $t->string('path', 1000);
            $t->bigInteger('bytes')->default(0);
            $t->bigInteger('mtime')->default(0);
            $t->string('container', 120)->nullable();
            $t->string('video_codec', 40)->nullable();
            $t->string('audio_codec', 40)->nullable();
            // direct | convert
            $t->string('verdict', 12)->nullable();
            // Set when the probe program read the file. Null when the answer came from the file name.
            $t->timestampTz('probed_at')->nullable();
            // The job that makes the copy, and the copy when it is ready.
            $t->uuid('copy_job_id')->nullable();
            $t->bigInteger('copy_bytes')->nullable();
            $t->timestampTz('copy_ready_at')->nullable();
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampsTz();
            $t->unique(['owner_kind', 'owner_id', 'path_key'], 'media_play_files_owner_path_unique');
            $t->index(['owner_kind', 'owner_id', 'copy_ready_at'], 'media_play_files_copies_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_play_files');
    }
};
