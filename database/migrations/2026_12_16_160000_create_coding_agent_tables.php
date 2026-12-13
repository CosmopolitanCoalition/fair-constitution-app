<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0564 - the coding agent as an assistant brain. One settings row per node owner: the command,
 * the folders the agent may work in, and the limits. One row per run, so every run is recorded.
 * No key or password of the agent tool is stored: the tool uses the owner's own sign-in on the box.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('coding_agent_settings')) {
            Schema::create('coding_agent_settings', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->boolean('enabled')->default(false);
                $t->boolean('every_turn')->default(false);
                $t->string('command', 500)->nullable();
                $t->text('folders')->nullable(); // JSON list of folders the agent may work in
                $t->string('working_folder', 500)->nullable();
                $t->unsignedInteger('time_limit_seconds')->default(120);
                $t->unsignedInteger('output_limit_kb')->default(64);
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('coding_agent_runs')) {
            Schema::create('coding_agent_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->uuid('conversation_id')->nullable();
                $t->string('status', 12)->default('queued'); // queued|running|done|failed|timed_out|refused
                $t->string('reason', 40)->nullable();        // why a run was refused or failed
                $t->text('request');                          // what the owner asked
                $t->text('turn')->nullable();                 // JSON: the role, summary and recent messages sent with it
                $t->string('command', 500)->nullable();
                $t->string('working_folder', 500)->nullable();
                $t->text('output')->nullable();               // the answer, cut at the output limit
                $t->boolean('output_cut')->default(false);
                $t->integer('exit_code')->nullable();
                $t->unsignedInteger('rounds')->default(0);
                $t->text('tools_used')->nullable();           // JSON list of assistant tools it asked for
                $t->text('writes')->nullable();               // JSON list of writes it proposed outside its folder
                $t->unsignedInteger('seconds')->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('coding_agent_runs');
        Schema::dropIfExists('coding_agent_settings');
    }
};
