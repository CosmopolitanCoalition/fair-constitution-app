<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Continue here (W-0589). One row is where one person was on one device: the page address, the
 * item in front when the page names one, the kind of device and the time. Only that person reads
 * it. A row holds no page content, no query value that looks secret and no ballot.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('continue_records')) {
            return;
        }
        Schema::create('continue_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            // A random name the browser made for itself. It names the device, not the person.
            $t->string('device_id', 64);
            // phone, tablet, desktop, tv or car.
            $t->string('device_kind', 16);
            $t->string('path', 200);
            // The kept part of the query string, or null.
            $t->string('query', 160)->nullable();
            $t->string('item_kind', 32)->nullable();
            $t->string('item_id', 64)->nullable();
            $t->string('item_title', 160)->nullable();
            $t->timestampTz('seen_at');
            // Set when the person dismissed the offer of this record on another device.
            $t->timestampTz('dismissed_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'device_id']);
            $t->index(['user_id', 'seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('continue_records');
    }
};
