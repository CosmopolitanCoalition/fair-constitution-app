<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane network-voice (W-0738): a Zabbix problem that a person acknowledged through the assistant is marked on the node.
 *
 *   monitor_problems.acknowledged_at   when the node told Zabbix that the problem was acknowledged
 *   monitor_problems.acknowledged_by   the person who approved the acknowledgement
 *
 * The acknowledgement itself lives in Zabbix. These two columns only let the node say who did it and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monitor_problems')) {
            return;
        }
        if (! Schema::hasColumn('monitor_problems', 'acknowledged_at')) {
            Schema::table('monitor_problems', function (Blueprint $t) {
                $t->timestampTz('acknowledged_at')->nullable();
            });
        }
        if (! Schema::hasColumn('monitor_problems', 'acknowledged_by')) {
            Schema::table('monitor_problems', function (Blueprint $t) {
                $t->uuid('acknowledged_by')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('monitor_problems')) {
            return;
        }
        foreach (['acknowledged_by', 'acknowledged_at'] as $column) {
            if (Schema::hasColumn('monitor_problems', $column)) {
                Schema::table('monitor_problems', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
