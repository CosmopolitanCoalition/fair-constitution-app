<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three court paths (lane court-paths):
 *   - two new case kinds: order_review (a challenge of an issued executive order) and
 *     org_dissolution (a case that asks the court to dissolve an organization);
 *   - the review facts of an executive order: when it was struck, the review outcome, and
 *     when the court suspended it;
 *   - the case that dissolved an organization (empty for a voluntary dissolution);
 *   - when a court was dissolved and the act that dissolved it.
 *
 * Every new column is nullable with no default, so no existing row is rewritten. The case kind
 * check is replaced NOT VALID, so existing rows are not scanned (every existing kind is still in
 * the list).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cases') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cases DROP CONSTRAINT IF EXISTS cases_kind_check');
            DB::statement("ALTER TABLE cases ADD CONSTRAINT cases_kind_check CHECK (kind IN ('civil', 'criminal', 'administrative', 'constitutional', 'order_review', 'org_dissolution')) NOT VALID");
        }

        // The court paths docket F-JDG-013 (dismissal) and F-JDG-014 (motion ruling). The
        // baseline check lists the docket forms up to F-JDG-010 only, so the F-JDG-011..014
        // entries were refused on PostgreSQL. The list is widened; no existing row is scanned.
        if (Schema::hasTable('case_filings') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE case_filings DROP CONSTRAINT IF EXISTS case_filings_filing_form_check');
            DB::statement("ALTER TABLE case_filings ADD CONSTRAINT case_filings_filing_form_check CHECK (filing_form IN ('F-IND-017', 'F-ADV-001', 'F-ADV-002', 'F-ADV-003', 'F-ADV-004', 'F-JDG-001', 'F-JDG-002', 'F-JDG-003', 'F-JDG-009', 'F-JDG-010', 'F-JDG-011', 'F-JDG-012', 'F-JDG-013', 'F-JDG-014')) NOT VALID");
        }

        if (Schema::hasTable('executive_orders')) {
            Schema::table('executive_orders', function (Blueprint $t) {
                if (! Schema::hasColumn('executive_orders', 'struck_at')) {
                    $t->timestampTz('struck_at')->nullable();
                }
                if (! Schema::hasColumn('executive_orders', 'review_outcome')) {
                    $t->string('review_outcome', 16)->nullable(); // upheld | struck
                }
                if (! Schema::hasColumn('executive_orders', 'suspended_at')) {
                    $t->timestampTz('suspended_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('organizations') && ! Schema::hasColumn('organizations', 'dissolved_by_case_id')) {
            Schema::table('organizations', function (Blueprint $t) {
                $t->uuid('dissolved_by_case_id')->nullable();
            });
        }

        if (Schema::hasTable('judiciaries')) {
            Schema::table('judiciaries', function (Blueprint $t) {
                if (! Schema::hasColumn('judiciaries', 'dissolved_at')) {
                    $t->timestampTz('dissolved_at')->nullable();
                }
                if (! Schema::hasColumn('judiciaries', 'dissolution_law_id')) {
                    $t->uuid('dissolution_law_id')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'executive_orders' => ['struck_at', 'review_outcome', 'suspended_at'],
            'organizations' => ['dissolved_by_case_id'],
            'judiciaries' => ['dissolved_at', 'dissolution_law_id'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }

        if (Schema::hasTable('cases') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cases DROP CONSTRAINT IF EXISTS cases_kind_check');
            DB::statement("ALTER TABLE cases ADD CONSTRAINT cases_kind_check CHECK (kind IN ('civil', 'criminal', 'administrative', 'constitutional')) NOT VALID");
        }
    }
};
