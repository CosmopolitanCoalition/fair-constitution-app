<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling 2026-12-19 (rubric jury-remaining-steps): the rest of jury service. A judge of
 * the panel clears or excuses each screened juror and seats the jury. Each seated juror records a
 * vote. The app computes the verdict of the jury from the votes.
 *
 *   - `jury_votes`: one row per seated juror and jury, the vote of the juror now. A juror may
 *     change the vote until the jury agrees; then the verdict is recorded and the votes stand.
 *   - the docket takes two new court forms (F-JDG-016 jury seating order, F-JDG-017 testimony
 *     record) and one new kind of entry (`testimony`).
 *
 * Cost: `jury_votes` is a new, empty table. The two checks of `case_filings` are replaced NOT
 * VALID: PostgreSQL changes the catalogue only and scans no existing row (every existing value is
 * still in each list). No existing row of any table is read or written, at any table size.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jury_votes')) {
            Schema::create('jury_votes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('jury_id');
                $t->uuid('case_id');
                $t->uuid('jury_member_id');
                $t->uuid('user_id');
                $t->string('outcome', 20);
                $t->timestampTz('voted_at');
                $t->timestampsTz();
                $t->unique(['jury_id', 'jury_member_id'], 'jury_votes_jury_member_unique');
            });
        }

        if (Schema::hasTable('case_filings') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE case_filings DROP CONSTRAINT IF EXISTS case_filings_filing_form_check');
            DB::statement("ALTER TABLE case_filings ADD CONSTRAINT case_filings_filing_form_check CHECK (filing_form IN ('F-IND-017', 'F-ADV-001', 'F-ADV-002', 'F-ADV-003', 'F-ADV-004', 'F-JDG-001', 'F-JDG-002', 'F-JDG-003', 'F-JDG-009', 'F-JDG-010', 'F-JDG-011', 'F-JDG-012', 'F-JDG-013', 'F-JDG-014', 'F-JDG-016', 'F-JDG-017')) NOT VALID");
            DB::statement('ALTER TABLE case_filings DROP CONSTRAINT IF EXISTS case_filings_filing_kind_check');
            DB::statement("ALTER TABLE case_filings ADD CONSTRAINT case_filings_filing_kind_check CHECK (filing_kind IN ('case_filing', 'motion', 'evidence', 'brief', 'order', 'panel_assignment', 'jury_order', 'opinion', 'sentence', 'warrant', 'ruling', 'testimony')) NOT VALID");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jury_votes');
    }
};
