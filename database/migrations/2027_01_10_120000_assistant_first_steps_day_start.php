<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow S1.5, person step P3 (W-0776, W-0781): the start of the person's day.
 *
 *   assistant_first_steps.day_start   'HH:MM', the answer to 'When does your day start?', or null
 *                                     when the person skipped it. Step S7.5 reads it through
 *                                     App\Services\Assistant\GetToKnow::dayStart for the time of
 *                                     the morning brief.
 *
 * The table is small: one row per person. The change is guarded, so a second run and a fixture
 * without the table do nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_first_steps') && ! Schema::hasColumn('assistant_first_steps', 'day_start')) {
            Schema::table('assistant_first_steps', function (Blueprint $t) {
                $t->string('day_start', 5)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('assistant_first_steps') && Schema::hasColumn('assistant_first_steps', 'day_start')) {
            Schema::table('assistant_first_steps', function (Blueprint $t) {
                $t->dropColumn('day_start');
            });
        }
    }
};
