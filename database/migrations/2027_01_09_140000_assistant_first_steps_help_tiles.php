<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow S1.5, person step P3 (W-0776): the seven help tiles of a person are the step state.
 *
 *   assistant_first_steps.help_tiles   the tiles the person picked, a JSON list of tile ids
 *                                      (App\Services\Assistant\GetToKnow::TILES). They order the
 *                                      P7 connection cards.
 *
 * The table is small: one row per person. The change is guarded, so a second run and a fixture
 * without the table do nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_first_steps') && ! Schema::hasColumn('assistant_first_steps', 'help_tiles')) {
            Schema::table('assistant_first_steps', function (Blueprint $t) {
                $t->text('help_tiles')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('assistant_first_steps') && Schema::hasColumn('assistant_first_steps', 'help_tiles')) {
            Schema::table('assistant_first_steps', function (Blueprint $t) {
                $t->dropColumn('help_tiles');
            });
        }
    }
};
