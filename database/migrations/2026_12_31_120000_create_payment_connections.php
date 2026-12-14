<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane pay-connections (W-0750): payment handles, the owner's own payment provider, pay buttons
 * and payment reports.
 *
 * The owner is a person, a household, an organization or the community of this node (owner_type
 * and owner_id, the same holders as App\Services\Credentials\AssetOwners). The node takes no money
 * and holds no money. A handle is display text and a checked link. A provider key is a sealed row
 * of user_secrets; payment_accounts names that row and never holds the key. A report records that
 * the provider said a payment was made. It holds no card data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_handles')) {
            Schema::create('payment_handles', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 16); // user | household | organization | community
                $t->string('owner_id', 64);
                // The person who owns the handle when owner_type is "user". The audience rules read this column. Null for every other holder.
                $t->uuid('user_id')->nullable();
                $t->string('kind', 24); // payment_link | zelle | cash_app | paypal_me | venmo | bank_note
                $t->string('label', 60);
                $t->string('text', 300); // what is shown
                $t->string('url', 300)->nullable(); // a checked https link, or null
                // For a person: "rings" (item_audiences decides). For any other holder: public | members | managers.
                $t->string('audience', 12)->default('managers');
                $t->smallInteger('position')->default(0);
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['owner_type', 'owner_id'], 'payment_handles_owner_idx');
            });
        }

        if (! Schema::hasTable('payment_accounts')) {
            Schema::create('payment_accounts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 16);
                $t->string('owner_id', 64);
                $t->string('provider', 16); // stripe | paypal
                $t->string('mode', 8); // test | live (Stripe), sandbox | live (PayPal)
                $t->uuid('key_credential_id')->nullable(); // the sealed provider key in user_secrets
                $t->uuid('signing_credential_id')->nullable(); // the sealed signing secret in user_secrets
                $t->json('settings')->nullable(); // values that are not secret, for example a PayPal client id
                $t->boolean('payer_names')->default(false); // keep the payer's name when the provider sends it
                $t->string('notice_token', 64)->unique(); // the last part of the address the provider sends its notices to
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id', 'provider'], 'payment_accounts_owner_provider_unique');
            });
        }

        if (! Schema::hasTable('payment_buttons')) {
            Schema::create('payment_buttons', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('account_id');
                $t->string('owner_type', 16);
                $t->string('owner_id', 64);
                $t->string('name', 80);
                $t->bigInteger('amount_minor')->nullable(); // null: the payer chooses the amount
                $t->string('currency', 3);
                $t->string('interval', 8)->default('once'); // once | month | year
                $t->boolean('listed')->default(true); // shown on the profile and the site
                $t->boolean('active')->default(true);
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['owner_type', 'owner_id'], 'payment_buttons_owner_idx');
                $t->index('account_id', 'payment_buttons_account_idx');
            });
        }

        // No foreign key: a report outlives the button and the account it came through.
        if (! Schema::hasTable('payment_reports')) {
            Schema::create('payment_reports', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('account_id');
                $t->uuid('button_id')->nullable();
                $t->string('owner_type', 16);
                $t->string('owner_id', 64);
                $t->string('provider', 16);
                $t->bigInteger('amount_minor');
                $t->string('currency', 3);
                $t->string('event_id', 120); // the provider's id of the notice. One report for each.
                $t->string('provider_ref', 120)->nullable(); // the provider's reference of the payment
                $t->string('payer_name', 120)->nullable(); // only when the provider sends it and the owner turned it on
                $t->timestampTz('paid_at');
                $t->timestampTz('created_at');
                $t->unique(['account_id', 'event_id'], 'payment_reports_event_unique');
                $t->index(['owner_type', 'owner_id', 'paid_at'], 'payment_reports_owner_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reports');
        Schema::dropIfExists('payment_buttons');
        Schema::dropIfExists('payment_accounts');
        Schema::dropIfExists('payment_handles');
    }
};
