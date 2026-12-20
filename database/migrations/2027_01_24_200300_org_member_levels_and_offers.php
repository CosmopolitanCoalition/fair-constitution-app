<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1045: membership levels, a member list from a CSV file, and pages for members of a level.
 *
 * org_member_levels       the levels of membership of one organization (for example Supporter,
 *                         Member, Sustaining member), in the order the organization lists them.
 * org_memberships.level_id  the level of an active membership, when the organization uses levels.
 * org_member_offers       one line of an imported member list: an offer of membership to an email
 *                         address, at a level. An import never makes a member. The person accepts
 *                         the offer when they sign in with that address, and only then is a
 *                         membership written. The address is kept encrypted; email_hash finds the
 *                         offers of a person who signs in.
 * site_pages.members_only null for everyone; "members" for every active member of the
 *                         organization that owns the site; a level id for members of that level.
 *
 * New tables and nullable columns: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('org_member_levels')) {
            Schema::create('org_member_levels', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->string('name', 60);
                $t->unsignedSmallInteger('position')->default(0);
                $t->timestampsTz();
                $t->unique(['organization_id', 'name']);
            });
        }
        if (Schema::hasTable('org_memberships') && ! Schema::hasColumn('org_memberships', 'level_id')) {
            Schema::table('org_memberships', function (Blueprint $t) {
                $t->uuid('level_id')->nullable();
            });
        }
        if (! Schema::hasTable('org_member_offers')) {
            Schema::create('org_member_offers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->text('email'); // encrypted with the app key
                $t->string('email_hash', 64);
                $t->uuid('level_id')->nullable();
                $t->string('state', 10)->default('offered'); // offered | accepted | declined
                $t->uuid('imported_by');
                $t->timestampTz('answered_at')->nullable();
                $t->timestampsTz();
                $t->unique(['organization_id', 'email_hash']);
                $t->index(['email_hash', 'state']);
            });
        }
        if (Schema::hasTable('site_pages') && ! Schema::hasColumn('site_pages', 'members_only')) {
            Schema::table('site_pages', function (Blueprint $t) {
                $t->string('members_only', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('site_pages') && Schema::hasColumn('site_pages', 'members_only')) {
            Schema::table('site_pages', fn (Blueprint $t) => $t->dropColumn('members_only'));
        }
        Schema::dropIfExists('org_member_offers');
        if (Schema::hasTable('org_memberships') && Schema::hasColumn('org_memberships', 'level_id')) {
            Schema::table('org_memberships', fn (Blueprint $t) => $t->dropColumn('level_id'));
        }
        Schema::dropIfExists('org_member_levels');
    }
};
