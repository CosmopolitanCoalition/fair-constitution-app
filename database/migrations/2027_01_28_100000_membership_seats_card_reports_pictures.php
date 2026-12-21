<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave W, lane "First start, installers and websites" (W-1095 to W-1103).
 *
 * org_member_levels.locked_at   W-1098: a locked level takes no new member. Present members stay.
 * org_member_levels.cost_text   W-1099: the cost of the level in the officer's own words.
 * org_member_levels.badge       W-1097: the badge of the level (one of a short list of signs).
 * org_seat_groups               W-1095: one member holds and pays for a set of seats.
 * org_seats                     W-1095: one given seat of a group: the offer, and the member once accepted.
 * org_memberships.seat_group_id W-1095: the membership sits on a seat of that group.
 * org_member_offers.seat_group_id  W-1095: the offer of a seat; the person accepts it.
 * org_memberships.leave_note    W-1101: the reason of a member who leaves, in their own words.
 * org_member_months             W-1100: joined and left for each month and level of an
 *                               organization, counted when it happens and read by the index.
 * site_files.width, widths      W-1102: the width of a picture and the widths of its smaller copies.
 * account_pictures              W-1103: the picture a person set for their account.
 *
 * New tables and nullable columns only: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('org_member_levels') && ! Schema::hasColumn('org_member_levels', 'locked_at')) {
            Schema::table('org_member_levels', function (Blueprint $t) {
                $t->timestampTz('locked_at')->nullable();
                $t->string('cost_text', 300)->nullable();
                $t->string('badge', 16)->nullable();
            });
        }
        if (! Schema::hasTable('org_seat_groups')) {
            Schema::create('org_seat_groups', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('holder_user_id');
                $t->uuid('level_id')->nullable();
                $t->unsignedSmallInteger('seats');
                $t->timestampsTz();
                $t->unique(['organization_id', 'holder_user_id']);
            });
        }
        if (! Schema::hasTable('org_seats')) {
            Schema::create('org_seats', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('seat_group_id');
                $t->uuid('offer_id');
                $t->uuid('user_id')->nullable(); // set when the person accepts
                $t->uuid('membership_id')->nullable();
                $t->timestampsTz();
                $t->index('seat_group_id');
                $t->index('membership_id');
                $t->unique('offer_id');
            });
        }
        if (Schema::hasTable('org_memberships') && ! Schema::hasColumn('org_memberships', 'seat_group_id')) {
            Schema::table('org_memberships', function (Blueprint $t) {
                $t->uuid('seat_group_id')->nullable();
                $t->string('leave_note', 500)->nullable();
            });
        }
        if (Schema::hasTable('org_member_offers') && ! Schema::hasColumn('org_member_offers', 'seat_group_id')) {
            Schema::table('org_member_offers', function (Blueprint $t) {
                $t->uuid('seat_group_id')->nullable();
            });
        }
        if (! Schema::hasTable('org_member_months')) {
            Schema::create('org_member_months', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->string('month', 7); // 2027-01
                $t->string('level_key', 36); // a level id, or "none"
                $t->unsignedInteger('joined')->default(0);
                $t->unsignedInteger('ended')->default(0); // members who left
                // A move between two levels is no join and no leaving of the organization: it is counted apart.
                $t->unsignedInteger('moved_in')->default(0);
                $t->unsignedInteger('moved_out')->default(0);
                $t->timestampsTz();
                $t->unique(['organization_id', 'month', 'level_key']);
            });
        }
        if (Schema::hasTable('site_files') && ! Schema::hasColumn('site_files', 'widths')) {
            Schema::table('site_files', function (Blueprint $t) {
                $t->unsignedInteger('width')->nullable();
                $t->string('widths', 60)->nullable(); // "480,960"
            });
        }
        if (! Schema::hasTable('account_pictures')) {
            Schema::create('account_pictures', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->string('path', 255);
                $t->string('mime', 40);
                $t->string('version', 16);
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_pictures');
        if (Schema::hasTable('site_files') && Schema::hasColumn('site_files', 'widths')) {
            Schema::table('site_files', fn (Blueprint $t) => $t->dropColumn(['width', 'widths']));
        }
        Schema::dropIfExists('org_member_months');
        if (Schema::hasTable('org_member_offers') && Schema::hasColumn('org_member_offers', 'seat_group_id')) {
            Schema::table('org_member_offers', fn (Blueprint $t) => $t->dropColumn('seat_group_id'));
        }
        if (Schema::hasTable('org_memberships') && Schema::hasColumn('org_memberships', 'seat_group_id')) {
            Schema::table('org_memberships', fn (Blueprint $t) => $t->dropColumn(['seat_group_id', 'leave_note']));
        }
        Schema::dropIfExists('org_seats');
        Schema::dropIfExists('org_seat_groups');
        if (Schema::hasTable('org_member_levels') && Schema::hasColumn('org_member_levels', 'locked_at')) {
            Schema::table('org_member_levels', fn (Blueprint $t) => $t->dropColumn(['locked_at', 'cost_text', 'badge']));
        }
    }
};
