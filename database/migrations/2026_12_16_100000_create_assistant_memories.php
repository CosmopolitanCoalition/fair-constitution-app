<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assistant's memory of its owner (W-0517, W-0531).
 *
 * One row is one fact about one person. The text is sealed with the person's own vault key, so the
 * database holds no readable memory. A second table holds the person's on/off switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assistant_memories')) {
            Schema::create('assistant_memories', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                // The vault owner whose key seals the text. Today this is always the person.
                $t->string('owner_type', 16)->default('user');
                $t->uuid('owner_id');
                $t->string('kind', 16)->default('fact'); // preference|person|place|routine|fact
                $t->string('source', 16)->default('owner'); // owner (the person said it) | assistant (the assistant proposed it)
                $t->string('status', 16)->default('kept'); // proposed (waits for the person) | kept
                $t->boolean('pinned')->default(false);
                $t->unsignedSmallInteger('confidence')->default(100); // 0 to 100
                $t->text('ciphertext');
                $t->text('wrapped_key');
                $t->unsignedInteger('used_count')->default(0);
                $t->timestampTz('last_used_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'status'], 'assistant_memories_user_status_idx');
            });
        }
        if (! Schema::hasTable('assistant_memory_settings')) {
            Schema::create('assistant_memory_settings', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->boolean('enabled')->default(true);
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_memory_settings');
        Schema::dropIfExists('assistant_memories');
    }
};
