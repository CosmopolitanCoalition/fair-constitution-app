<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave V, lane 10 (W-1048, W-1049, W-1053): events, forms and the edge cache of a node site.
 *
 * site_event_rules    who may see one event of the owner's calendar on the site. A row exists only
 *                     for an event that is for members: "members" for every active member of the
 *                     organization that owns the site, or a level id for members of that level.
 * site_form_entries   one entry a visitor sent through a form block. The answers are kept
 *                     encrypted with the app key. No address of the visitor's device is kept.
 * sites.edge_*        the owner's own connection that purges the edge cache when the site is
 *                     published, and what the last purge answered.
 *
 * New tables and nullable columns: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_event_rules')) {
            Schema::create('site_event_rules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->uuid('event_id')->unique();
                $t->string('members', 40);
                $t->timestampsTz();
                $t->index('site_id');
            });
        }
        if (! Schema::hasTable('site_form_entries')) {
            Schema::create('site_form_entries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->uuid('block_id');
                $t->string('page_slug', 40);
                $t->string('form_title', 120);
                $t->text('answers'); // encrypted JSON: a list of {label, value}
                $t->timestampTz('read_at')->nullable();
                $t->timestampsTz();
                $t->index(['site_id', 'created_at']);
            });
        }
        if (Schema::hasTable('sites') && ! Schema::hasColumn('sites', 'edge_integration_id')) {
            Schema::table('sites', function (Blueprint $t) {
                $t->uuid('edge_integration_id')->nullable(); // a user_integrations row of the service cloudflare
                $t->boolean('edge_ok')->nullable();
                $t->string('edge_message', 200)->nullable();
                $t->timestampTz('edge_checked_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sites') && Schema::hasColumn('sites', 'edge_integration_id')) {
            Schema::table('sites', fn (Blueprint $t) => $t->dropColumn(['edge_integration_id', 'edge_ok', 'edge_message', 'edge_checked_at']));
        }
        Schema::dropIfExists('site_form_entries');
        Schema::dropIfExists('site_event_rules');
    }
};
