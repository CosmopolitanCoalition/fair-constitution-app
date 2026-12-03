<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Saved assistant conversations (typed and spoken) and the questions the assistant asks the owner. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('title', 120);
            $t->string('channel', 12)->default('chat'); // chat|voice
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['user_id', 'updated_at']);
        });

        Schema::create('assistant_messages', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('conversation_id')->constrained('assistant_conversations')->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 12); // user|assistant
            $t->text('body');
            $t->string('mode', 12)->nullable();
            $t->string('tool', 40)->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['conversation_id', 'created_at']);
        });

        Schema::create('assistant_questions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('question', 400);
            $t->jsonb('options')->nullable();
            $t->string('status', 12)->default('open'); // open|answered|deferred
            $t->text('answer')->nullable();
            $t->timestampTz('answered_at')->nullable();
            $t->timestampsTz();
            $t->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_questions');
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
    }
};
