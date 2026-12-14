<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane public-finance (W-0703): the tables the public finance actions need.
 *
 * Every table touched here is small: one row per act, levy, return, borrowing or grant.
 * No big table is changed. The money itself stays on the one ledger (ledger_entries);
 * nothing here holds a balance.
 *
 *   finance_act_schedules  The schedule of a revenue act or a borrowing act. It rides a bill and
 *                          takes effect only when the bill is enacted. Until then no revenue
 *                          stream, levy or borrowing exists.
 *   levies (+4 columns)    A fixed amount, who owes it, the period and the start date.
 *   revenue_streams (+1)   The schedule that created the stream.
 *   tax_filings (+3)       What was paid, who filed (a person or an organization), how often it was amended.
 *   borrowings (+5)        What the lender committed, what was drawn and repaid, the term and the purpose.
 *   grant_programmes       An open grant programme inside one budget line.
 *   grant_applications(+4) The programme, a person applicant, the account to pay and the reason for a decision.
 *   public_finance_events  One row per money movement: the ledger entry group and the audit sequence number.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('finance_act_schedules')) {
            Schema::create('finance_act_schedules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->uuid('legislature_id');
                $t->uuid('bill_id');
                $t->string('kind', 16);                 // revenue | borrowing
                $t->json('schedule');
                $t->uuid('currency_id')->nullable();
                $t->string('status', 16)->default('pending'); // pending | in_force | lapsed
                $t->uuid('law_id')->nullable();
                $t->uuid('result_id')->nullable();      // the revenue stream or the borrowing it created
                $t->timestampsTz();

                $t->unique('bill_id');
                $t->index(['jurisdiction_id', 'status']);
            });
        }

        if (Schema::hasTable('levies')) {
            Schema::table('levies', function (Blueprint $t) {
                if (! Schema::hasColumn('levies', 'amount')) {
                    $t->decimal('amount', 24, 6)->nullable();
                }
                if (! Schema::hasColumn('levies', 'payer_kind')) {
                    $t->string('payer_kind', 16)->nullable();   // residents | organizations
                }
                if (! Schema::hasColumn('levies', 'period_kind')) {
                    $t->string('period_kind', 16)->nullable();  // year | quarter | month
                }
                if (! Schema::hasColumn('levies', 'starts_on')) {
                    $t->date('starts_on')->nullable();
                }
            });
        }

        if (Schema::hasTable('revenue_streams') && ! Schema::hasColumn('revenue_streams', 'schedule_id')) {
            Schema::table('revenue_streams', fn (Blueprint $t) => $t->uuid('schedule_id')->nullable());
        }

        if (Schema::hasTable('tax_filings')) {
            Schema::table('tax_filings', function (Blueprint $t) {
                if (! Schema::hasColumn('tax_filings', 'paid')) {
                    $t->decimal('paid', 24, 6)->default(0);
                }
                if (! Schema::hasColumn('tax_filings', 'filer_kind')) {
                    $t->string('filer_kind', 16)->nullable();   // person | organization
                }
                if (! Schema::hasColumn('tax_filings', 'amendments')) {
                    $t->integer('amendments')->default(0);
                }
            });
            if (! $this->indexExists('tax_filings', 'tax_filings_levy_period_idx')) {
                Schema::table('tax_filings', fn (Blueprint $t) => $t->index(['levy_id', 'period'], 'tax_filings_levy_period_idx'));
            }
            if (! $this->indexExists('tax_filings', 'tax_filings_jurisdiction_idx')) {
                Schema::table('tax_filings', fn (Blueprint $t) => $t->index(['jurisdiction_id', 'id'], 'tax_filings_jurisdiction_idx'));
            }
        }

        if (Schema::hasTable('borrowings')) {
            Schema::table('borrowings', function (Blueprint $t) {
                foreach (['committed', 'drawn', 'repaid'] as $column) {
                    if (! Schema::hasColumn('borrowings', $column)) {
                        $t->decimal($column, 24, 6)->default(0);
                    }
                }
                if (! Schema::hasColumn('borrowings', 'term_months')) {
                    $t->integer('term_months')->nullable();
                }
                if (! Schema::hasColumn('borrowings', 'purpose')) {
                    $t->string('purpose', 240)->nullable();
                }
                if (! Schema::hasColumn('borrowings', 'schedule_id')) {
                    $t->uuid('schedule_id')->nullable();
                }
            });
        }

        if (! Schema::hasTable('grant_programmes')) {
            Schema::create('grant_programmes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->uuid('appropriation_id');
                $t->string('name', 160);
                $t->text('description')->nullable();
                $t->string('status', 16)->default('open'); // open | closed
                $t->uuid('opened_by_member_id')->nullable();
                $t->timestampsTz();

                $t->index('jurisdiction_id');
                $t->index('appropriation_id');
            });
        }

        if (Schema::hasTable('grant_applications')) {
            Schema::table('grant_applications', function (Blueprint $t) {
                if (! Schema::hasColumn('grant_applications', 'programme_id')) {
                    $t->uuid('programme_id')->nullable();
                }
                if (! Schema::hasColumn('grant_applications', 'applicant_user_id')) {
                    $t->uuid('applicant_user_id')->nullable();
                }
                if (! Schema::hasColumn('grant_applications', 'payee_account_id')) {
                    $t->uuid('payee_account_id')->nullable();
                }
                if (! Schema::hasColumn('grant_applications', 'decision_reason')) {
                    $t->text('decision_reason')->nullable();
                }
            });
            // A person may apply, so an application no longer always names an organization.
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE grant_applications ALTER COLUMN applicant_org_id DROP NOT NULL');
            }
        }

        if (! Schema::hasTable('public_finance_events')) {
            Schema::create('public_finance_events', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->uuid('currency_id');
                $t->string('kind', 32);           // levy_payment | levy_refund | borrowing_draw | borrowing_repayment | grant_payment
                $t->string('group_type', 32);     // revenue_streams | borrowings | grant_programmes
                $t->uuid('group_id');
                $t->string('subject_type', 32);   // tax_filings | borrowings | grant_disbursements
                $t->uuid('subject_id');
                $t->decimal('amount', 24, 6);
                $t->uuid('entry_group');
                $t->string('form_id', 16);
                $t->unsignedBigInteger('audit_seq')->nullable();
                // A tax payment belongs to a return, so it is private to the filer and the treasury officers.
                $t->boolean('private')->default(false);
                $t->timestampTz('created_at');

                $t->index(['jurisdiction_id', 'created_at']);
                $t->index(['group_type', 'group_id']);
                $t->index(['subject_type', 'subject_id']);
            });
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        try {
            foreach (Schema::getIndexes($table) as $index) {
                if (($index['name'] ?? null) === $name) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    public function down(): void
    {
        Schema::dropIfExists('public_finance_events');
        Schema::dropIfExists('grant_programmes');
        Schema::dropIfExists('finance_act_schedules');
    }
};
