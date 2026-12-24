<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane follower-counts: what this box counts, and one number per day.
 *
 * follower_sources: one connected account of an organization, one connection of a person, or one public
 * name an organization follows. It keeps the newest number and the last answer of the service.
 * follower_counts: one number per source per day. No name of a follower is ever kept. New tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('follower_sources')) {
            Schema::create('follower_sources', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 14); // user | organization
                $t->uuid('owner_id');
                $t->string('provider', 24);
                $t->uuid('org_account_id')->nullable()->unique();
                $t->uuid('connection_id')->nullable()->unique(); // user_integrations.id
                $t->string('name', 160)->nullable(); // the public name, for a source with no account
                $t->string('target', 120)->nullable(); // which server, Page or community of the account
                $t->boolean('on_site')->default(false); // an officer lets a site show the number
                $t->unsignedBigInteger('count')->nullable();
                $t->date('read_on')->nullable();
                $t->date('tried_on')->nullable();
                $t->string('status', 12)->nullable(); // ok | permission | target | setting | hidden | limit | refused
                $t->text('message')->nullable(); // the code of the reason, its value and the words of the service, as JSON
                $t->string('counted', 40)->nullable(); // a mark of the account and the Page the number belongs to
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id', 'provider', 'name']);
            });
        }
        if (! Schema::hasTable('follower_counts')) {
            Schema::create('follower_counts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('source_id')->constrained('follower_sources')->cascadeOnDelete();
                $t->date('day');
                $t->unsignedBigInteger('count');
                $t->string('counted', 40)->nullable(); // the same mark. Two different accounts are never compared
                $t->unique(['source_id', 'day']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('follower_counts');
        Schema::dropIfExists('follower_sources');
    }
};
