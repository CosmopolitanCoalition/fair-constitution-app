<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier-join: the older notices move onto the one notifier.
 *
 *   notifier_signals.route              the channels an older caller uses, the channels it shows itself, and its phone notice (JSON)
 *   notifier_settings.alarms_in_quiet   null or true: timers and alarms ring during quiet hours; false: they wait like a P2
 *   notifier_settings.presence_entity   the Home Assistant person or device tracker that says whether the person is at home
 *   notifier_settings.presence_polled_at  when that entity was last read
 *   display_alerts.sound                the sound a display plays when the alert arrives, or null for none
 *
 * Every column is new and nullable. Nothing is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notifier_signals') && ! Schema::hasColumn('notifier_signals', 'route')) {
            Schema::table('notifier_signals', function (Blueprint $t) {
                $t->text('route')->nullable();
            });
        }
        if (Schema::hasTable('notifier_settings')) {
            Schema::table('notifier_settings', function (Blueprint $t) {
                if (! Schema::hasColumn('notifier_settings', 'alarms_in_quiet')) {
                    $t->boolean('alarms_in_quiet')->nullable();
                }
                if (! Schema::hasColumn('notifier_settings', 'presence_entity')) {
                    $t->string('presence_entity', 255)->nullable();
                }
                if (! Schema::hasColumn('notifier_settings', 'presence_polled_at')) {
                    $t->timestampTz('presence_polled_at')->nullable();
                }
            });
        }
        if (Schema::hasTable('display_alerts') && ! Schema::hasColumn('display_alerts', 'sound')) {
            Schema::table('display_alerts', function (Blueprint $t) {
                $t->string('sound', 24)->nullable();
            });
        }
        // The pass that sends unspoken routine results to the digest reads scheduled runs by time. This index bounds it.
        if (Schema::hasTable('routine_runs') && ! Schema::hasIndex('routine_runs', 'routine_runs_via_created_idx')) {
            Schema::table('routine_runs', function (Blueprint $t) {
                $t->index(['via', 'created_at'], 'routine_runs_via_created_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('routine_runs') && Schema::hasIndex('routine_runs', 'routine_runs_via_created_idx')) {
            Schema::table('routine_runs', fn (Blueprint $t) => $t->dropIndex('routine_runs_via_created_idx'));
        }
        foreach (['notifier_signals' => ['route'], 'notifier_settings' => ['alarms_in_quiet', 'presence_entity', 'presence_polled_at'], 'display_alerts' => ['sound']] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
