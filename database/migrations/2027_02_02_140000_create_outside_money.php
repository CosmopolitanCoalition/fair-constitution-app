<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1117: what the box reads from a bank or an exchange (ReadProvider): the accounts with
 * their balances, and the transactions.
 *
 * An amount is a whole number written as text, with a count of decimals, because a coin with 18
 * decimals does not fit in a number of the database. A currency is a code of up to 24 signs.
 *
 * These rows are private to the owner. They are not in the list of what a box copies to another box,
 * and nothing of the community economy reads them. The key is in user_secrets, sealed, and never here.
 * Four new tables. No existing row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        // How the reading of one connection goes. The id is the id of the row in payment_accounts.
        if (! Schema::hasTable('outside_money_reads')) {
            Schema::create('outside_money_reads', function (Blueprint $t) {
                $t->uuid('account_id')->primary();
                $t->timestampTz('next_at')->nullable();
                $t->timestampTz('claimed_at')->nullable(); // a read runs now; an old mark is a read that was stopped
                $t->timestampTz('read_at')->nullable(); // the last read that gave something
                $t->string('problem', 16)->nullable(); // a code of OutsideMoney::PROBLEMS
                $t->string('note', 300)->nullable(); // the words of the provider about it, as data
                $t->date('day')->nullable();
                $t->smallInteger('reads_that_day')->default(0);
                $t->timestampsTz();
            });
        }

        // The approvals a person gave at a bank, for a provider that needs one (ApprovedAtBank).
        if (! Schema::hasTable('outside_money_approvals')) {
            Schema::create('outside_money_approvals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('account_id'); // payment_accounts
                $t->uuid('asked_by');
                $t->string('bank', 160);
                $t->string('country', 2);
                $t->string('state_hash', 64)->nullable()->unique(); // while the person is at the bank
                $t->timestampTz('state_until')->nullable();
                $t->string('session_ref', 80)->nullable(); // the provider's id of the approval. It opens nothing without the sealed key.
                $t->timestampTz('ends_at')->nullable();
                $t->json('accounts')->nullable();
                $t->timestampsTz();
                $t->index('account_id', 'outside_money_approvals_account_idx');
            });
        }

        // The owner is on the row, so a copy can stay after the connection ends, and a new connection finds it again.
        if (! Schema::hasTable('outside_money_accounts')) {
            Schema::create('outside_money_accounts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('account_id')->nullable(); // payment_accounts; null when it was disconnected
                $t->string('owner_type', 16);
                $t->string('owner_id', 64);
                $t->string('provider', 16);
                $t->string('ref', 190); // the provider's own id of the account
                $t->string('name', 160);
                $t->string('place', 160)->nullable(); // the name of the bank
                $t->string('amount', 80);
                $t->smallInteger('decimals')->default(2);
                $t->string('currency', 24);
                $t->timestampTz('balance_at')->nullable();
                $t->timestampTz('read_at');
                $t->timestampTz('moves_at')->nullable(); // the last time its transactions came without a hole
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id', 'provider', 'ref'], 'outside_money_accounts_ref_unique');
                $t->index('account_id', 'outside_money_accounts_account_idx');
            });
        }

        if (! Schema::hasTable('outside_money_transactions')) {
            Schema::create('outside_money_transactions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('money_account_id'); // outside_money_accounts
                $t->string('ref', 190); // the provider's own id of the transaction. One row for each.
                $t->string('amount', 80); // "-" at the start: the money left the account
                $t->smallInteger('decimals')->default(2);
                $t->string('currency', 24);
                $t->timestampTz('at');
                $t->string('kind', 80)->nullable(); // the code of the provider for what it was
                $t->string('text', 300)->nullable();
                $t->boolean('pending')->default(false);
                $t->timestampsTz();
                $t->unique(['money_account_id', 'ref'], 'outside_money_transactions_ref_unique');
                $t->index(['money_account_id', 'at'], 'outside_money_transactions_at_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outside_money_transactions');
        Schema::dropIfExists('outside_money_accounts');
        Schema::dropIfExists('outside_money_approvals');
        Schema::dropIfExists('outside_money_reads');
    }
};
