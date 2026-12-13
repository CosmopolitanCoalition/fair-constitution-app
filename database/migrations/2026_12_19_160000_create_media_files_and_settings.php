<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0448: the integrity record of the video library, and its small settings.
 *
 *   - media_files     one row per library file. It holds the size and the
 *     SHA-256 the box recorded when the file landed, and the size and SHA-256
 *     a source list promised (when the source publishes one). The presence
 *     check compares the disk against this row, so a short or damaged file is
 *     found and fetched again.
 *   - media_settings  key and value. It holds the download source address the
 *     operator saved in Setup Step 2.
 *
 * Both creates are guarded, so a second run does nothing. The code that reads
 * these tables checks that they exist, so an older fixture still works.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_files')) {
            Schema::create('media_files', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // sha256 of dest: a fixed-width unique key for a long path
                $t->string('dest_key', 64)->unique('media_files_dest_key_unique');
                // relative to the library root
                $t->string('dest', 1024);
                // what a source list promised (null when the source has none)
                $t->bigInteger('expected_bytes')->nullable();
                $t->string('expected_sha256', 64)->nullable();
                // what the box recorded when the file landed
                $t->bigInteger('bytes')->nullable();
                $t->string('sha256', 64)->nullable();
                // sound | bad
                $t->string('state', 16)->default('sound');
                $t->timestampTz('landed_at')->nullable();
                $t->timestampTz('verified_at')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('media_settings')) {
            Schema::create('media_settings', function (Blueprint $t) {
                $t->string('key', 64)->primary();
                $t->text('value')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_settings');
        Schema::dropIfExists('media_files');
    }
};
