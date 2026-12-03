<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per outside service a person connects (Home Assistant, n8n, texts, phone, media, model).
 * Plain settings live in config. The credential is never stored here: secret_id points at the
 * person's own vault entry, so the vault's rules (never shown to the assistant) cover it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_integrations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('provider', 24);
            $t->jsonb('config')->nullable();
            $t->foreignUuid('secret_id')->nullable()->constrained('user_secrets')->nullOnDelete();
            $t->boolean('enabled')->default(true);
            $t->string('last_status', 12)->nullable(); // ok|failed
            $t->string('last_message', 200)->nullable();
            $t->timestampTz('last_checked_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_integrations');
    }
};
