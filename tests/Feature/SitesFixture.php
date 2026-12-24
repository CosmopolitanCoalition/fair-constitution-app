<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-1034, W-1035, W-1045: the sqlite tables a site test needs. Small hand-made users,
 * organization and connection tables, then the migrations of sites, articles and imports.
 */
trait SitesFixture
{
    protected function sitesTables(): void
    {
        foreach (['site_import_items', 'site_published_pages', 'site_moves', 'site_toolkit_orders', 'site_toolkit_parcels', 'site_toolkit_services', 'site_toolkit_requests', 'org_discord_grants', 'org_discord_members', 'site_search_figures', 'account_pictures', 'org_member_months', 'org_seats', 'org_seat_groups', 'site_form_entries', 'site_event_rules', 'organization_files', 'organization_media_libraries', 'personal_events', 'personal_calendars', 'site_redirects', 'site_imports', 'org_member_offers', 'org_member_levels', 'article_mail_sends', 'article_mail_readers', 'article_followers', 'feed_remote_posts', 'feed_circle_links', 'feed_post_files',
            'feed_reports', 'feed_hides', 'feed_reactions', 'feed_posts', 'feed_circle_members', 'feed_circles',
            'site_hosts', 'site_files', 'site_pages', 'sites', 'user_integrations', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('kind')->default('member');
            $t->string('status')->default('active');
            $t->timestampTz('applied_at')->nullable();
            $t->timestampTz('accepted_at')->nullable();
            $t->timestampTz('ended_at')->nullable();
            $t->uuid('accepted_by_user_id')->nullable();
            $t->string('end_reason')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('user_integrations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('provider', 24);
            $t->text('config')->nullable();
            $t->uuid('secret_id')->nullable();
            $t->boolean('enabled')->default(true);
            $t->string('last_status', 12)->nullable();
            $t->string('last_message', 200)->nullable();
            $t->timestampTz('last_checked_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'provider']);
        });
        // Wave V, lane 10: the calendars of an owner (W-1048) and the media libraries of an organization (W-1051),
        // with every column the site code reads or writes.
        Schema::create('personal_calendars', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->uuid('household_id')->nullable();
            $t->uuid('organization_id')->nullable();
            $t->string('name', 80);
            $t->string('color', 9)->nullable();
            $t->boolean('counts_as_busy')->default(true);
            $t->string('source', 24)->default('native');
            $t->timestampsTz();
        });
        Schema::create('personal_events', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->uuid('calendar_id');
            $t->string('title', 200);
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->boolean('all_day')->default(false);
            $t->string('location', 200)->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 12)->default('confirmed');
            $t->text('attendees')->nullable();
            $t->string('external_source', 24)->nullable();
            $t->string('external_id', 200)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organization_media_libraries', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('name', 120);
            $t->uuid('created_by')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organization_files', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('library_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->string('name', 180);
            $t->string('mime', 120);
            $t->unsignedBigInteger('bytes');
            $t->string('path', 255);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ($this->siteMigrations() as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        config(['cga.federation_self_url' => 'https://node.example.net', 'app.url' => 'https://node.example.net']);
    }

    /** @return list<string> */
    protected function siteMigrations(): array
    {
        return ['2026_12_18_140000_create_feed_posts', '2026_12_26_150000_create_post_files_and_reach', '2026_12_31_100000_create_sites',
            '2026_12_31_110000_create_long_posts', '2027_01_24_200000_site_imports_and_redirects', '2027_01_24_200100_site_search_fields',
            '2027_01_24_200300_org_member_levels_and_offers', '2027_01_25_210000_site_events_forms_edge',
            // Wave W: seats, the card, the lock, the cost text and the badge of a level, the report, picture copies, account pictures.
            '2027_01_28_100000_membership_seats_card_reports_pictures',
            // Wave O: the marks of the search services and the search figures (W-1107).
            '2027_01_29_120000_site_search_services',
            // Wave O: the Discord role of a membership level (W-1106).
            '2027_01_29_120100_org_discord_roles',
            // Wave O: the toolkit requests of a site (W-1050).
            '2027_01_29_120300_site_toolkit_requests',
            // W-1050: the orders, the parcel addresses and the print settings of the toolkits.
            '2027_02_02_100000_toolkit_print_orders',
            // W-1037: sites of any size and the move of a site to another box.
            '2027_02_01_110000_site_moves_and_large_sites'];
    }

    protected function person(string $email, ?string $display = null): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst((string) strtok($email, '@')), 'display_name' => $display, 'email' => $email,
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    protected function signOut(): void
    {
        app('auth')->forgetGuards();
    }
}
