<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign-in through an outside provider, linked outside accounts, and the second factor.
 * signin_providers: the OpenID Connect providers the node operator set up. The client secret is an
 *   owned credential (user_secrets), so it follows the same ownership and transfer rules.
 * user_identities: an outside account a person linked. One outside account links to one person.
 * user_two_factor: a person's authenticator secret (encrypted) and hashed recovery codes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signin_providers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('slug', 40)->unique();
            $t->string('name', 80);
            $t->string('issuer', 300);
            $t->string('client_id', 300);
            $t->foreignUuid('credential_id')->nullable()->constrained('user_secrets')->nullOnDelete();
            $t->string('scopes', 200)->default('openid email profile');
            $t->boolean('enabled')->default(true);
            $t->boolean('allow_registration')->default(false);
            $t->uuid('created_by');
            $t->timestampsTz();
        });

        Schema::create('user_identities', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('provider_id')->constrained('signin_providers')->cascadeOnDelete();
            $t->string('subject', 255);
            $t->string('email', 255)->nullable();
            $t->string('display', 255)->nullable();
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampsTz();
            $t->unique(['provider_id', 'subject']);
            $t->index('user_id');
        });

        Schema::create('user_two_factor', function (Blueprint $t) {
            $t->foreignUuid('user_id')->primary()->constrained()->cascadeOnDelete();
            $t->text('secret_encrypted');
            $t->timestampTz('confirmed_at')->nullable();
            $t->jsonb('recovery_codes')->nullable();
            $t->unsignedBigInteger('last_step')->default(0);
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_two_factor');
        Schema::dropIfExists('user_identities');
        Schema::dropIfExists('signin_providers');
    }
};
