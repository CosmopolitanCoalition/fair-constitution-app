<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two facts on a household: how it decides (one of a small fixed set of rules) and who becomes
 * head when the head leaves or closes their account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('households')) {
            return;
        }
        Schema::table('households', function (Blueprint $t) {
            if (! Schema::hasColumn('households', 'decision_rule')) {
                $t->string('decision_rule', 24)->default('head_decides'); // head_decides | adults_together | any_adult
            }
            if (! Schema::hasColumn('households', 'successor_user_id')) {
                $t->uuid('successor_user_id')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('households')) {
            return;
        }
        foreach (['decision_rule', 'successor_user_id'] as $column) {
            if (Schema::hasColumn('households', $column)) {
                Schema::table('households', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
