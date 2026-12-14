<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane media-copies (W-0754): post media stays on the owner's node, and a reader's node keeps a
 * copy for a time.
 *
 * On the node of a reader:
 *   post_media_copies   one kept copy of one file of a post from a linked node. It has a time to
 *                       live, the time it was last played and the time the owner's node last said
 *                       it is still valid. The bytes are on the copy disk under post-copies/.
 *   post_media_permits  the owner's node said yes to one reader for one file, until a time. A copy
 *                       is served only to a reader with a live permit.
 *   post_copy_settings  the size of the copy store and the times, set by the node operator. One row.
 *
 * On the node of the owner:
 *   post_media_holders  which linked node fetched which file, so the owner sees who holds a copy
 *                       and the node can tell them to remove it. `owed` is set while a removal
 *                       notice is not delivered yet.
 *   post_media_readers  the readers of the other node that asked under one link, as an opaque
 *                       value. A person link stands for one person: a second reader is refused.
 *
 * Five new small tables. No existing table is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('post_media_copies')) {
            Schema::create('post_media_copies', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id');
                $t->uuid('source_server_id');
                $t->uuid('source_post_id');
                $t->uuid('file_id');
                $t->string('mime', 100);
                $t->string('name', 190);
                $t->bigInteger('bytes');
                $t->string('sha256', 64);
                $t->string('path', 255);
                $t->string('state', 10)->default('filling'); // filling | complete
                $t->timestampTz('last_played_at')->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampTz('expires_at');
                $t->timestampsTz();
                $t->unique(['link_id', 'source_post_id', 'file_id']);
                $t->index('last_played_at');
                $t->index('expires_at');
                $t->index('checked_at');
            });
        }

        if (! Schema::hasTable('post_media_permits')) {
            Schema::create('post_media_permits', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id');
                $t->uuid('source_post_id');
                $t->uuid('file_id');
                $t->uuid('reader_user_id');
                $t->timestampTz('until');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['link_id', 'source_post_id', 'file_id', 'reader_user_id'], 'post_media_permits_unique');
                $t->index('until');
            });
        }

        if (! Schema::hasTable('post_copy_settings')) {
            Schema::create('post_copy_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->integer('max_mb')->nullable();
                $t->integer('ttl_hours')->nullable();
                $t->integer('permit_minutes')->nullable();
                $t->integer('recheck_minutes')->nullable();
                $t->uuid('updated_by_user_id')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('post_media_holders')) {
            Schema::create('post_media_holders', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id');
                $t->uuid('peer_server_id');
                $t->string('node_name', 160)->nullable();
                $t->uuid('post_id');
                $t->uuid('file_id');
                $t->timestampTz('first_at');
                $t->timestampTz('last_at');
                $t->string('owed', 10)->nullable(); // remove
                $t->timestampTz('owed_at')->nullable();
                $t->timestampTz('tried_at')->nullable();
                $t->timestampsTz();
                $t->unique(['link_id', 'post_id', 'file_id']);
                $t->index('post_id');
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('post_media_readers')) {
            Schema::create('post_media_readers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id');
                $t->string('reader_ref', 64);
                $t->timestampTz('first_at');
                $t->timestampTz('last_at');
                $t->unique(['link_id', 'reader_ref']);
            });
        }
    }

    public function down(): void
    {
        foreach (['post_media_readers', 'post_media_holders', 'post_copy_settings', 'post_media_permits', 'post_media_copies'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
