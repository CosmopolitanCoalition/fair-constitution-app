<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-satellite (W-0726). A paired voice device that sends its recorded requests to the node
 * as audio is a voice satellite. satellite_at is the last time it called a satellite route. The
 * devices page marks such a device as a satellite. The column is empty for every other device.
 * The table holds one row for each paired device, so adding a nullable column rewrites nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('device_pairings') || Schema::hasColumn('device_pairings', 'satellite_at')) {
            return;
        }
        Schema::table('device_pairings', function (Blueprint $t) {
            $t->timestampTz('satellite_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('device_pairings') && Schema::hasColumn('device_pairings', 'satellite_at')) {
            Schema::table('device_pairings', function (Blueprint $t) {
                $t->dropColumn('satellite_at');
            });
        }
    }
};
