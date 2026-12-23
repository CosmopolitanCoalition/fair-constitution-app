<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1046, W-1104: refunds, and the repeat payments that run at a provider.
 *
 * payment_reports.refunded_minor  what the owner gave back of this payment, or null.
 * payment_reports.invoice_ref     the invoice of the first charge of a repeat payment. A refund
 *                                 names the invoice, not the checkout.
 * payment_subscriptions           one row for each monthly or yearly payment that runs at the
 *                                 provider, so the node can end it when the membership ends.
 *
 * A new table and nullable columns: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_reports') && ! Schema::hasColumn('payment_reports', 'refunded_minor')) {
            Schema::table('payment_reports', function (Blueprint $t) {
                $t->bigInteger('refunded_minor')->nullable();
                $t->string('invoice_ref', 120)->nullable();
            });
        }
        if (! Schema::hasTable('payment_subscriptions')) {
            Schema::create('payment_subscriptions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('account_id');
                $t->uuid('button_id')->nullable();
                $t->uuid('subject_id')->nullable(); // the membership, for dues
                $t->string('provider_ref', 120); // the id of the repeat payment at the provider
                $t->string('state', 12); // active | ending (ends after the paid time) | stop (to be ended) | ended
                $t->string('last_error', 300)->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampsTz();
                $t->unique(['account_id', 'provider_ref'], 'payment_subscriptions_ref_unique');
                $t->index('subject_id', 'payment_subscriptions_subject_idx');
                $t->index(['state', 'checked_at'], 'payment_subscriptions_state_idx');
                $t->index('button_id', 'payment_subscriptions_button_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_subscriptions');
        if (Schema::hasTable('payment_reports') && Schema::hasColumn('payment_reports', 'refunded_minor')) {
            Schema::table('payment_reports', fn (Blueprint $t) => $t->dropColumn(['refunded_minor', 'invoice_ref']));
        }
    }
};
