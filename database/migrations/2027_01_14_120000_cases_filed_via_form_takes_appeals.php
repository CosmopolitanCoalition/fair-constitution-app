<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF6-A (the court room guides): an appeal case opens.
 *
 * F-IND-027 (Appeal Filing, AppealFiling -> CaseService::openAppeal -> CaseService::open) writes a
 * new `cases` row with filed_via_form = 'F-IND-027'. The baseline CHECK cases_filed_via_form_check
 * lists only F-IND-017, F-ADV-001 and F-IND-016, so PostgreSQL refused every appeal. The tests of
 * the appeal ran on sqlite tables without the check. This lists the four forms that open a case.
 *
 * Postgres only (sqlite has no such check). NOT VALID: the rows already there passed the narrower
 * check. Rerunnable: the check is replaced only when it does not yet admit F-IND-027.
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
                  WHERE conrelid = 'cases'::regclass
                    AND conname = 'cases_filed_via_form_check'"
            );

            if ($old === null || ! str_contains((string) $old->expression, 'F-IND-027')) {
                DB::statement('ALTER TABLE cases DROP CONSTRAINT IF EXISTS cases_filed_via_form_check');
                DB::statement("ALTER TABLE cases ADD CONSTRAINT cases_filed_via_form_check CHECK (filed_via_form IN ('F-IND-017', 'F-ADV-001', 'F-IND-016', 'F-IND-027')) NOT VALID");
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // An appeal case already opened keeps its row; the check stays wide.
    }
};
