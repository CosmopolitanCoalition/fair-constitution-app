<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1114. The open social protocol (ActivityPub) for public posts. New tables only; no existing row is
 * touched.
 *
 * open_social_profiles    a person or an organization that people on outside networks can follow. There is no
 *                         row until the owner switches it on. The private half of its signing key is encrypted.
 * open_social_followers   the outside accounts that follow a profile, or ask to. An account that left stays for
 *                         a while as "left", so that a delete of a post still reaches its server.
 * open_social_blocks      the outside accounts and servers a profile does not take.
 * open_social_posts       what the outside networks have of a post: nothing, the post, or its delete.
 * open_social_activities  one message on its way, with how far it is spread over the followers.
 * open_social_sends       one message for one address. The row goes when the message is delivered or given up.
 * open_social_remote      the public keys of outside accounts, to check what they sign.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('open_social_profiles')) {
            Schema::create('open_social_profiles', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 12);                 // user | organization
                $t->uuid('owner_id');
                $t->string('handle', 30);
                $t->string('base', 255);                      // the https address of this box when it was switched on
                $t->text('public_pem');
                $t->text('private_pem_encrypted');
                $t->string('about', 500)->nullable();
                $t->boolean('approve')->default(false);       // the owner answers each follower
                $t->boolean('choose')->default(false);        // a post leaves only when the owner sends it
                $t->boolean('picture')->default(false);       // the account picture is public too
                $t->timestampTz('since')->nullable();         // older posts stay on the box; null means every public post
                $t->uuid('created_by');
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
            });
            // One live profile for each owner and for each name.
            DB::statement('CREATE UNIQUE INDEX open_social_profiles_owner_uq ON open_social_profiles (owner_type, owner_id) WHERE ended_at IS NULL');
            DB::statement('CREATE UNIQUE INDEX open_social_profiles_handle_uq ON open_social_profiles (handle) WHERE ended_at IS NULL');
        }
        if (! Schema::hasTable('open_social_followers')) {
            Schema::create('open_social_followers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('profile_id');
                $t->string('actor', 500);
                $t->string('inbox', 500);
                $t->string('shared_inbox', 500)->nullable();
                $t->string('name', 200)->nullable();
                $t->string('address', 320)->nullable();       // @name@server
                $t->string('follow_id', 500)->nullable();
                $t->string('state', 8);                       // asked | on | left
                $t->timestampsTz();
                $t->unique(['profile_id', 'actor'], 'open_social_followers_actor_uq');
                $t->index(['profile_id', 'state', 'id'], 'open_social_followers_state_idx');
                $t->index(['actor'], 'open_social_followers_who_idx');
            });
        }
        if (! Schema::hasTable('open_social_blocks')) {
            Schema::create('open_social_blocks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('profile_id');
                $t->string('kind', 8);                        // account | server
                $t->string('value', 500);
                $t->uuid('created_by');
                $t->timestampTz('created_at');
                $t->unique(['profile_id', 'value'], 'open_social_blocks_value_uq');
            });
        }
        if (! Schema::hasTable('open_social_posts')) {
            Schema::create('open_social_posts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('profile_id');
                $t->uuid('post_id');                          // feed_posts
                $t->string('choice', 4)->nullable();          // out | hold: the word of the owner for this one post
                $t->string('hash', 64)->nullable();           // what the followers have
                $t->timestampTz('sent_at')->nullable();
                $t->timestampTz('changed_at')->nullable();
                $t->timestampTz('withdrawn_at')->nullable();
                $t->timestampTz('due_at')->nullable();        // when to look at the post again
                $t->timestampsTz();
                $t->unique(['profile_id', 'post_id'], 'open_social_posts_post_uq');
                $t->index(['due_at'], 'open_social_posts_due_idx');
            });
        }
        if (! Schema::hasTable('open_social_activities')) {
            Schema::create('open_social_activities', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('profile_id');
                $t->string('kind', 12);
                $t->text('body');
                $t->boolean('past')->default(false);          // also to accounts that left
                $t->timestampTz('spread_at')->nullable();     // when to go on with the followers; null when all have it
                $t->uuid('spread_after')->nullable();         // the last follower done
                $t->timestampTz('created_at');
                $t->index(['spread_at'], 'open_social_activities_spread_idx');
                $t->index(['profile_id', 'created_at'], 'open_social_activities_profile_idx');
            });
        }
        if (! Schema::hasTable('open_social_sends')) {
            Schema::create('open_social_sends', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('activity_id');
                $t->uuid('profile_id');
                $t->string('inbox', 500);
                $t->unsignedSmallInteger('tries')->default(0);
                $t->timestampTz('next_at');
                $t->timestampTz('created_at');
                $t->unique(['activity_id', 'inbox'], 'open_social_sends_inbox_uq');
                $t->index(['next_at'], 'open_social_sends_due_idx');
                $t->index(['profile_id'], 'open_social_sends_profile_idx');
            });
        }
        if (! Schema::hasTable('open_social_remote')) {
            Schema::create('open_social_remote', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('actor', 500)->unique('open_social_remote_actor_uq');
                $t->string('key_id', 500);
                $t->text('public_pem');
                $t->string('inbox', 500);
                $t->string('shared_inbox', 500)->nullable();
                $t->string('name', 200)->nullable();
                $t->string('address', 320)->nullable();
                $t->timestampTz('read_at');
                $t->index(['key_id'], 'open_social_remote_key_idx');
                $t->index(['read_at'], 'open_social_remote_read_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (['remote', 'sends', 'activities', 'posts', 'blocks', 'followers', 'profiles'] as $t) {
            Schema::dropIfExists('open_social_'.$t);
        }
    }
};
