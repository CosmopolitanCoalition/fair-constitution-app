<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lane R1 (schema rules): the live room of a court case can be written.
 *
 * A court case has a public live room (MatrixRoom::ENTITY_CASE = 'case'; InstitutionRoomController
 * asks ProvisionMatrixRoomJob for it, MatrixRoomProvisioner::KINDS lists it, and
 * MatrixRoomCreationService writes the row with entity_type = 'case'). The baseline CHECK
 * matrix_rooms_entity_type_check does not list 'case', so PostgreSQL refused every such row. The
 * tests ran on sqlite tables without the check (found by scripts/audit/schema_audit.py). This adds
 * 'case' to the list. No other value changes.
 *
 * Postgres only. NOT VALID: the rows already there passed the narrower check. Rerunnable: the check
 * is replaced only when it does not yet admit 'case'.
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
                  WHERE conrelid = 'matrix_rooms'::regclass
                    AND conname = 'matrix_rooms_entity_type_check'"
            );

            if ($old === null || ! str_contains((string) $old->expression, "'case'")) {
                DB::statement('ALTER TABLE matrix_rooms DROP CONSTRAINT IF EXISTS matrix_rooms_entity_type_check');
                DB::statement("ALTER TABLE matrix_rooms ADD CONSTRAINT matrix_rooms_entity_type_check CHECK (entity_type IN ('jurisdiction', 'organization', 'legislature', 'executive', 'judiciary', 'case', 'board', 'bill', 'referendum_question', 'petition', 'committee_meeting', 'candidacy', 'social_space')) NOT VALID");
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // A case room already written keeps its row; the check stays wide.
    }
};
