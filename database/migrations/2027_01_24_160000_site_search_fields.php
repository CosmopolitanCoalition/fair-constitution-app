<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1035: what a search engine and a link preview read of a node site.
 *
 * site_pages.seo_title        the title of the page in a search result, when the owner sets one
 * site_pages.seo_description  the short description of the page, when the owner sets one
 * site_pages.share_file_id    the picture of the share card of the page (a site_files row)
 * site_pages.page_kind        page | about | contact: the structured data the page carries
 * sites.share_file_id         the picture of the share card of every page that has none of its own
 * sites.search_hidden         true when the owner asks search engines not to list the site
 *
 * Nullable columns and one column with a constant default: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_pages') && ! Schema::hasColumn('site_pages', 'seo_title')) {
            Schema::table('site_pages', function (Blueprint $t) {
                $t->string('seo_title', 120)->nullable();
                $t->string('seo_description', 300)->nullable();
                $t->uuid('share_file_id')->nullable();
                $t->string('page_kind', 12)->nullable();
            });
        }
        if (Schema::hasTable('sites') && ! Schema::hasColumn('sites', 'share_file_id')) {
            Schema::table('sites', function (Blueprint $t) {
                $t->uuid('share_file_id')->nullable();
                $t->boolean('search_hidden')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('site_pages', 'seo_title')) {
            Schema::table('site_pages', fn (Blueprint $t) => $t->dropColumn(['seo_title', 'seo_description', 'share_file_id', 'page_kind']));
        }
        if (Schema::hasColumn('sites', 'share_file_id')) {
            Schema::table('sites', fn (Blueprint $t) => $t->dropColumn(['share_file_id', 'search_hidden']));
        }
    }
};
