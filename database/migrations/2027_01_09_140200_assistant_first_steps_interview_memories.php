<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow S1.5, person step P3 (W-0776): the memories the interview wrote.
 *
 *   assistant_first_steps.interview_memories   a JSON list of assistant_memories ids that the last
 *                                              save of the step kept. A later save of the step
 *                                              deletes them first, so a changed answer replaces
 *                                              the old memory (App\Services\Assistant\GetToKnow).
 *
 * The table is small: one row per person. The change is guarded, so a second run and a fixture
 * without the table do nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_first_steps') && ! Schema::hasColumn('assistant_first_steps', 'interview_memories')) {
            Schema::table('assistant_first_steps', function (Blueprint $t) {
                $t->text('interview_memories')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('assistant_first_steps') && Schema::hasColumn('assistant_first_steps', 'interview_memories')) {
            Schema::table('assistant_first_steps', function (Blueprint $t) {
                $t->dropColumn('interview_memories');
            });
        }
    }
};
