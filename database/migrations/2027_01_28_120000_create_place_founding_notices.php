<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1094 (ruling chamber-size-few-residents, 2026-12-20): the notice a forming government gets
 * when its people on the mesh reach a number that needs more seats, districts or a panel.
 * One row per place and need. The row names the suggested founding map; it changes no map.
 * A new table: no row of an existing table is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('place_founding_notices')) {
            return;
        }

        Schema::create('place_founding_notices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->string('need', 16);                 // seats | districts | panel
            $t->unsignedBigInteger('people_at_notice');
            $t->unsignedInteger('seats_for_people');
            $t->uuid('suggested_map_id')->nullable();
            $t->string('status', 16)->default('open'); // open | accepted | own_map
            $t->uuid('decided_by')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->unique(['jurisdiction_id', 'need'], 'place_founding_notices_place_need_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_founding_notices');
    }
};
