<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0666 (one sign-in): the person an operator account belongs to. A person signs in once at
 * /login. The operator account is the record of that person's node-operator work (devices,
 * consents, the mesh identity).
 *
 * No row is changed here. An account made before this change has an empty field. The first time
 * its person opens an operator page, App\Services\Identity\NodeOperators finds it by the user name
 * (the email of the person who set the node up), or as the account made at setup for the first
 * owner, and writes the field on that one row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operator_accounts') && ! Schema::hasColumn('operator_accounts', 'user_id')) {
            Schema::table('operator_accounts', function (Blueprint $t) {
                $t->uuid('user_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('operator_accounts') && Schema::hasColumn('operator_accounts', 'user_id')) {
            Schema::table('operator_accounts', function (Blueprint $t) {
                $t->dropIndex(['user_id']);
                $t->dropColumn('user_id');
            });
        }
    }
};
