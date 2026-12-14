<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane long-posts (W-0749): articles, followers and new articles by mail.
 *
 * An article is a row of feed_posts with kind "article". It keeps the same audience rules as any
 * post. A draft has the audience "me", so only its author reads it. The audience it will have when
 * published waits in article_scope and article_ref. The new columns:
 *   kind            null for a short post, "article" for an article
 *   title, summary  the title and the short summary of an article
 *   article_slug    the readable name in the address /articles/<name>, unique on this node
 *   blocks          the body of the article: a JSON list of blocks from the site block registry
 *   cover_file_id   a picture of the post (feed_post_files) shown as the cover
 *   writer_type/_id who the article is from: the person, or an organization the person writes for
 *   article_scope/_ref  the audience the draft is published to
 *   published_at    the first time the article was published
 *   edited_at       the last change after the first publish: the article shows "edited"
 *   mail_queued_at  the time new-article mail was queued, so an article is mailed once
 *
 * article_followers     a signed-in person who follows a writer.
 * article_mail_readers  an address that asked for new public articles of one writer by mail. The
 *                       address is stored encrypted. email_hash finds a repeat request. Mail goes
 *                       only to a confirmed address that did not stop the mail.
 * article_mail_sends    one mail of one article to one address. The unique pair keeps it to one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('feed_posts') && ! Schema::hasColumn('feed_posts', 'kind')) {
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->string('kind', 12)->nullable(); // 12: lane post-kinds (W-0751) keeps its kinds in the same column
                $t->string('title', 160)->nullable();
                $t->string('summary', 400)->nullable();
                $t->string('article_slug', 90)->nullable();
                $t->text('blocks')->nullable();
                $t->uuid('cover_file_id')->nullable();
                $t->string('writer_type', 14)->nullable();
                $t->uuid('writer_id')->nullable();
                $t->string('article_scope', 14)->nullable();
                $t->uuid('article_ref')->nullable();
                $t->timestampTz('published_at')->nullable();
                $t->timestampTz('edited_at')->nullable();
                $t->timestampTz('mail_queued_at')->nullable();
            });
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->unique('article_slug', 'feed_posts_article_slug_unique');
                // The blog of a writer reads its newest articles through this index.
                $t->index(['writer_type', 'writer_id', 'published_at'], 'feed_posts_writer_pub_idx');
            });
        }
        if (! Schema::hasTable('article_followers')) {
            Schema::create('article_followers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('follower_id');
                $t->string('writer_type', 14); // user | organization
                $t->uuid('writer_id');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['follower_id', 'writer_type', 'writer_id'], 'article_followers_pair_unique');
                $t->index(['writer_type', 'writer_id', 'created_at'], 'article_followers_writer_idx');
            });
        }
        if (! Schema::hasTable('article_mail_readers')) {
            Schema::create('article_mail_readers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('writer_type', 14);
                $t->uuid('writer_id');
                $t->text('email'); // encrypted with the app key
                $t->string('email_hash', 64);
                $t->uuid('user_id')->nullable(); // the signed-in person who asked, when one did
                $t->timestampTz('confirmed_at')->nullable();
                $t->timestampTz('unsubscribed_at')->nullable();
                $t->timestampTz('confirm_sent_at')->nullable();
                $t->timestampsTz();
                $t->unique(['writer_type', 'writer_id', 'email_hash'], 'article_mail_readers_unique');
                $t->index(['writer_type', 'writer_id', 'confirmed_at'], 'article_mail_readers_writer_idx');
            });
        }
        if (! Schema::hasTable('article_mail_sends')) {
            Schema::create('article_mail_sends', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('post_id');
                $t->uuid('reader_id');
                $t->string('status', 8)->default('queued'); // queued | sent | skipped | failed
                $t->string('error', 200)->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->timestampTz('sent_at')->nullable();
                $t->unique(['post_id', 'reader_id'], 'article_mail_sends_pair_unique');
                $t->index(['post_id', 'status'], 'article_mail_sends_post_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('article_mail_sends');
        Schema::dropIfExists('article_mail_readers');
        Schema::dropIfExists('article_followers');
        if (Schema::hasTable('feed_posts') && Schema::hasColumn('feed_posts', 'kind')) {
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->dropUnique('feed_posts_article_slug_unique');
                $t->dropIndex('feed_posts_writer_pub_idx');
            });
            Schema::table('feed_posts', function (Blueprint $t) {
                $t->dropColumn(['kind', 'title', 'summary', 'article_slug', 'blocks', 'cover_file_id', 'writer_type', 'writer_id',
                    'article_scope', 'article_ref', 'published_at', 'edited_at', 'mail_queued_at']);
            });
        }
    }
};
