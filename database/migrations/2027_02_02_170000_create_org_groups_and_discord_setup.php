<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1114, lane 4. Groups and rooms of an organization, and the setup of both from a Discord server.
 *
 * org_groups             a named group inside an organization.
 * org_group_members      who is in a group, and how the person came in: an officer, or a Discord role.
 * org_rooms              the rooms of an organization. Each is a private room (social_spaces, owner_org_id).
 * org_room_audiences     who a room is for: every member, a level, a group. No row: the officers only.
 * org_room_leaves        a person who left a room by their own choice. The box does not put the person back.
 * org_discord_setups     one reading of a Discord server: its roles and channels, never its people, and the
 *                        choices of the officer. Nothing is made before the officer applies it.
 * org_discord_links      which role became which level or group, and which channel became which room, so a
 *                        second run makes nothing twice.
 * org_discord_members    six empty columns: how the member proved that the Discord account is theirs.
 *
 * New tables and empty columns only. No existing row is read or written.
 */
return new class extends Migration
{
    private const PROOF = ['proved_at', 'proof', 'proof_code', 'proof_code_at', 'roles_read_at', 'roles_error'];

    public function up(): void
    {
        if (! Schema::hasTable('org_groups')) {
            Schema::create('org_groups', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->string('name', 60);
                $t->string('about', 300)->nullable();
                $t->uuid('created_by');
                $t->timestampsTz();
                $t->unique(['organization_id', 'name'], 'org_groups_name_uq');
            });
        }
        if (! Schema::hasTable('org_group_members')) {
            Schema::create('org_group_members', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('group_id');
                $t->uuid('user_id');
                $t->string('source', 8);                      // officer | discord
                $t->uuid('added_by')->nullable();
                $t->timestampsTz();
                $t->unique(['group_id', 'user_id'], 'org_group_members_one_uq');
                $t->index(['organization_id', 'user_id'], 'org_group_members_person_idx');
            });
        }
        if (! Schema::hasTable('org_rooms')) {
            Schema::create('org_rooms', function (Blueprint $t) {
                $t->uuid('space_id')->primary();
                $t->uuid('organization_id');
                $t->string('section', 100)->nullable();
                $t->string('about', 300)->nullable();
                $t->integer('position')->default(0);
                $t->uuid('created_by');
                $t->timestampTz('checked_at')->nullable();
                $t->timestampTz('closed_at')->nullable();
                $t->timestampsTz();
                $t->index(['organization_id', 'position'], 'org_rooms_org_idx');
                $t->index(['checked_at'], 'org_rooms_checked_idx');
            });
        }
        if (! Schema::hasTable('org_room_audiences')) {
            Schema::create('org_room_audiences', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('space_id');
                $t->string('kind', 8);                        // members | level | group
                $t->uuid('target_id')->nullable();
                $t->timestampsTz();
                $t->index(['space_id'], 'org_room_audiences_room_idx');
                $t->index(['organization_id'], 'org_room_audiences_org_idx');
            });
        }
        if (! Schema::hasTable('org_room_leaves')) {
            Schema::create('org_room_leaves', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('space_id');
                $t->uuid('user_id');
                $t->timestampsTz();
                $t->unique(['space_id', 'user_id'], 'org_room_leaves_one_uq');
                $t->index(['user_id'], 'org_room_leaves_person_idx');
            });
        }
        if (! Schema::hasTable('org_discord_setups')) {
            Schema::create('org_discord_setups', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('account_id');                       // the bot account of the organization
                $t->string('guild_id', 20);
                $t->string('guild_name', 100);
                $t->text('snapshot');                         // roles and channels, no people
                $t->text('choices')->nullable();
                $t->uuid('read_by');
                $t->timestampTz('read_at');
                $t->uuid('applied_by')->nullable();
                $t->timestampTz('applied_at')->nullable();
                $t->timestampTz('asked_at')->nullable();      // when an officer last asked the members to link their account
                $t->timestampsTz();
                $t->unique(['organization_id', 'guild_id'], 'org_discord_setups_server_uq');
            });
        }
        if (! Schema::hasTable('org_discord_links')) {
            Schema::create('org_discord_links', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->string('guild_id', 20);
                $t->string('kind', 8);                        // role | channel
                $t->string('discord_id', 20);
                $t->string('discord_name', 100);
                $t->integer('position')->default(0);
                $t->string('target', 8);                      // level | group | room
                $t->uuid('target_id');
                $t->timestampsTz();
                $t->unique(['organization_id', 'guild_id', 'kind', 'discord_id'], 'org_discord_links_one_uq');
                $t->index(['target_id'], 'org_discord_links_target_idx');
            });
        }
        if (Schema::hasTable('org_discord_members') && ! Schema::hasColumn('org_discord_members', 'proved_at')) {
            Schema::table('org_discord_members', function (Blueprint $t) {
                $t->timestampTz('proved_at')->nullable();
                $t->string('proof', 8)->nullable();           // account | name | officer
                $t->string('proof_code', 16)->nullable();
                $t->timestampTz('proof_code_at')->nullable();
                $t->timestampTz('roles_read_at')->nullable();
                $t->string('roles_error', 300)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('org_discord_members') && Schema::hasColumn('org_discord_members', 'proved_at')) {
            Schema::table('org_discord_members', fn (Blueprint $t) => $t->dropColumn(self::PROOF));
        }
        foreach (['org_discord_links', 'org_discord_setups', 'org_room_leaves', 'org_room_audiences', 'org_rooms', 'org_group_members', 'org_groups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
