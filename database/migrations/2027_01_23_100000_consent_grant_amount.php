<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0503 - how much a grant allows. The amount is part of the signed entry of the grant; this
 * column holds the present amount, checked against the signed entry before a call is answered.
 * Null means no limit. A new nullable column: no existing row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('consent_grants') && ! Schema::hasColumn('consent_grants', 'amount')) {
            Schema::table('consent_grants', function (Blueprint $t) {
                $t->unsignedBigInteger('amount')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('consent_grants') && Schema::hasColumn('consent_grants', 'amount')) {
            Schema::table('consent_grants', function (Blueprint $t) {
                $t->dropColumn('amount');
            });
        }
    }
};
