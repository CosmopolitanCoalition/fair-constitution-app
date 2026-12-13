<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * display_settings: the node-wide settings of shared displays, one row per setting.
 * The first setting is "idle_minutes": how long a shared display waits with no use before it
 * goes back to the person picker. The operator sets it. With no row, the config default applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('display_settings')) {
            return;
        }
        Schema::create('display_settings', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->string('value', 255);
            $t->uuid('updated_by')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('display_settings');
    }
};
