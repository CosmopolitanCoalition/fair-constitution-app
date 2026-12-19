<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling 2026-12-19 (rubric `legislature-answers-order`): a legislature may strike an
 * executive order (form F-LEG-051).
 *
 * executive_orders gets two columns that say who struck an order. A court strike leaves both
 * empty, as before. A strike by the legislature writes struck_by = 'legislature' and the id of
 * the adopted chamber vote.
 *
 * The strike rides the chamber-vote proposal rail under the kind executive_order_strike. The
 * proposal_kind CHECK lists the lawful kinds, so this widens it. Postgres only, following the
 * war_declaration precedent: keep the installed expression, add it back OR'd with the new kind,
 * NOT VALID (existing rows already passed). Sqlite has no such CHECK. Rerunnable.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const CONSTRAINT = 'chamber_vote_proposals_kind_check';

    public function up(): void
    {
        if (Schema::hasTable('executive_orders')) {
            Schema::table('executive_orders', function (Blueprint $t) {
                if (! Schema::hasColumn('executive_orders', 'struck_by')) {
                    $t->string('struck_by', 16)->nullable(); // legislature; empty for a court strike
                }
                if (! Schema::hasColumn('executive_orders', 'struck_vote_id')) {
                    $t->uuid('struck_vote_id')->nullable();
                }
            });
        }

        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('chamber_vote_proposals')) {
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

            if ($old !== null && ! str_contains($old->expression, 'executive_order_strike')) {
                DB::statement('ALTER TABLE chamber_vote_proposals DROP CONSTRAINT '.self::CONSTRAINT);
                DB::statement(
                    'ALTER TABLE chamber_vote_proposals ADD CONSTRAINT '.self::CONSTRAINT
                    ." CHECK (({$old->expression}) OR proposal_kind IN ('executive_order_strike')) NOT VALID"
                );
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // Recorded acts survive a code rollback; the constraint stays widened and the columns stay.
    }
};
