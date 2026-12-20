<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling of 2026-12-19, night (rubric replacement-term): the replacement for an
 * appointed judge, a governor or a board member serves the rest of the term, never a new
 * full term.
 *
 * judicial_seats.rest_of_term_ends_on and board_seats.rest_of_term_ends_on: the end date of
 * the term that was cut short, written when the seat reopens (App\Support\RestOfTerm). Empty
 * on a seat that opened new or reopened after a term ran to its end: that seat gets a full term.
 *
 * COST ON A LARGE BOX: no existing row is read or written. Each step adds a nullable column
 * with no default: PostgreSQL changes the catalogue only, at any table size. Each step may run
 * again. A seat that is vacant today keeps an empty value and gets a full term, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['judicial_seats', 'board_seats'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'rest_of_term_ends_on')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->date('rest_of_term_ends_on')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['judicial_seats', 'board_seats'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'rest_of_term_ends_on')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('rest_of_term_ends_on');
                });
            }
        }
    }
};
