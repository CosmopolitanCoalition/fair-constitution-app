<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Send to screen (W-0591). One row is the next act of one screen: open one page of the page
 * registry. The row belongs to the person who asked. It lasts one minute, and the screen takes it
 * by deleting it. The row holds a page id and its address only. It holds no words a person said.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('screen_acts')) {
            return;
        }
        Schema::create('screen_acts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // The person who asked.
            $t->uuid('user_id');
            // The paired screen that opens the page (device_pairings.id). Null when the asking screen opens it.
            $t->uuid('device_id')->nullable();
            // The name of the asking browser session as a screen. Set only when device_id is null.
            $t->string('screen_key', 64)->nullable();
            $t->string('page_id', 80);
            $t->string('href', 200);
            // True when the page shows a person's own items.
            $t->boolean('private')->default(true);
            $t->timestampTz('expires_at');
            $t->timestampTz('created_at')->nullable();
            $t->index(['user_id', 'expires_at']);
            $t->index('device_id');
            $t->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screen_acts');
    }
};
