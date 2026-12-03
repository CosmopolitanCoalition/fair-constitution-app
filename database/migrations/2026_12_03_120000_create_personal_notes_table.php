<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Personal notes in sections (note, backlog, idea, scratch, decision). Each row belongs to one user. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_notes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('section', 16)->default('note'); // note|backlog|idea|scratch|decision
            $t->string('title', 200)->nullable();
            $t->text('body');
            $t->boolean('pinned')->default(false);
            $t->string('status', 12)->default('active'); // active|done|archived
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['user_id', 'section', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_notes');
    }
};
