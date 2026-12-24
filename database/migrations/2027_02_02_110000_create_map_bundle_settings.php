<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0779, W-0793 - what the owner chose about the map data and communities files of this box: the
 * address they come from, whether other boxes may download them here, and whether this box gets
 * missing files by itself. One row. A null value means "not chosen": the settings file or the
 * choice made in the installer answers.
 *
 * A new empty table, and one nullable column on the small table of runs. No existing row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('map_bundle_settings')) {
            Schema::create('map_bundle_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('bundle_url', 300)->nullable();
                $t->string('manifest_sha256', 64)->nullable();
                $t->boolean('share_public')->default(false);
                $t->boolean('auto_fetch')->nullable();       // null: the choice of the installer (config cga.baseline.map_data)
                $t->boolean('keep_files')->default(false);   // a box whose map came another way also keeps the files
                $t->timestampTz('auto_since')->nullable();   // when a person last asked for the files or switched auto_fetch on
                $t->text('sources')->nullable();             // JSON: the sources that failed, with the time of the next try
                $t->string('look_result', 20)->nullable();   // how the last search for a source ended; null: it started a run
                $t->timestampTz('look_at')->nullable();
                // The check that comes before the files are offered: null | queued | running | done | failed
                $t->string('publish_state', 10)->nullable();
                $t->uuid('publish_token')->nullable();
                $t->integer('publish_done')->default(0);
                $t->integer('publish_total')->default(0);
                $t->string('publish_error', 20)->nullable();
                $t->string('publish_file', 80)->nullable();
                $t->timestampTz('publish_at')->nullable();
                $t->timestampsTz();
            });
        }
        if (Schema::hasTable('baseline_fetches') && ! Schema::hasColumn('baseline_fetches', 'files_only')) {
            Schema::table('baseline_fetches', function (Blueprint $t) {
                $t->boolean('files_only')->nullable();       // true: the run brings the files and loads nothing
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('map_bundle_settings');
        if (Schema::hasTable('baseline_fetches') && Schema::hasColumn('baseline_fetches', 'files_only')) {
            Schema::table('baseline_fetches', function (Blueprint $t) {
                $t->dropColumn('files_only');
            });
        }
    }
};
