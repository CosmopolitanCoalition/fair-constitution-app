<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane sites (W-0748): websites on a node.
 *
 * sites        one site of one owner (a person, a household, an organization or the community of
 *              this node). The columns title to front_page_id are the draft. "published" holds the
 *              copy a visitor reads, made at the moment of publishing. A draft is never public.
 * site_pages   the pages of a site. "blocks" is the ordered list of blocks of the draft, as JSON.
 * site_files   the pictures the owner put on the site. The bytes are on the private disk under
 *              sites/<site id>/<file id>. A visitor reads a file only when the published copy names it.
 * site_hosts   the owner's own host names for the site. host_key is set when the host is checked,
 *              and its unique index keeps a host with one site only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sites')) {
            Schema::create('sites', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 14); // user | household | organization | community
                $t->uuid('owner_id');
                $t->string('slug', 40)->unique(); // the public path: /site/<slug>
                $t->string('title', 120);
                $t->string('description', 300)->nullable();
                $t->string('theme', 8)->default('light'); // light | dark
                $t->string('accent', 12)->default('purple');
                $t->text('menu')->nullable(); // JSON list of page ids, in menu order
                $t->uuid('front_page_id')->nullable();
                $t->text('published')->nullable(); // JSON copy a visitor reads
                $t->timestampTz('published_at')->nullable();
                $t->uuid('analytics_integration_id')->nullable(); // a user_integrations row of the site_analytics service
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id']); // one site per owner
            });
        }
        if (! Schema::hasTable('site_pages')) {
            Schema::create('site_pages', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->string('slug', 40);
                $t->string('title', 120);
                $t->text('blocks')->nullable(); // JSON list of blocks
                $t->unsignedSmallInteger('position')->default(0);
                $t->timestampsTz();
                $t->unique(['site_id', 'slug']);
            });
        }
        if (! Schema::hasTable('site_files')) {
            Schema::create('site_files', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->string('name', 180);
                $t->string('mime', 40);
                $t->unsignedBigInteger('bytes');
                $t->string('sha256', 64);
                $t->string('path', 255);
                $t->boolean('in_media')->default(true); // shown in the media list block
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
                $t->index(['site_id', 'created_at']);
            });
        }
        if (! Schema::hasTable('site_hosts')) {
            Schema::create('site_hosts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->string('host', 253);
                $t->string('host_key', 253)->nullable()->unique(); // set when checked: one site per host
                $t->string('state', 12)->default('pending'); // pending | verified
                $t->string('verify_token', 64);
                $t->string('share', 8)->default('private'); // private | tree: offered to the community tree
                $t->uuid('domain_credential_id')->nullable(); // the owned domain that proved the host, when one did
                $t->string('note', 200)->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampTz('verified_at')->nullable();
                $t->timestampsTz();
                $t->index('site_id');
                $t->index('host');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_hosts');
        Schema::dropIfExists('site_files');
        Schema::dropIfExists('site_pages');
        Schema::dropIfExists('sites');
    }
};
