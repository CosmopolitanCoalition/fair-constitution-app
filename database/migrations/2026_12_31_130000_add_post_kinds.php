<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane post-kinds (W-0751): the kind of a post, and the length and shape of a video file.
 *
 * feed_posts.kind            text | pictures | short_video | long_video | video | sound (PostKinds).
 *                            Null until it is written; the posts:kinds command fills older rows.
 *                            Three indexes let a view read one kind newest first inside each audience,
 *                            inside the author's own posts, and let the backfill find unfilled rows.
 * feed_post_files.duration_ms, width, height
 *                            the length and the shape of a video, when known.
 * feed_post_files.facts_from probe | browser: who read those facts.
 *
 * Every change is guarded, so a second run does nothing. It runs on Postgres and on SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Desk join with lane long-posts (W-0749): that lane adds feed_posts.kind first, for "article".
        // So the column and the indexes are made apart, each only when it is absent.
        if (Schema::hasTable('feed_posts') && ! Schema::hasColumn('feed_posts', 'kind')) {
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->string('kind', 12)->nullable();
            });
        }
        if (Schema::hasTable('feed_posts') && Schema::hasColumn('feed_posts', 'kind') && ! Schema::hasIndex('feed_posts', 'feed_posts_kind_time_idx')) {
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->index(['kind', 'created_at', 'id'], 'feed_posts_kind_time_idx');
                $t->index(['scope', 'scope_ref', 'kind', 'created_at'], 'feed_posts_scope_kind_time_idx');
                $t->index(['author_id', 'kind', 'created_at'], 'feed_posts_author_kind_time_idx');
            });
        }
        if (Schema::hasTable('feed_post_files') && ! Schema::hasColumn('feed_post_files', 'duration_ms')) {
            Schema::table('feed_post_files', function (Blueprint $t) {
                $t->unsignedInteger('duration_ms')->nullable();
                $t->unsignedInteger('width')->nullable();
                $t->unsignedInteger('height')->nullable();
                $t->string('facts_from', 8)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('feed_posts') && Schema::hasIndex('feed_posts', 'feed_posts_kind_time_idx')) {
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->dropIndex('feed_posts_kind_time_idx');
                $t->dropIndex('feed_posts_scope_kind_time_idx');
                $t->dropIndex('feed_posts_author_kind_time_idx');
            });
        }
        if (Schema::hasTable('feed_post_files') && Schema::hasColumn('feed_post_files', 'duration_ms')) {
            Schema::table('feed_post_files', function (Blueprint $t) {
                $t->dropColumn(['duration_ms', 'width', 'height', 'facts_from']);
            });
        }
    }
};
