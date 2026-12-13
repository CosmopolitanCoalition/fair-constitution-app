<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row for each tool call or store read the assistant permission check refused.
 * The row holds the tool, the store and the reason. It holds no words the person said.
 * A guest on a shared display has no account, so the person is empty and the household is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_refusals')) {
            return;
        }
        Schema::create('assistant_refusals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->uuid('household_id')->nullable();
            $t->string('tool', 64)->nullable();
            $t->string('store', 64)->nullable();
            $t->string('reason', 64);
            $t->string('surface', 24)->default('assistant');
            $t->timestampTz('created_at');
            $t->index(['user_id', 'created_at']);
            $t->index(['household_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_refusals');
    }
};
