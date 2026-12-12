<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * user_passkeys: a person's passkeys (WebAuthn public keys). Only public keys are stored.
 * account_reset_links: a one-use link the node operator issues so a person can set a new password.
 *   Only the SHA-256 of the token is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_passkeys', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('credential_id', 1400)->unique();
            $t->text('public_key_pem');
            $t->string('name', 80);
            $t->unsignedBigInteger('sign_count')->default(0);
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampsTz();
            $t->index('user_id');
        });

        Schema::create('account_reset_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('token_hash', 64)->unique();
            $t->uuid('issued_by');
            $t->boolean('clears_second_factor')->default(false);
            $t->timestampTz('expires_at');
            $t->timestampTz('used_at')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_reset_links');
        Schema::dropIfExists('user_passkeys');
    }
};
