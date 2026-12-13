<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The phone app (W-0548).
 *
 * notification_settings holds one row for each person who changed their notification choices:
 * messages, calls, reminders, quiet hours, and the time they last opened the app (for the badge).
 * A person with no row has the defaults. The table never holds a row for a simulated person.
 *
 * web_push_keys gets two columns so the private key of this box is sealed in the credential vault.
 * web_push_subscriptions gets a plain device name and, for a paired device, the id of its pairing.
 * personal_tasks gets an index on remind_at so the reminder sweep reads only the due rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_settings')) {
            Schema::create('notification_settings', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->boolean('messages')->default(true);
                $t->boolean('calls')->default(true);
                $t->boolean('reminders')->default(true);
                $t->boolean('quiet_on')->default(false);
                // Wall-clock times in the person's own time zone, as HH:MM.
                $t->char('quiet_from', 5)->default('22:00');
                $t->char('quiet_until', 5)->default('07:00');
                $t->timestampTz('badge_seen_at')->nullable();
                $t->timestampsTz();
            });
        }

        if (Schema::hasTable('web_push_keys') && ! Schema::hasColumn('web_push_keys', 'sealed_key')) {
            Schema::table('web_push_keys', function (Blueprint $t) {
                $t->text('sealed_key')->nullable();
                $t->text('wrapped_key')->nullable();
            });
        }

        if (Schema::hasTable('web_push_subscriptions') && ! Schema::hasColumn('web_push_subscriptions', 'device_name')) {
            Schema::table('web_push_subscriptions', function (Blueprint $t) {
                $t->string('device_name', 80)->nullable();
                $t->uuid('device_pairing_id')->nullable();
                $t->index('device_pairing_id', 'web_push_subscriptions_pairing_idx');
            });
        }

        if (Schema::hasTable('personal_tasks') && ! Schema::hasIndex('personal_tasks', 'personal_tasks_remind_at_idx')) {
            Schema::table('personal_tasks', function (Blueprint $t) {
                $t->index('remind_at', 'personal_tasks_remind_at_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('personal_tasks') && Schema::hasIndex('personal_tasks', 'personal_tasks_remind_at_idx')) {
            Schema::table('personal_tasks', function (Blueprint $t) {
                $t->dropIndex('personal_tasks_remind_at_idx');
            });
        }
        if (Schema::hasTable('web_push_subscriptions') && Schema::hasColumn('web_push_subscriptions', 'device_name')) {
            Schema::table('web_push_subscriptions', function (Blueprint $t) {
                $t->dropIndex('web_push_subscriptions_pairing_idx');
                $t->dropColumn(['device_name', 'device_pairing_id']);
            });
        }
        if (Schema::hasTable('web_push_keys') && Schema::hasColumn('web_push_keys', 'sealed_key')) {
            Schema::table('web_push_keys', function (Blueprint $t) {
                $t->dropColumn(['sealed_key', 'wrapped_key']);
            });
        }
        Schema::dropIfExists('notification_settings');
    }
};
