<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "This is my own box": the owner says it when they approve the link of a new box (OwnPerson, order of
 * 2026-12-30: the same person is signed in on every box of the home). own_user_id is the person who said it.
 * own_used_at is set when the new box took the person, so the answer works one time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_connections') || Schema::hasColumn('node_connections', 'own_user_id')) {
            return;
        }
        Schema::table('node_connections', function (Blueprint $t) {
            $t->uuid('own_user_id')->nullable();
            $t->timestampTz('own_used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('node_connections', fn (Blueprint $t) => $t->dropColumn(['own_user_id', 'own_used_at']));
    }
};
