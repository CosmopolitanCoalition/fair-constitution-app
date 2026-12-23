<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1037: a site with several host names.
 *
 * site_hosts.is_main          the one host name of a site that every other verified host name
 *                             of the site redirects to, with the same path. With no main host
 *                             each verified host serves the site, as before.
 * site_hosts.with_subdomains  the entry covers the domain and every name under it. One entry
 *                             then stands for the whole domain.
 *
 * Both columns have a default. No existing row is read or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_hosts')) {
            return;
        }
        Schema::table('site_hosts', function (Blueprint $t) {
            if (! Schema::hasColumn('site_hosts', 'is_main')) {
                $t->boolean('is_main')->default(false);
            }
            if (! Schema::hasColumn('site_hosts', 'with_subdomains')) {
                $t->boolean('with_subdomains')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('site_hosts')) {
            return;
        }
        Schema::table('site_hosts', function (Blueprint $t) {
            foreach (['is_main', 'with_subdomains'] as $column) {
                if (Schema::hasColumn('site_hosts', $column)) {
                    $t->dropColumn($column);
                }
            }
        });
    }
};
