<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Posts with a chosen audience. The author picks who reads a post: only the author, a household,
 * an organization, a circle of named people, a community, or everyone on this box.
 *
 * feed_circles and feed_circle_members hold the circles a person makes and names.
 * feed_posts holds posts and replies. A reply carries the id of its post in parent_id.
 * feed_reactions holds one reaction of a person on a post or a reply.
 * feed_hides holds the posts a reader removed from their own feed.
 * feed_reports holds a reader's report of a post, and what the person who handles it decided.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('feed_circles')) {
            Schema::create('feed_circles', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('owner_id')->index();
                $t->string('name', 80);
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        if (! Schema::hasTable('feed_circle_members')) {
            Schema::create('feed_circle_members', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('circle_id');
                $t->uuid('user_id')->index();
                $t->timestampTz('created_at')->nullable();
                $t->unique(['circle_id', 'user_id']);
            });
        }
        if (! Schema::hasTable('feed_posts')) {
            Schema::create('feed_posts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('author_id');
                $t->uuid('parent_id')->nullable(); // set on a reply: the post it answers
                $t->string('scope', 14); // me | household | organization | circle | community | public
                $t->uuid('scope_ref')->nullable(); // the household, organization, circle or community
                $t->text('body');
                $t->string('author_display', 120)->nullable(); // the public name used when the post went to a community
                $t->uuid('civic_thread_id')->nullable(); // the public square thread of a community post
                $t->uuid('civic_post_id')->nullable(); // the public square post of a community post
                $t->timestampTz('taken_down_at')->nullable();
                $t->uuid('taken_down_by')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                // The home feed reads each audience newest first.
                $t->index(['scope', 'scope_ref', 'created_at', 'id'], 'feed_posts_scope_time_idx');
                $t->index(['author_id', 'created_at', 'id'], 'feed_posts_author_time_idx');
                $t->index(['parent_id', 'created_at'], 'feed_posts_parent_time_idx');
            });
        }
        if (! Schema::hasTable('feed_reactions')) {
            Schema::create('feed_reactions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('post_id');
                $t->uuid('user_id');
                $t->string('kind', 12);
                $t->timestampTz('created_at')->nullable();
                $t->unique(['post_id', 'user_id']);
            });
        }
        if (! Schema::hasTable('feed_hides')) {
            Schema::create('feed_hides', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->uuid('post_id');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['user_id', 'post_id']);
            });
        }
        if (! Schema::hasTable('feed_reports')) {
            Schema::create('feed_reports', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('post_id');
                $t->uuid('reporter_id');
                $t->string('reason', 500);
                $t->string('status', 12)->default('open'); // open | taken_down | dismissed
                $t->uuid('decided_by')->nullable();
                $t->timestampTz('decided_at')->nullable();
                $t->timestampsTz();
                $t->unique(['post_id', 'reporter_id']);
                $t->index(['status', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['feed_reports', 'feed_hides', 'feed_reactions', 'feed_posts', 'feed_circle_members', 'feed_circles'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
