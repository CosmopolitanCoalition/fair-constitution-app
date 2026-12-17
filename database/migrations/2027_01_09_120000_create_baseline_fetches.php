<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0794 (lane mapserve) - one row for each fetch of the map baseline files from a linked node,
 * and the load that follows it. The byte cursor of the file in progress is kept here, so a stop
 * costs one page. The files themselves sit in the baseline folder (config cga.baseline.dir).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('baseline_fetches')) {
            return;
        }
        Schema::create('baseline_fetches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id')->nullable();          // the node the files come from
            $t->string('node_name', 160)->nullable();
            $t->uuid('requested_by')->nullable();       // null when the operator started it from the command line
            // listed | fetching | fetched | loading | loaded | failed
            $t->string('state', 12)->default('listed');
            $t->string('manifest_sha256', 64)->nullable();
            $t->string('commit', 40)->nullable();
            $t->integer('files_total')->default(0);
            $t->integer('files_done')->default(0);
            $t->bigInteger('bytes_total')->default(0);
            $t->bigInteger('bytes_done')->default(0);
            $t->string('current_file', 80)->nullable();
            $t->bigInteger('cursor_bytes')->default(0);
            $t->text('retried')->nullable();            // JSON list of the files fetched a second time
            $t->string('error', 60)->nullable();
            $t->string('error_file', 80)->nullable();
            $t->text('link_first')->nullable();         // JSON list of {server_id, url} this box must link to first
            $t->bigInteger('rate_bytes_from')->default(0);
            $t->timestampTz('rate_started_at')->nullable();
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('fetched_at')->nullable();
            $t->timestampTz('load_claimed_at')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            $t->index(['state', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('baseline_fetches');
    }
};
