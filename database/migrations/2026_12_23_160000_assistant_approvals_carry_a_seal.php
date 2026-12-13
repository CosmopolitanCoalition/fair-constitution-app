<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0602 - an approval request can carry sealed choices. A ballot card keeps the person's ranking
 * here, closed under a key made for that one card (App\Services\Assistant\BallotSeal). The column
 * is set to null when the card is approved, refused, replaced or past its time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_approvals') && ! Schema::hasColumn('assistant_approvals', 'sealed')) {
            Schema::table('assistant_approvals', function (Blueprint $t) {
                $t->text('sealed')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('assistant_approvals') && Schema::hasColumn('assistant_approvals', 'sealed')) {
            Schema::table('assistant_approvals', fn (Blueprint $t) => $t->dropColumn('sealed'));
        }
    }
};
