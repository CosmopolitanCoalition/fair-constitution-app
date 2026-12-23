<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1107: the verification mark of a search service and the search figures of a site.
 *
 * sites.verify_google          the checked verification mark of Google Search Console, or null
 * sites.verify_bing            the checked verification mark of Bing Webmaster Tools, or null
 * sites.search_integration_id  the read-only search data connection an editor picked (user_integrations)
 * site_search_figures          one row per site: clicks, views and the top queries of the last 28 days
 *
 * Nullable columns and one new table: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sites') && ! Schema::hasColumn('sites', 'verify_google')) {
            Schema::table('sites', function (Blueprint $t) {
                $t->string('verify_google', 100)->nullable();
                $t->string('verify_bing', 64)->nullable();
                $t->uuid('search_integration_id')->nullable();
            });
        }
        if (! Schema::hasTable('site_search_figures')) {
            Schema::create('site_search_figures', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id')->unique();
                $t->string('property', 255)->nullable();   // the address the search service knows the site by
                $t->date('from_day')->nullable();
                $t->date('to_day')->nullable();
                $t->unsignedBigInteger('clicks')->default(0);
                $t->unsignedBigInteger('views')->default(0);
                $t->text('queries')->nullable();             // JSON: the top queries, each with clicks and views
                $t->boolean('ok')->default(false);
                $t->string('message', 300)->nullable();
                $t->timestampTz('fetched_at')->nullable();
                $t->timestampsTz();
                $t->index('fetched_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_search_figures');
        if (Schema::hasTable('sites') && Schema::hasColumn('sites', 'verify_google')) {
            Schema::table('sites', fn (Blueprint $t) => $t->dropColumn(['verify_google', 'verify_bing', 'search_integration_id']));
        }
    }
};
