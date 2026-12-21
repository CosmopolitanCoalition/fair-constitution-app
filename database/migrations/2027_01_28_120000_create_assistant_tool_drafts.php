<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0525 - drafted assistant tools. A drafted tool is a name, a sentence and a few phrases
 * that start one routine of its owner. It is inactive until its owner approves the request to
 * publish it. status is draft, published or withdrawn. approval_id is the request that waits.
 * A new table. No existing row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_tool_drafts')) {
            return;
        }
        Schema::create('assistant_tool_drafts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->uuid('routine_id'); // the routine of the same owner that the tool starts
            $t->string('name', 60);
            $t->string('does', 200);
            $t->text('phrases'); // JSON list of spoken phrases, lower case, no punctuation
            $t->string('status', 12)->default('draft'); // draft | published | withdrawn
            $t->string('drafted_by', 12)->default('person'); // person | automation
            $t->uuid('approval_id')->nullable(); // the publish request that waits for the owner
            $t->timestampTz('published_at')->nullable();
            $t->timestampsTz();
            $t->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_tool_drafts');
    }
};
