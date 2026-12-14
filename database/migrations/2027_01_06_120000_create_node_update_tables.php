<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0650, lane node-update - update and roll back the node from a page. One switch for the daily
 * release check, off until the owner turns it on. One row per release check. One row per update or
 * rollback, with the steps the box reported. All three tables are small: a row is written by the
 * owner's action or by one daily check.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_update_settings')) {
            Schema::create('node_update_settings', function (Blueprint $t) {
                $t->string('id', 8)->primary();              // always "node"
                $t->boolean('daily_check')->default(false);
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('node_update_checks')) {
            Schema::create('node_update_checks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->unsignedBigInteger('seq')->default(0);     // the order of the checks; two can share a second
                $t->uuid('user_id')->nullable();               // null for the daily check
                $t->string('via', 8)->default('button');       // button|daily
                $t->boolean('ok')->default(false);
                $t->string('tag', 48)->nullable();
                $t->string('version', 48)->nullable();
                $t->string('name', 200)->nullable();
                $t->text('notes')->nullable();                 // the release notes, shown as plain text
                $t->text('migrations')->nullable();            // JSON list of database change names
                $t->text('irreversible')->nullable();          // JSON list of the ones that cannot be taken back
                $t->boolean('assets')->default(false);         // the release carries prebuilt interface files
                $t->string('url', 300)->nullable();
                $t->timestampTz('published_at')->nullable();
                $t->text('error')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->index(['seq']);
            });
        }

        if (! Schema::hasTable('node_update_runs')) {
            Schema::create('node_update_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->unsignedBigInteger('seq')->default(0);     // the order of the runs; two can share a second
                $t->string('box_run', 32)->nullable()->unique(); // the run id the box service gave
                $t->uuid('user_id');
                $t->string('kind', 10);                        // update|rollback
                $t->string('tag', 48)->nullable();
                $t->boolean('restore_data')->default(false);
                $t->string('status', 16)->default('starting'); // starting|running|done|failed|rolled_back
                $t->string('from_commit', 64)->nullable();
                $t->string('from_version', 48)->nullable();
                $t->string('to_commit', 64)->nullable();
                $t->string('to_version', 48)->nullable();
                $t->text('steps')->nullable();                 // JSON list of {name, status, started_at, ended_at, detail}
                $t->text('error')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['seq']);
                $t->index(['status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('node_update_runs');
        Schema::dropIfExists('node_update_checks');
        Schema::dropIfExists('node_update_settings');
    }
};
