<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane sec-signin (W-0655): sign_in_tries records each wrong secret and each refusal while a hold
 * is on. The person reads the rows of their own account on the Security page. The node operator
 * reads the latest rows of the whole node there too. The typed account or code is never stored:
 * only its hash, so a list of tries does not become a list of guessed passwords or codes.
 * Rows older than config('signin.keep_days') are removed in small steps by App\Services\Auth\SecretTries.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sign_in_tries')) {
            return;
        }
        Schema::create('sign_in_tries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 32);
            $t->string('outcome', 16);
            $t->uuid('user_id')->nullable();
            $t->string('subject_hash', 64)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestampTz('created_at');
            $t->index(['user_id', 'created_at']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_in_tries');
    }
};
