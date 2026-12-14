<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane import-tools (W-0665). The import commands that run on the box.
 *
 * import_runs holds one row for each run of an import command: the person, the kind, the local
 * source, whether it was a dry run, the counts and how it ended. The import page reads it.
 *
 * import_items holds one row for each item that was brought in: the person, the kind and a source
 * key (a hash of the item's path and content). A second run finds the key and writes nothing new.
 * It holds no content.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('import_runs')) {
            Schema::create('import_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('kind', 16);                       // notes|contacts|calendar|tasks|media|chat|routines
                $t->string('source', 1000);                   // the local folder or file on this box
                $t->boolean('dry_run')->default(false);
                $t->string('state', 12)->default('running');  // running|stopped|done|failed
                $t->unsignedInteger('files_seen')->default(0);
                $t->unsignedInteger('written')->default(0);
                $t->unsignedInteger('skipped')->default(0);   // already brought in before
                $t->unsignedInteger('refused')->default(0);   // could not be read or saved
                $t->string('message', 500)->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
                $t->index(['created_at']);
            });
        }
        if (! Schema::hasTable('import_items')) {
            Schema::create('import_items', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('kind', 16);
                $t->char('source_key', 64);                   // SHA-256 of the item's path and content
                $t->uuid('item_id')->nullable();              // the row that was written, when it has an id
                $t->string('item_ref', 1000)->nullable();     // the file that was written, relative to the media folder
                $t->uuid('run_id')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->unique(['user_id', 'kind', 'source_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('import_items');
        Schema::dropIfExists('import_runs');
    }
};
