<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1114. Two new tables; no existing row is touched.
 *
 * outside_ad_campaigns holds one row for each paid ad an owner made for one of their own posts: the hard
 * total, the audience, the dates, who confirmed the total, what the platform calls it and its results.
 * The platform charges the ad account of the owner. No card data and no key stand here.
 *
 * outside_post_figures holds the last numbers of a post in the place it went out to (outside_posts).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outside_ad_campaigns')) {
            Schema::create('outside_ad_campaigns', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 12);                 // user | organization
                $t->uuid('owner_id');
                $t->uuid('connection_id')->nullable();        // user_integrations
                $t->uuid('org_account_id')->nullable();       // org_accounts
                $t->string('platform', 16);
                $t->string('ad_account', 80);                 // the ad account at the platform
                $t->string('ad_account_name', 200)->nullable();
                $t->char('currency', 3);
                $t->string('name', 80);
                $t->string('source_kind', 8);                 // sent | archive | link
                $t->uuid('source_id')->nullable();            // outside_posts or outside_archive_posts
                $t->text('post');                             // what the platform calls the post, as JSON
                $t->text('audience');                         // countries and ages, as JSON
                $t->string('category', 12);                   // none | politics | jobs | housing | credit
                $t->string('advertiser', 100);                // who pays, as the readers of the ad see it
                $t->bigInteger('total_minor');                // the hard total limit, in the smallest unit of the currency
                $t->timestampTz('starts_at');
                $t->timestampTz('ends_at');
                $t->string('state', 10)->default('draft');    // draft | making | paused | starting | running | stopping | stopped | failed
                $t->string('end_reason', 10)->nullable();     // person | ended | limit | account | owner | outside | lost
                $t->text('outside')->nullable();              // the ids at the platform, as JSON
                $t->text('results')->nullable();              // the last numbers, as JSON
                $t->text('message')->nullable();              // the code of the last refusal with its values, as JSON
                $t->unsignedInteger('tries')->default(0);
                $t->uuid('created_by');
                $t->uuid('confirmed_by')->nullable();
                $t->timestampTz('confirmed_at')->nullable();
                $t->bigInteger('confirmed_minor')->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->uuid('stopped_by')->nullable();
                $t->timestampTz('stop_asked_at')->nullable();
                $t->timestampTz('stopped_at')->nullable();    // when the platform said that it stopped
                $t->timestampTz('read_at')->nullable();
                $t->timestampTz('next_at')->nullable();       // when the box works on it next; null means never
                $t->timestampTz('lease_until')->nullable();
                $t->timestampsTz();
                $t->index(['owner_type', 'owner_id', 'created_at'], 'outside_ad_campaigns_owner_idx');
                $t->index(['next_at'], 'outside_ad_campaigns_due_idx');
                $t->index(['source_kind', 'source_id'], 'outside_ad_campaigns_source_idx');
                $t->index(['connection_id'], 'outside_ad_campaigns_conn_idx');
                $t->index(['org_account_id'], 'outside_ad_campaigns_org_idx');
            });
        }
        if (! Schema::hasTable('outside_post_figures')) {
            Schema::create('outside_post_figures', function (Blueprint $t) {
                $t->uuid('post_id')->primary();               // outside_posts
                $t->string('owner_type', 12);
                $t->uuid('owner_id');
                $t->text('figures')->nullable();              // seen, liked, answered, shared, as JSON
                $t->text('message')->nullable();              // the code of the last refusal, as JSON
                $t->timestampTz('read_at')->nullable();       // the last read that gave numbers
                $t->timestampTz('tried_at')->nullable();
                $t->index(['owner_type', 'owner_id'], 'outside_post_figures_owner_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outside_post_figures');
        Schema::dropIfExists('outside_ad_campaigns');
    }
};
