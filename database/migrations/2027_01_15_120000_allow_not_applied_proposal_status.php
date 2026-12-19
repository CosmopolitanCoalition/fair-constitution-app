<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Operator ruling 2026-12-19 (rubric two-proposals-one-office): an act that passed its vote and
 * cannot be applied (the single office it creates exists already) closes as not_applied.
 *
 * The status CHECK of chamber_vote_proposals lists the lawful values, so this widens it. Postgres
 * only: the list is written whole (open, adopted, rejected, not_applied), NOT VALID (the rows
 * there already passed), under a short lock wait. Rerunnable: skipped when the value is admitted.
 * No row is changed.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const CONSTRAINT = 'chamber_vote_proposals_status_check';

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

            if ($old === null || ! str_contains((string) $old->expression, 'not_applied')) {
                DB::statement('ALTER TABLE chamber_vote_proposals DROP CONSTRAINT IF EXISTS chamber_vote_proposals_status_check');
                DB::statement("ALTER TABLE chamber_vote_proposals ADD CONSTRAINT chamber_vote_proposals_status_check CHECK (status IN ('open', 'adopted', 'rejected', 'not_applied')) NOT VALID");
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
