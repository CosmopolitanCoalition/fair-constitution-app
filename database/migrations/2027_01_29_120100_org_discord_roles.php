<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1106: a Discord role given and taken with a membership level.
 *
 * org_member_levels.discord_guild_id    the Discord server of the role of this level
 * org_member_levels.discord_role_id     the role a member of this level gets
 * org_member_levels.discord_account_id  the bot account of the organization that gives it (org_accounts)
 * org_member_levels.discord_linked_by   the officer who made the link; the bot is used in that person's name
 * org_discord_members                   the Discord user id a member gave for one organization
 * org_discord_grants                    one row per role the node gave, so it is taken when the level ends
 *
 * Nullable columns and new tables: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('org_member_levels') && ! Schema::hasColumn('org_member_levels', 'discord_role_id')) {
            Schema::table('org_member_levels', function (Blueprint $t) {
                $t->string('discord_guild_id', 20)->nullable();
                $t->string('discord_role_id', 20)->nullable();
                $t->uuid('discord_account_id')->nullable();
                $t->uuid('discord_linked_by')->nullable();
            });
        }
        if (! Schema::hasTable('org_discord_members')) {
            Schema::create('org_discord_members', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('user_id');
                $t->string('discord_user_id', 20);
                $t->string('last_error', 300)->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampsTz();
                $t->unique(['organization_id', 'user_id']);
                $t->index(['checked_at']);
            });
        }
        if (! Schema::hasTable('org_discord_grants')) {
            Schema::create('org_discord_grants', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('user_id');
                $t->string('guild_id', 20);
                $t->string('role_id', 20);
                $t->string('discord_user_id', 20);
                $t->uuid('account_id');
                $t->uuid('linked_by');
                $t->string('last_error', 300)->nullable();
                $t->timestampTz('given_at');
                $t->timestampsTz();
                // The Discord user ID is part of the key: a member who writes another ID has a role to take from the old
                // account and the same role to give to the new one at the same time.
                $t->unique(['organization_id', 'user_id', 'guild_id', 'role_id', 'discord_user_id'], 'org_discord_grants_one_role');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('org_discord_grants');
        Schema::dropIfExists('org_discord_members');
        if (Schema::hasTable('org_member_levels') && Schema::hasColumn('org_member_levels', 'discord_role_id')) {
            Schema::table('org_member_levels', fn (Blueprint $t) => $t->dropColumn(['discord_guild_id', 'discord_role_id', 'discord_account_id', 'discord_linked_by']));
        }
    }
};
