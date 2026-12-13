<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devices paired by a short code (W-0510, W-0532). One row is one device: first a request that
 * waits for a person, then the paired device of that person. The device's key is a row in
 * api_keys. Only hashes of the code and of the device's poll secret are stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('device_pairings')) {
            return;
        }
        Schema::create('device_pairings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // Null until a person approves the code. Then the device belongs to that person.
            $t->uuid('user_id')->nullable();
            $t->string('name', 80);
            $t->string('kind', 16);
            $t->char('code_hash', 64)->unique();
            $t->char('poll_hash', 64)->unique();
            // waiting, approved, paired, removed.
            $t->string('status', 16)->default('waiting');
            // What the person allowed: display, voice or both.
            $t->string('allowed', 16)->nullable();
            $t->uuid('api_key_id')->nullable();
            $t->timestampTz('expires_at');
            $t->timestampTz('approved_at')->nullable();
            $t->timestampTz('paired_at')->nullable();
            $t->timestampTz('removed_at')->nullable();
            $t->timestampsTz();
            $t->index(['user_id', 'status']);
            $t->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_pairings');
    }
};
