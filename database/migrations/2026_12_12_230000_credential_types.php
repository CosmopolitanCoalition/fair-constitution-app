<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A stored credential gets a type (SSH key, HTTP header, service principal, ...) and the details
 * that go with it and are not secret (host, user name, header name, tenant). The secret part stays
 * sealed in `ciphertext`. A person may hold many credentials of one type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_secrets', function (Blueprint $t) {
            $t->string('credential_type', 32)->nullable();
            $t->json('details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_secrets', function (Blueprint $t) {
            $t->dropColumn(['credential_type', 'details']);
        });
    }
};
