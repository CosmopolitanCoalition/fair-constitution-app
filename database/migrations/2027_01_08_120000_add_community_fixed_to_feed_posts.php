<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane age-and-article (W-0749, operator ruling 2026-12-14, article-community): an article
 * published to a community is fixed from that time.
 *
 *   community_fixed_at   when the article was published to a community. From then it cannot be
 *                        edited, unpublished or deleted. Null for every other post.
 *   community_fixed_ref  the community it was published to.
 *
 * Two nullable columns with no default and no backfill, so the change does not rewrite the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('feed_posts') && ! Schema::hasColumn('feed_posts', 'community_fixed_at')) {
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->timestampTz('community_fixed_at')->nullable();
                $t->uuid('community_fixed_ref')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('feed_posts') && Schema::hasColumn('feed_posts', 'community_fixed_at')) {
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->dropColumn(['community_fixed_at', 'community_fixed_ref']);
            });
        }
    }
};
