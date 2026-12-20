<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1077: a private call room names the household it belongs to.
 *
 * social_spaces.household_id: the household the owner named when the room was opened, or empty.
 * The transcript service of the room is the choice of that household
 * (App\Services\Transcripts\ServiceChoices::forRoom). A room with no household works as before.
 *
 * COST ON A LARGE BOX: one nullable column with no default. PostgreSQL changes the catalogue
 * only. No existing row is read or written. The step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_spaces') && ! Schema::hasColumn('social_spaces', 'household_id')) {
            Schema::table('social_spaces', function (Blueprint $t) {
                $t->uuid('household_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('social_spaces') && Schema::hasColumn('social_spaces', 'household_id')) {
            Schema::table('social_spaces', function (Blueprint $t) {
                $t->dropColumn('household_id');
            });
        }
    }
};
