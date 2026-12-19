<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator rulings of 2026-12-19, typed (rubric double-jeopardy-claim, jury-not-agree,
 * appeal-time-limit).
 *
 *   1. constitutional_settings.appeal_period_days: the amendable setting, the days a party has to
 *      appeal a closed case. Empty by design: a place that never amended it reads its parent, and
 *      with no value in the chain there is no limit (App\Services\Judiciary\AppealPeriod). The
 *      range is ConstitutionalValidator::SETTING_BOUNDS. The last day to appeal of a case is
 *      derived at read time from cases.closed_at; no case row holds it.
 *   2. double_jeopardy_claims and double_jeopardy_claim_votes: a party files a claim on a case,
 *      and each judge of its panel votes on the claim.
 *   3. The docket takes two new court forms: F-JDG-018 (the order for a jury that does not agree)
 *      and F-JDG-019 (the decision of the panel on a double jeopardy claim).
 *
 * COST ON A LARGE BOX (3 million rows in a table): no existing row of any table is read or
 * written. Step 1 adds a nullable column with no default: PostgreSQL changes the catalogue only,
 * in milliseconds, at any table size; it holds the table lock for that moment. Step 2 makes two
 * new, empty tables. Step 3 replaces one check NOT VALID: the catalogue changes and no row is
 * scanned (every existing value is still in the list). Each step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'appeal_period_days')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->smallInteger('appeal_period_days')->nullable();
            });
        }

        if (! Schema::hasTable('double_jeopardy_claims')) {
            Schema::create('double_jeopardy_claims', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('case_id');
                $t->uuid('panel_id')->nullable();
                $t->uuid('filed_by_user_id');
                $t->uuid('party_id')->nullable();
                $t->uuid('advocate_id')->nullable();
                $t->text('reason');
                $t->string('status', 16)->default('pending');
                $t->unsignedSmallInteger('votes_for')->nullable();
                $t->unsignedSmallInteger('votes_against')->nullable();
                $t->uuid('record_id')->nullable();
                $t->timestampTz('decided_at')->nullable();
                $t->timestampsTz();
                $t->index(['case_id', 'status'], 'double_jeopardy_claims_case_status_index');
            });
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE double_jeopardy_claims ADD CONSTRAINT double_jeopardy_claims_status_check CHECK (status IN ('pending', 'sustained', 'refused'))");
            }
        }

        if (! Schema::hasTable('double_jeopardy_claim_votes')) {
            Schema::create('double_jeopardy_claim_votes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('claim_id');
                $t->uuid('case_id');
                $t->uuid('judicial_seat_id');
                $t->uuid('user_id')->nullable();
                $t->boolean('sustain');
                $t->text('reason')->nullable();
                $t->timestampTz('voted_at');
                $t->timestampsTz();
                $t->unique(['claim_id', 'judicial_seat_id'], 'double_jeopardy_claim_votes_claim_seat_unique');
            });
        }

        if (Schema::hasTable('case_filings') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE case_filings DROP CONSTRAINT IF EXISTS case_filings_filing_form_check');
            DB::statement("ALTER TABLE case_filings ADD CONSTRAINT case_filings_filing_form_check CHECK (filing_form IN ('F-IND-017', 'F-ADV-001', 'F-ADV-002', 'F-ADV-003', 'F-ADV-004', 'F-JDG-001', 'F-JDG-002', 'F-JDG-003', 'F-JDG-009', 'F-JDG-010', 'F-JDG-011', 'F-JDG-012', 'F-JDG-013', 'F-JDG-014', 'F-JDG-016', 'F-JDG-017', 'F-JDG-018', 'F-JDG-019')) NOT VALID");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('double_jeopardy_claim_votes');
        Schema::dropIfExists('double_jeopardy_claims');

        if (Schema::hasColumn('constitutional_settings', 'appeal_period_days')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->dropColumn('appeal_period_days');
            });
        }
    }
};
