<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1037, the website gaps: sites of any size, and the move of a site to another box.
 *
 * site_import_items     one finished item of an import: its key, its part of the report and its line.
 *                       The import row keeps a short report only, so an import of thousands of items
 *                       writes one small row for each and never the whole report again.
 * site_published_pages  the blocks a visitor reads, one row for each page, for a site with more pages
 *                       than one copy holds (PublishedPages::INLINE). "version" is named by
 *                       sites.published, so a publish becomes public in one write. A small site has no row here.
 * site_moves            one packing of a site into a file ("out") or one unpacking of such a file
 *                       ("in"). "place" is the byte in the file where the next step goes on.
 *                       No key and no password is ever in the file or in this table.
 * import_runs.owner_*   the holder of the media folder a copy goes to, when it is not the person who
 *                       started it. Empty for every run before this date.
 *
 * New tables and nullable columns: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_import_items')) {
            Schema::create('site_import_items', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('import_id');
                $t->string('item_key', 24);
                $t->string('part', 12); // media | missed | item | event
                $t->unsignedInteger('position');
                $t->text('line'); // JSON
                $t->timestampTz('created_at')->nullable();
                $t->unique(['import_id', 'item_key']);
                $t->index(['import_id', 'part', 'position']);
            });
        }
        if (! Schema::hasTable('site_published_pages')) {
            Schema::create('site_published_pages', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->uuid('version');
                $t->string('slug', 40);
                $t->text('page'); // JSON: the page as in the published copy
                $t->timestampTz('created_at')->nullable();
                $t->unique(['site_id', 'version', 'slug']);
            });
        }
        if (! Schema::hasTable('site_moves')) {
            Schema::create('site_moves', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('direction', 4); // out | in
                $t->uuid('site_id')->nullable();
                $t->string('owner_type', 14);
                $t->uuid('owner_id');
                $t->string('title', 120)->nullable();
                $t->string('state', 12)->default('queued'); // uploading | queued | running | done | failed | removed
                $t->unsignedInteger('done_items')->default(0);
                $t->unsignedInteger('total_items')->default(0);
                $t->unsignedBigInteger('place')->default(0);
                $t->unsignedBigInteger('bytes')->default(0); // the size of the whole file
                $t->text('resume')->nullable(); // JSON: what the next step needs
                $t->text('report')->nullable(); // JSON: what came over and what did not
                $t->string('message', 300)->nullable();
                $t->uuid('created_by');
                $t->timestampsTz();
                $t->index(['created_by', 'created_at']);
                $t->index(['site_id', 'direction']);
                $t->index(['state', 'updated_at']);
            });
        }
        if (Schema::hasTable('import_runs') && ! Schema::hasColumn('import_runs', 'owner_kind')) {
            Schema::table('import_runs', function (Blueprint $t) {
                $t->string('owner_kind', 14)->nullable();
                $t->uuid('owner_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('import_runs') && Schema::hasColumn('import_runs', 'owner_kind')) {
            Schema::table('import_runs', fn (Blueprint $t) => $t->dropColumn(['owner_kind', 'owner_id']));
        }
        Schema::dropIfExists('site_moves');
        Schema::dropIfExists('site_published_pages');
        Schema::dropIfExists('site_import_items');
    }
};
