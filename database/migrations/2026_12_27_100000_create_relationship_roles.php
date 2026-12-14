<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relationship roles (W-0492, lane relationship-roles).
 *
 * The tie between two people is the person link (peer_links, kind "person"). This migration adds
 * no second link table. It adds the words people use for each other, and the places that read them:
 *
 *   relationship_names            the word one person uses for the other person of a tie. One row
 *                                 for each side that named it, keyed by the request that made the tie.
 *   relationship_vocab            the words a person added to their own list.
 *   relationship_invites          a one-time invite link for a person with no account yet. It carries
 *                                 the word, and it works only for the email address it was made for.
 *   household_relationship_rules  a household rule: members named with this word may not do this act.
 *   item_audiences.ring_word      the word of a "relationship" ring on an item.
 *   org_memberships.relationship  the word the agent of an organization uses for a member.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('relationship_names')) {
            Schema::create('relationship_names', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('join_request_id'); // the request that made (or will make) the person link
                $t->uuid('user_id'); // the person who uses the word
                $t->string('word', 60);
                $t->timestampsTz();
                $t->unique(['join_request_id', 'user_id']);
                $t->index('user_id');
            });
        }
        if (! Schema::hasTable('relationship_vocab')) {
            Schema::create('relationship_vocab', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('word', 60);
                $t->timestampsTz();
                $t->unique(['user_id', 'word']);
            });
        }
        if (! Schema::hasTable('relationship_invites')) {
            Schema::create('relationship_invites', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('invite_id')->unique(); // the row in invites that carries the link code
                $t->uuid('inviter_user_id');
                $t->string('name', 120);
                $t->string('email', 255);
                $t->string('word', 60)->nullable();
                $t->string('status', 10)->default('pending'); // pending | joined | cancelled
                $t->uuid('joined_user_id')->nullable();
                $t->uuid('join_request_id')->nullable();
                $t->timestampTz('expires_at');
                $t->timestampsTz();
                $t->index(['inviter_user_id', 'status']);
            });
        }
        if (! Schema::hasTable('household_relationship_rules')) {
            Schema::create('household_relationship_rules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id');
                $t->string('act', 24);
                $t->string('word', 60);
                $t->uuid('created_by');
                $t->timestampsTz();
                $t->unique(['household_id', 'act', 'word']);
            });
        }
        if (Schema::hasTable('item_audiences') && ! Schema::hasColumn('item_audiences', 'ring_word')) {
            Schema::table('item_audiences', function (Blueprint $t) {
                $t->string('ring_word', 60)->nullable();
            });
        }
        if (Schema::hasTable('org_memberships') && ! Schema::hasColumn('org_memberships', 'relationship')) {
            Schema::table('org_memberships', function (Blueprint $t) {
                $t->string('relationship', 60)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('org_memberships') && Schema::hasColumn('org_memberships', 'relationship')) {
            Schema::table('org_memberships', fn (Blueprint $t) => $t->dropColumn('relationship'));
        }
        if (Schema::hasTable('item_audiences') && Schema::hasColumn('item_audiences', 'ring_word')) {
            Schema::table('item_audiences', fn (Blueprint $t) => $t->dropColumn('ring_word'));
        }
        Schema::dropIfExists('household_relationship_rules');
        Schema::dropIfExists('relationship_invites');
        Schema::dropIfExists('relationship_vocab');
        Schema::dropIfExists('relationship_names');
    }
};
