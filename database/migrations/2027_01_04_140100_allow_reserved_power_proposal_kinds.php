<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * powers-age lane (W-0715, W-0716): allow the war_declaration and age_of_majority chamber-vote
 * proposal kinds.
 *
 * Both acts ride the existing chamber-vote proposal rail. The proposal_kind CHECK lists the
 * lawful kinds, so this widens it. Postgres only, following the budget_enactment precedent:
 * keep the installed expression, add it back OR'd with the new kinds, NOT VALID (existing rows
 * already passed). Sqlite has no such CHECK. Rerunnable: skipped when the kinds are admitted.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const CONSTRAINT = 'chamber_vote_proposals_kind_check';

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
                  WHERE conrelid = 'chamber_vote_proposals'::regclass
                    AND conname = ?",
                [self::CONSTRAINT]
            );

            if ($old !== null && ! str_contains($old->expression, 'war_declaration')) {
                DB::statement('ALTER TABLE chamber_vote_proposals DROP CONSTRAINT '.self::CONSTRAINT);
                DB::statement(
                    'ALTER TABLE chamber_vote_proposals ADD CONSTRAINT '.self::CONSTRAINT
                    ." CHECK (({$old->expression}) OR proposal_kind IN ('war_declaration', 'age_of_majority')) NOT VALID"
                );
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // Recorded acts survive a code rollback; the constraint stays widened.
    }
};
