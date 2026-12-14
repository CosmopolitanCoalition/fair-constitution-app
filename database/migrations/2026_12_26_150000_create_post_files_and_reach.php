<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane posts-reach (W-0541): pictures, video and sound in posts, and posts that reach a linked node.
 *
 * feed_post_files     one file of a post. The bytes are on the private disk under posts/<post id>/<file id>.
 *                     The name a person gave is kept in the row only.
 * feed_circle_links   a person on another node, named in a circle through an approved link.
 * feed_remote_posts   a copy of a post that a linked node offered to this node. It is marked with
 *                     its source node, it is never a row of feed_posts, and it is replaced or
 *                     removed on each read from the source.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('feed_post_files')) {
            Schema::create('feed_post_files', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('post_id');
                $t->uuid('user_id'); // the author who added the file
                $t->string('kind', 8); // picture | video | sound
                $t->string('name', 180);
                $t->string('mime', 120);
                $t->unsignedBigInteger('bytes');
                $t->string('sha256', 64);
                $t->string('path', 255);
                $t->unsignedSmallInteger('position')->default(0);
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['post_id', 'deleted_at']);
            });
        }
        if (! Schema::hasTable('feed_circle_links')) {
            Schema::create('feed_circle_links', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('circle_id');
                $t->uuid('link_id'); // the peer_links row of the person on the other node
                $t->timestampTz('created_at')->nullable();
                $t->unique(['circle_id', 'link_id']);
                $t->index('link_id');
            });
        }
        if (! Schema::hasTable('feed_remote_posts')) {
            Schema::create('feed_remote_posts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id'); // the peer_links row on this node the copy came under
                $t->uuid('source_server_id');
                $t->string('source_node', 160)->nullable();
                $t->uuid('source_post_id');
                $t->string('author_name', 160);
                $t->string('scope', 14); // the audience of the post on its own node
                $t->text('body');
                $t->text('files')->nullable(); // the files the source listed: id, kind, mime, bytes, sha256, name
                $t->timestampTz('posted_at')->nullable();
                $t->timestampTz('fetched_at')->nullable();
                $t->timestampsTz();
                $t->unique(['link_id', 'source_post_id']);
                $t->index(['link_id', 'posted_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_remote_posts');
        Schema::dropIfExists('feed_circle_links');
        Schema::dropIfExists('feed_post_files');
    }
};
