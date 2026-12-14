<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0553, W-0564 - the owner's change lab. One switch for the node, off until the owner turns it on.
 * One row per proposed change: its words, the diff as text, the hash of the diff, the files, the
 * checks and their real output, and what became of it. One row per step, beside the audit log.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('change_lab_settings')) {
            Schema::create('change_lab_settings', function (Blueprint $t) {
                $t->string('id', 8)->primary();              // always "node": the lab is one switch for the node
                $t->boolean('enabled')->default(false);
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('change_lab_proposals')) {
            Schema::create('change_lab_proposals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('source', 12)->default('owner');   // owner|agent
                $t->uuid('agent_run_id')->nullable();          // the coding agent run that made it
                $t->string('status', 16)->default('staging'); // staging|staged|refused|failed|rejected|approved|applying|applied|apply_failed|rolling_back|rolled_back
                $t->string('summary', 300);
                $t->longText('diff')->nullable();
                $t->string('diff_hash', 64)->nullable();
                $t->text('files')->nullable();                 // JSON list of repository paths
                $t->text('tests')->nullable();                 // JSON list of the test files it names
                $t->text('checks')->nullable();                // JSON list of {name, ok, output}
                $t->text('refusal')->nullable();
                $t->string('base_commit', 64)->nullable();
                $t->text('db_marker')->nullable();             // JSON: the database backup step, when the change holds a migration
                $t->string('rollback_command', 300)->nullable();
                $t->text('result')->nullable();
                $t->uuid('approved_by')->nullable();
                $t->timestampTz('approved_at')->nullable();
                $t->timestampTz('applied_at')->nullable();
                $t->timestampTz('rolled_back_at')->nullable();
                $t->timestampsTz();
                $t->index(['status', 'applied_at']);
                $t->index(['created_at']);
            });
        }

        if (! Schema::hasTable('change_lab_steps')) {
            Schema::create('change_lab_steps', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('proposal_id')->nullable();
                $t->uuid('user_id')->nullable();
                $t->string('step', 24);
                $t->boolean('ok')->default(true);
                $t->text('detail')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->index(['proposal_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('change_lab_steps');
        Schema::dropIfExists('change_lab_proposals');
        Schema::dropIfExists('change_lab_settings');
    }
};
