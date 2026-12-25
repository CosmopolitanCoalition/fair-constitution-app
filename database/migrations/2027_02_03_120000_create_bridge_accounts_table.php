<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1118 - the outside chat accounts a person linked through a bridge, and the last state the bridge gave.
 * One new, empty table. The sign-in itself stays in the bridge; no key and no name of the account is here.
 *
 *   account   the account in the words of the bridge, the same value as bridge_chats.account
 *   state     on | wait (the bridge connects by itself) | needs (the person signs in again) | ended (removed on the phone)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bridge_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('service', 20); // an id of BridgeCatalog
            $t->string('account', 160);
            $t->string('state', 8)->default('on');
            $t->timestampTz('linked_at')->nullable();
            $t->timestampTz('state_at')->nullable(); // since when the state is this one
            $t->timestampTz('checked_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'service', 'account']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bridge_accounts');
    }
};
