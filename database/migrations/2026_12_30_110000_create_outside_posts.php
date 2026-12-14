<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane post-queue (W-0642, W-0644). The queue of outside posts.
 *
 *   outside_posts          one post for one outside account, with its time, its state and its approval
 *   outside_post_events    what happened to a post, who did it and when (made, changed, approved, sent, failed)
 *   outside_platform_rules the rule values the node operator changed for one platform. They win over config/outside_posts.php.
 *
 * A post holds no key, token or account name. Its account is named by the key of the owner's
 * connection, or by the id of the owner's stored credential. The secret is opened only at the
 * moment of sending, through the credential rail.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outside_posts')) {
            Schema::create('outside_posts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The owner: a person (user) or an organization.
                $t->string('owner_type', 16);
                $t->uuid('owner_id');
                $t->uuid('created_by');
                $t->uuid('changed_by')->nullable();
                // The target: the platform and one account of the owner. connection = a key of the person's connections; credential = an owned credential id.
                $t->string('platform', 24);
                $t->string('account_kind', 12)->nullable();
                $t->string('account_ref', 64)->nullable();
                $t->text('body')->nullable();
                // More values a platform needs, for example a title.
                $t->json('fields')->nullable();
                // The files: each from the owner's media folder or from an item of a content project.
                $t->json('attachments')->nullable();
                $t->timestampTz('publish_at')->nullable();
                // draft | waiting | approved | sending | sent | failed | cancelled
                $t->string('state', 12)->default('draft');
                $t->json('problems')->nullable();
                $t->uuid('approved_by')->nullable();
                $t->timestampTz('approved_at')->nullable();
                // A hash of what was approved. The sender sends only when the post still matches it.
                $t->string('approved_hash', 64)->nullable();
                $t->integer('attempts')->default(0);
                $t->timestampTz('next_attempt_at')->nullable();
                // While a send is handed to the queue or runs, the time after which it counts as stopped.
                $t->timestampTz('lease_until')->nullable();
                $t->string('outside_id', 200)->nullable();
                $t->string('outside_url', 500)->nullable();
                $t->string('failure', 500)->nullable();
                $t->timestampTz('sent_at')->nullable();
                $t->timestampTz('cancelled_at')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['state', 'publish_at'], 'outside_posts_due_idx');
                $t->index(['owner_type', 'owner_id', 'publish_at'], 'outside_posts_owner_idx');
            });
        }
        if (! Schema::hasTable('outside_post_events')) {
            Schema::create('outside_post_events', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('post_id');
                $t->uuid('actor_id')->nullable();
                // made | changed | asked | approved | approval_removed | sent | failed | retry | cancelled
                $t->string('act', 24);
                $t->string('note', 500)->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->index(['post_id', 'created_at'], 'outside_post_events_post_idx');
            });
        }
        if (! Schema::hasTable('outside_platform_rules')) {
            Schema::create('outside_platform_rules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('platform', 24)->unique();
                $t->json('rules');
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outside_platform_rules');
        Schema::dropIfExists('outside_post_events');
        Schema::dropIfExists('outside_posts');
    }
};
