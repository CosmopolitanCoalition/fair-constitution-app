<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane committee-ratio (W-0701, ruling committee-split-law 2026-12-14): two
 * nullable columns on committees that hold the two chamber counts a
 * committee's split between district and panel members came from. The page
 * states the split and these two counts.
 *
 * Nullable with no default, so PostgreSQL adds them without a table rewrite.
 * Older rows stay NULL. No backfill. A box without the committees table is
 * left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('committees')) {
            return;
        }

        foreach (['split_basis_a', 'split_basis_b'] as $column) {
            if (! Schema::hasColumn('committees', $column)) {
                Schema::table('committees', function (Blueprint $t) use ($column) {
                    $t->integer($column)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('committees')) {
            return;
        }

        foreach (['split_basis_a', 'split_basis_b'] as $column) {
            if (Schema::hasColumn('committees', $column)) {
                Schema::table('committees', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
