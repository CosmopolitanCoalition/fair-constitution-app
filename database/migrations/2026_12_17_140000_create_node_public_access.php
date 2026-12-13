<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How this node is reached from outside (W-0539). One row: the way in, the public address, the
 * id of the tunnel token in the credential vault, and the result of the last check.
 * The token itself is never in this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_public_access')) {
            return;
        }
        Schema::create('node_public_access', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('method', 16)->default('tunnel'); // tunnel|relay|address
            $t->string('public_host', 253)->nullable();
            // The row in user_secrets that holds the tunnel token. No foreign key: the owner may delete the credential.
            $t->uuid('secret_id')->nullable();
            $t->string('last_check_status', 24)->nullable(); // reachable|wrong_host|certificate|not_reachable|refused
            $t->string('last_check_detail', 200)->nullable();
            $t->timestampTz('last_check_at')->nullable();
            $t->uuid('updated_by')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_public_access');
    }
};
