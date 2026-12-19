<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Operator ruling 2026-12-19 (rubric org-board-ten-seats): a board election of an organization is
 * ONE at-large ranked proportional race for each side of the board, whatever the number of seats.
 *
 * The seats CHECK of election_races held every type_a race to 1 to 9 seats. That band is the rule
 * of a legislature DISTRICT (a race of residents). A board race is a type_a race of owners or of
 * workers, so the band now binds a type_a race of residents only. Replaces the constraint of
 * 2026_07_25_000012 with the same list, one term wider.
 *
 * COST: no row is written and no row is read. The constraint is added NOT VALID: every row there
 * already passed the narrower rule, so each one passes this rule. On a table of 3 million rows the
 * cost is two catalogue statements under a short lock wait. Rerunnable: skipped when the term is
 * there. Postgres only: the sqlite fixtures carry no such constraint.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET lock_timeout = '5s'");

        try {
            $old = DB::selectOne(
                "SELECT pg_get_expr(conbin, conrelid) AS expression
                   FROM pg_constraint
                  WHERE conrelid = 'election_races'::regclass
                    AND conname = 'election_races_seats_check'"
            );

            if ($old === null || ! str_contains((string) $old->expression, 'electorate_type')) {
                DB::statement('ALTER TABLE election_races DROP CONSTRAINT IF EXISTS election_races_seats_check');
                DB::statement(<<<'SQL'
                    ALTER TABLE election_races
                      ADD CONSTRAINT election_races_seats_check CHECK (
                             (seat_kind = 'type_a'         AND seats >= 1 AND (seats <= 9 OR electorate_type IN ('owners', 'workers')))
                          OR (seat_kind = 'type_b'         AND seats >= 1)
                          OR (seat_kind = 'single'         AND seats = 1)
                          OR (seat_kind = 'exec_committee' AND seats >= 5)
                          OR (seat_kind = 'judicial_group' AND seats >= 5)
                      ) NOT VALID
                SQL);
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // A board race of ten or more seats may exist. The constraint stays widened.
    }
};
