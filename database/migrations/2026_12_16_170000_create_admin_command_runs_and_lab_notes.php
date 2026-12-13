<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two small tables for the node owner.
 * admin_command_runs: every maintenance action the owner asked for, with who asked, what was run and the result.
 * assistant_lab_notes: ideas and faults the owner writes down for a developer. Nothing reads them to change code or prompts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_command_runs')) {
            Schema::create('admin_command_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
                $t->string('action', 40);
                $t->text('args')->nullable();
                $t->boolean('changes')->default(false);
                $t->string('preview', 300);
                $t->string('via', 8)->default('page'); // page|chat
                $t->string('status', 10)->default('waiting'); // waiting|running|done|failed|rejected|expired
                $t->uuid('approval_id')->nullable();
                $t->text('output')->nullable();
                $t->timestampTz('expires_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
                $t->index('approval_id');
            });
        }

        if (! Schema::hasTable('assistant_lab_notes')) {
            Schema::create('assistant_lab_notes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
                $t->string('kind', 8)->default('idea'); // idea|fault
                $t->text('body');
                $t->uuid('turn_id')->nullable();
                $t->text('turn_text')->nullable();
                $t->string('status', 8)->default('open'); // open|sent|done|dropped
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_lab_notes');
        Schema::dropIfExists('admin_command_runs');
    }
};
