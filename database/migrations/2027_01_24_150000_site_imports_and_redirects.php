<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1034: bring a WordPress site into a node site.
 *
 * site_imports    one import of an export file into one site. The importer commits after each
 *                 item and keeps the items it finished in "report", so a stopped import goes on
 *                 from the next item. "kind" is wordpress (W-1034) or lifterlms (W-1047). For a
 *                 course import site_id is null and owner_type/owner_id name who imports.
 * site_redirects  an old address of a site and where it goes now. A redirect is "live" only after
 *                 the owner publishes the site, and a visitor reads it only while the site is
 *                 published. to_path is "page:<name>" for a page of the site, "file:<id>" for a
 *                 picture of the site, or a full https address.
 *
 * New tables only. No work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_imports')) {
            Schema::create('site_imports', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('kind', 12); // wordpress | lifterlms
                $t->uuid('site_id')->nullable();
                $t->string('owner_type', 14);
                $t->uuid('owner_id');
                $t->string('source_name', 180);
                $t->string('source_sha256', 64)->nullable();
                $t->string('state', 12)->default('uploading'); // uploading | queued | running | done | failed
                $t->unsignedInteger('done_items')->default(0);
                $t->unsignedInteger('total_items')->default(0);
                $t->text('report')->nullable(); // JSON
                $t->string('message', 300)->nullable();
                $t->uuid('created_by');
                $t->timestampsTz();
                $t->index(['created_by', 'created_at']);
                $t->index(['site_id', 'kind']);
            });
        }
        if (! Schema::hasTable('site_redirects')) {
            Schema::create('site_redirects', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->string('from_path', 255);
                $t->string('to_path', 255);
                $t->uuid('import_id')->nullable();
                $t->boolean('live')->default(false); // set when the owner publishes the site
                $t->timestampsTz();
                $t->unique(['site_id', 'from_path']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_redirects');
        Schema::dropIfExists('site_imports');
    }
};
