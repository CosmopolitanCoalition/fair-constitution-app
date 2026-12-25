<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1118 - what the owner of the box sets for a bridge to an outside chat service. One row per service.
 * Telegram gives each program a number and a hash. The number stands here; the hash is sealed in the
 * credential vault (user_secrets) and only its id stands here. The table is new and starts empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('node_bridge_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('service', 20)->unique();
            $t->string('app_number', 20)->nullable();
            $t->uuid('secret_id')->nullable();
            $t->uuid('updated_by')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_bridge_settings');
    }
};
