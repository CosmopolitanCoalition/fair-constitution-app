<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1120: the open accounts of an organization.
 *
 * org_open_books    does the organization show its accounts to everybody, and the last reading of the costs.
 * org_book_entries  what the organization received or paid outside the payments of this box: written by
 *                   hand, or read from a connected account of a paid service.
 *
 * The payments of this box stay in payment_reports, the one record of a payment. Nothing is copied.
 * payment_reports.is_test  was the payment made in the test mode of the provider? A nullable column with
 *                          no default, so no existing row is written. Such a payment is no receipt.
 *
 * Two new empty tables. No existing row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('org_open_books')) {
            Schema::create('org_open_books', function (Blueprint $t) {
                $t->uuid('organization_id')->primary();
                $t->boolean('is_open')->default(false);
                $t->string('intro', 500)->nullable();
                $t->uuid('button_id')->nullable();         // the donation button beside the accounts
                $t->text('reads')->nullable();             // JSON: account id => {at, ok}
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('org_book_entries')) {
            Schema::create('org_book_entries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->string('kind', 8);                     // receipt | cost
                $t->string('title', 120);
                $t->string('note', 300)->nullable();
                $t->bigInteger('amount_minor');
                $t->string('currency', 3);
                $t->date('day');
                $t->string('source', 6)->default('hand');  // hand | read
                $t->uuid('org_account_id')->nullable();
                $t->string('read_key', 60)->nullable();    // service, its own account, month and currency: a month read again replaces its own line
                $t->uuid('added_by')->nullable();
                $t->timestampTz('taken_back_at')->nullable();
                $t->timestampsTz();
                $t->unique(['organization_id', 'read_key'], 'org_book_entries_read_unique');
                $t->index(['organization_id', 'day'], 'org_book_entries_day_idx');
            });
        }
        if (Schema::hasTable('payment_reports') && ! Schema::hasColumn('payment_reports', 'is_test')) {
            Schema::table('payment_reports', fn (Blueprint $t) => $t->boolean('is_test')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_reports') && Schema::hasColumn('payment_reports', 'is_test')) {
            Schema::table('payment_reports', fn (Blueprint $t) => $t->dropColumn('is_test'));
        }
        Schema::dropIfExists('org_book_entries');
        Schema::dropIfExists('org_open_books');
    }
};
