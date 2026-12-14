<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane box-files (W-0741): copies from a USB drive of the display box into a person's media folder.
 *
 * One row is one copy of one file or one folder. The node reads the drive through the box's device
 * service, one bounded range at a time, and writes a ".part" file in the media folder. The size of that
 * file is where the copy goes on after a stop. The row keeps the list of files and the progress, so the
 * display shows how far the copy is, how fast it goes and how long it still takes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('box_copies')) {
            return;
        }
        Schema::create('box_copies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            // The id of the display's device key, and the caller's level, as the box checks them on each read.
            $t->string('display', 60);
            $t->string('caller_level', 12);
            // The drive id (for example sdb1), its label, and the path of the file or folder on the drive.
            $t->string('drive', 20);
            $t->string('drive_label', 120)->default('');
            $t->text('source_path');
            // The folder in the media folder the copy goes to, relative to the media folder.
            $t->text('target');
            // True when one file is copied, false for a folder.
            $t->boolean('single')->default(false);
            // The files to copy, as a JSON list of {path, size}. Bounded by the copy file limit.
            $t->longText('files');
            $t->unsignedInteger('files_total')->default(0);
            $t->unsignedInteger('files_done')->default(0);
            $t->unsignedBigInteger('bytes_total')->default(0);
            $t->unsignedBigInteger('bytes_done')->default(0);
            // running, stopped, done or failed.
            $t->string('status', 12)->default('running');
            $t->text('message')->nullable();
            // The mark of the current chain of steps. A step of an older chain ends at once.
            $t->string('chain', 32);
            // When the current run began and the bytes done then, for the speed and the time left.
            $t->timestampTz('run_started_at')->nullable();
            $t->unsignedBigInteger('run_bytes_start')->default(0);
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            $t->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('box_copies');
    }
};
