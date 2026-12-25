<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1114. The archive of own posts from other platforms. Three new tables; no existing row is touched.
 *
 * outside_archive_files holds one row for each export file: whose it is, how much of it arrived,
 * how far it is read and the counts. The export file itself is removed when it is read.
 *
 * outside_archive_posts holds one row for each post: the platform, its id there, the original date
 * and the text. owner_type is "user" or "organization". Only the owner reads a post until the owner
 * chooses otherwise (visibility).
 *
 * outside_archive_media holds the pictures, videos and sound files of a post. A file that the export
 * did not hold is "missing": another part of the same export can bring it later.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outside_archive_files')) {
            Schema::create('outside_archive_files', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 12);                  // user | organization
                $t->uuid('owner_id');
                $t->uuid('created_by');
                $t->string('origin', 8)->default('upload');    // upload | box (a file or folder already on this box)
                $t->string('name', 255);
                $t->string('path', 1000)->nullable();          // origin box: where it is on this box
                $t->string('platform', 16)->nullable();        // the one chosen, or the one the file shows
                $t->unsignedBigInteger('total_bytes')->default(0);
                $t->unsignedBigInteger('received_bytes')->default(0);
                $t->string('state', 12)->default('open');      // open | waiting | reading | stopped | failed | done | cancelled
                $t->boolean('include_messages')->default(false);
                $t->boolean('include_others')->default(false);
                $t->text('resume')->nullable();                // the place in the file, as JSON
                $t->text('counts')->nullable();                // the counts, as JSON
                $t->text('problems')->nullable();              // the first problems, as JSON codes
                $t->string('reason', 40)->nullable();          // why it stopped, as a code
                $t->uuid('run_id')->nullable();                // the row of the import page
                $t->timestampTz('lease_until')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['owner_type', 'owner_id', 'created_at'], 'outside_archive_files_owner_idx');
                $t->index(['state', 'updated_at'], 'outside_archive_files_state_idx');
            });
        }
        if (! Schema::hasTable('outside_archive_posts')) {
            Schema::create('outside_archive_posts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 12);
                $t->uuid('owner_id');
                $t->string('platform', 16);
                $t->char('source_key', 64);                    // the key of the import ledger
                $t->string('outside_id', 255)->nullable();     // the id on the platform, when the export names it
                $t->string('kind', 12);                        // post | video | story | answer | message
                $t->boolean('by_other')->default(false);       // written by another person
                $t->string('author', 200)->nullable();         // the name of that other person
                $t->string('place', 200)->nullable();          // the group, channel or conversation
                $t->text('body');
                $t->string('title', 500)->nullable();
                $t->string('link', 2000)->nullable();          // the address of the post on the platform
                $t->string('shared_link', 2000)->nullable();   // the address the post shared
                $t->string('outside_audience', 40)->nullable(); // who could see it there, in the platform's own word
                $t->timestampTz('posted_at');
                $t->string('visibility', 8)->default('owner'); // owner | members | public
                $t->uuid('feed_post_id')->nullable();          // the post of the home feed made from it
                $t->uuid('file_id')->nullable();               // the export file it came from; null for a read by connection
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id', 'platform', 'source_key'], 'outside_archive_posts_key_uq');
                $t->index(['owner_type', 'owner_id', 'posted_at', 'id'], 'outside_archive_posts_time_idx');
            });
        }
        if (! Schema::hasTable('outside_archive_media')) {
            Schema::create('outside_archive_media', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('post_id');
                $t->string('owner_type', 12);
                $t->uuid('owner_id');
                $t->string('platform', 16);
                $t->unsignedSmallInteger('position')->default(0);
                $t->string('state', 10)->default('waiting');   // waiting | kept | missing | refused | link
                $t->string('kind', 8)->nullable();             // picture | video | sound
                $t->string('name', 255)->nullable();
                $t->string('mime', 60)->nullable();
                $t->string('source_path', 1000)->nullable();   // its place in the export
                $t->string('source_title', 500)->nullable();   // or the title its file is named after
                $t->string('link', 2000)->nullable();          // its address on the platform
                $t->string('description', 1000)->nullable();
                $t->unsignedBigInteger('bytes')->nullable();
                $t->char('sha256', 64)->nullable();
                $t->string('path', 500)->nullable();           // on the archive disk
                $t->timestampsTz();
                $t->index(['post_id', 'position'], 'outside_archive_media_post_idx');
                $t->index(['owner_type', 'owner_id', 'platform', 'state', 'id'], 'outside_archive_media_state_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (['outside_archive_media', 'outside_archive_posts', 'outside_archive_files'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
