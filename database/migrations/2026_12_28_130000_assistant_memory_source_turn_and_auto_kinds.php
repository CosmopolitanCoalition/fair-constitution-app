<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane context-memory (W-0558).
 *
 * assistant_memories gets the turn each memory came from. The words are sealed with the person's own
 * vault key, like the memory text, so the database holds no readable turn.
 * assistant_memory_settings gets the kinds of memory the person lets the assistant keep without asking,
 * as a JSON list of kind names.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_memories') && ! Schema::hasColumn('assistant_memories', 'source_turn')) {
            Schema::table('assistant_memories', function (Blueprint $t) {
                $t->text('source_turn')->nullable();
                $t->text('source_turn_key')->nullable();
            });
        }
        if (Schema::hasTable('assistant_memory_settings') && ! Schema::hasColumn('assistant_memory_settings', 'auto_kinds')) {
            Schema::table('assistant_memory_settings', function (Blueprint $t) {
                $t->string('auto_kinds', 200)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('assistant_memories', 'source_turn')) {
            Schema::table('assistant_memories', function (Blueprint $t) {
                $t->dropColumn(['source_turn', 'source_turn_key']);
            });
        }
        if (Schema::hasColumn('assistant_memory_settings', 'auto_kinds')) {
            Schema::table('assistant_memory_settings', function (Blueprint $t) {
                $t->dropColumn('auto_kinds');
            });
        }
    }
};
