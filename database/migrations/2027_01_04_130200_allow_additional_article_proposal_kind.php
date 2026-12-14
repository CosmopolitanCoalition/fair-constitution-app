<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lane exec-articles (W-0714): allow the additional_article chamber-vote
 * proposal kind.
 *
 * A jurisdiction with no constituent jurisdictions decides an additional
 * article by a supermajority of its own legislature. That vote rides the
 * existing chamber-vote proposal rail. The proposal_kind CHECK lists the
 * lawful kinds, so this adds additional_article to it.
 *
 * Postgres only, following the budget_enactment precedent: keep the installed
 * expression, add it back OR'd with the new kind, NOT VALID (existing rows
 * already passed). Sqlite has no such CHECK, so this does nothing there.
 * It can run again: it does nothing when the kind is already allowed.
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

            if ($old !== null && ! str_contains($old->expression, 'additional_article')) {
                DB::statement('ALTER TABLE chamber_vote_proposals DROP CONSTRAINT '.self::CONSTRAINT);
                DB::statement(
                    'ALTER TABLE chamber_vote_proposals ADD CONSTRAINT '.self::CONSTRAINT
                    ." CHECK (({$old->expression}) OR proposal_kind IN ('additional_article')) NOT VALID"
                );
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // Recorded article votes survive a code rollback; the constraint stays widened.
    }
};
