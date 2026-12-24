<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane money-search: the time of the last signed notice of a payment provider.
 *
 * A payment is also reported when the payer comes back from the provider, so a report does not prove
 * that the notices arrive. This time does. Null: no signed notice arrived yet. No work per row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_accounts') && ! Schema::hasColumn('payment_accounts', 'notice_at')) {
            Schema::table('payment_accounts', function (Blueprint $t) {
                $t->timestampTz('notice_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_accounts') && Schema::hasColumn('payment_accounts', 'notice_at')) {
            Schema::table('payment_accounts', fn (Blueprint $t) => $t->dropColumn('notice_at'));
        }
    }
};
