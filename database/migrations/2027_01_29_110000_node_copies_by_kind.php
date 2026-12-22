<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0668: a copy home takes every kind of backup of this box: the rows of people, the chat
 * databases and the files.
 *
 * node_copy_homes.kinds        the kinds the owner sends to this home. Empty: every kind.
 * node_copies.kind             the kind one copy holds.
 * node_copy_holdings.series    on the copy home: the kind the sending box named. The number of
 *                              copies to keep counts for each kind, so hourly rows do not push out files.
 * node_copy_drills.item_name   the full name of a restored file. table_name holds 64 characters only.
 *
 * The new columns have a constant default or none. No existing row is worked on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_copy_homes') && ! Schema::hasColumn('node_copy_homes', 'kinds')) {
            Schema::table('node_copy_homes', fn (Blueprint $t) => $t->json('kinds')->nullable());
        }
        if (Schema::hasTable('node_copies') && ! Schema::hasColumn('node_copies', 'kind')) {
            Schema::table('node_copies', fn (Blueprint $t) => $t->string('kind', 10)->default('people'));
        }
        if (Schema::hasTable('node_copy_holdings') && ! Schema::hasColumn('node_copy_holdings', 'series')) {
            Schema::table('node_copy_holdings', fn (Blueprint $t) => $t->string('series', 10)->default('people'));
        }
        if (Schema::hasTable('node_copy_drills') && ! Schema::hasColumn('node_copy_drills', 'item_name')) {
            Schema::table('node_copy_drills', fn (Blueprint $t) => $t->string('item_name', 500)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['node_copy_homes' => 'kinds', 'node_copies' => 'kind', 'node_copy_holdings' => 'series', 'node_copy_drills' => 'item_name'] as $table => $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
