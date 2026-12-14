<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane messages-across (W-0546, W-0548): messages between linked nodes, and a notice for a new
 * message.
 *
 * dm_messages gets the retry state of a message that goes to another node: how many times it was
 * tried, and when it is tried again. The index lets the minute sweep read only the waiting rows.
 * dm_members gets the time a read mark is owed to the other node, when that node was down.
 * dm_reports takes a report from another node: the reporter is then not a person of this node,
 * so reporter_user_id may be empty, and from_server_id names the node. owed_server_id names the
 * node a report of this node must still reach.
 * notification_settings gets the switch that lets the text of a message show in the notice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dm_messages') && ! Schema::hasColumn('dm_messages', 'next_try_at')) {
            Schema::table('dm_messages', function (Blueprint $t) {
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->timestampTz('next_try_at')->nullable();
                $t->index(['delivery', 'next_try_at'], 'dm_messages_courier_idx');
            });
        }

        if (Schema::hasTable('dm_members') && ! Schema::hasColumn('dm_members', 'read_owed_at')) {
            Schema::table('dm_members', function (Blueprint $t) {
                $t->timestampTz('read_owed_at')->nullable();
                $t->index('read_owed_at', 'dm_members_read_owed_idx');
            });
        }

        if (Schema::hasTable('dm_reports') && ! Schema::hasColumn('dm_reports', 'from_server_id')) {
            Schema::table('dm_reports', function (Blueprint $t) {
                $t->uuid('reporter_user_id')->nullable()->change();
            });
            Schema::table('dm_reports', function (Blueprint $t) {
                $t->uuid('from_server_id')->nullable();
                $t->uuid('owed_server_id')->nullable();
                $t->index('owed_server_id', 'dm_reports_owed_idx');
            });
        }

        if (Schema::hasTable('notification_settings') && ! Schema::hasColumn('notification_settings', 'message_previews')) {
            Schema::table('notification_settings', function (Blueprint $t) {
                $t->boolean('message_previews')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notification_settings') && Schema::hasColumn('notification_settings', 'message_previews')) {
            Schema::table('notification_settings', function (Blueprint $t) {
                $t->dropColumn('message_previews');
            });
        }
        if (Schema::hasTable('dm_reports') && Schema::hasColumn('dm_reports', 'from_server_id')) {
            Schema::table('dm_reports', function (Blueprint $t) {
                $t->dropIndex('dm_reports_owed_idx');
                $t->dropColumn(['from_server_id', 'owed_server_id']);
            });
        }
        if (Schema::hasTable('dm_members') && Schema::hasColumn('dm_members', 'read_owed_at')) {
            Schema::table('dm_members', function (Blueprint $t) {
                $t->dropIndex('dm_members_read_owed_idx');
                $t->dropColumn('read_owed_at');
            });
        }
        if (Schema::hasTable('dm_messages') && Schema::hasColumn('dm_messages', 'next_try_at')) {
            Schema::table('dm_messages', function (Blueprint $t) {
                $t->dropIndex('dm_messages_courier_idx');
                $t->dropColumn(['attempts', 'next_try_at']);
            });
        }
    }
};
