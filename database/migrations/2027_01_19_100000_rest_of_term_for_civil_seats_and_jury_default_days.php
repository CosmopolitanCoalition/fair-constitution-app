<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work rows W-1056 and W-1059 (desk, 2026-12-20).
 *
 *   terms.replaces_term_id                         the term that was cut short, on the term of the
 *                                                  replacement who serves the rest of it. An election
 *                                                  board, an admin office and a department have no
 *                                                  seat row, so the term itself names what it takes
 *                                                  over (App\Support\RestOfTerm::openIn). Empty on a
 *                                                  full term.
 *   constitutional_settings.jury_vote_default_days the amendable setting: the days a jury has to vote
 *                                                  when the judge sets no time. Empty by design (a
 *                                                  place inherits; the default, 7, is in JuryVotes).
 *
 * COST ON A LARGE BOX: no existing row is read or written. Each step adds a nullable column with
 * no default: PostgreSQL changes the catalogue only, at any table size. No index is made: the
 * reader finds the terms of one body through the existing index on (office_type, office_id).
 * Each step may run again.
 */
return new class extends Migration
{
    private const COLUMNS = ['terms' => 'replaces_term_id', 'constitutional_settings' => 'jury_vote_default_days'];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $t) use ($column) {
                    $column === 'replaces_term_id' ? $t->uuid($column)->nullable() : $t->smallInteger($column)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
