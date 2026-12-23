<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0750, W-1046, W-1104, W-1105: gifts, the price of a membership level, and member links.
 *
 * A pay button (payment_buttons) stays the one place that holds a price, and a payment report
 * (payment_reports) stays the one record of a payment. Both get a few nullable columns.
 *
 * payment_buttons.kind       null for a plain pay button, "gift" for a donation, "dues" for the
 *                            price of a membership level.
 * payment_buttons.level_id   the membership level a "dues" button is the price of.
 * payment_buttons.minimum_minor, suggested   the lowest amount and the amounts offered when the
 *                            payer chooses the amount.
 * payment_prices             the price of a button for one place, when it differs by place.
 * payment_reports.kind       the kind of the button at the time of the payment.
 * payment_reports.subject_id the membership a "dues" payment is for.
 * org_membership_dues        what each membership paid last, and until when it is paid.
 * organizations.member_links true when each member may make a link that invites others.
 * org_referrals              who joined by whose link. One row for each person and organization,
 *                            so a person is counted once.
 *
 * New tables and nullable columns: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_buttons') && ! Schema::hasColumn('payment_buttons', 'kind')) {
            Schema::table('payment_buttons', function (Blueprint $t) {
                $t->string('kind', 8)->nullable();
                $t->uuid('level_id')->nullable();
                $t->bigInteger('minimum_minor')->nullable();
                $t->json('suggested')->nullable();
            });
        }
        if (Schema::hasTable('payment_reports') && ! Schema::hasColumn('payment_reports', 'kind')) {
            Schema::table('payment_reports', function (Blueprint $t) {
                $t->string('kind', 8)->nullable();
                $t->uuid('subject_id')->nullable();
            });
        }
        if (! Schema::hasTable('payment_prices')) {
            Schema::create('payment_prices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('button_id');
                $t->uuid('jurisdiction_id');
                $t->bigInteger('amount_minor');
                $t->timestampsTz();
                $t->unique(['button_id', 'jurisdiction_id'], 'payment_prices_button_place_unique');
            });
        }
        if (! Schema::hasTable('org_membership_dues')) {
            Schema::create('org_membership_dues', function (Blueprint $t) {
                $t->uuid('membership_id')->primary();
                $t->uuid('organization_id');
                $t->uuid('level_id')->nullable();
                $t->bigInteger('amount_minor');
                $t->string('currency', 3);
                $t->string('interval', 8);
                $t->timestampTz('paid_at');
                $t->timestampTz('paid_until')->nullable(); // null: paid once, with no end
                $t->timestampsTz();
                $t->index('organization_id', 'org_membership_dues_org_idx');
            });
        }
        if (Schema::hasTable('organizations') && ! Schema::hasColumn('organizations', 'member_links')) {
            Schema::table('organizations', function (Blueprint $t) {
                $t->boolean('member_links')->nullable();
            });
        }
        if (! Schema::hasTable('org_referrals')) {
            Schema::create('org_referrals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('referrer_user_id');
                $t->uuid('user_id');
                $t->uuid('membership_id');
                $t->timestampTz('joined_at')->nullable(); // the day the organization accepted the person
                $t->timestampTz('paid_at')->nullable(); // the first dues payment the provider reported
                $t->timestampsTz();
                $t->unique(['organization_id', 'user_id'], 'org_referrals_person_unique');
                $t->index(['organization_id', 'referrer_user_id'], 'org_referrals_referrer_idx');
                $t->index('membership_id', 'org_referrals_membership_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('org_referrals');
        Schema::dropIfExists('org_membership_dues');
        Schema::dropIfExists('payment_prices');
        if (Schema::hasTable('organizations') && Schema::hasColumn('organizations', 'member_links')) {
            Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn('member_links'));
        }
        if (Schema::hasTable('payment_reports') && Schema::hasColumn('payment_reports', 'kind')) {
            Schema::table('payment_reports', fn (Blueprint $t) => $t->dropColumn(['kind', 'subject_id']));
        }
        if (Schema::hasTable('payment_buttons') && Schema::hasColumn('payment_buttons', 'kind')) {
            Schema::table('payment_buttons', fn (Blueprint $t) => $t->dropColumn(['kind', 'level_id', 'minimum_minor', 'suggested']));
        }
    }
};
