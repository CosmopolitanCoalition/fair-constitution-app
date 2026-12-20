<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0545: the personal room of a person.
 *
 * social_spaces.is_personal: true on the one private room that is the person's own personal room
 * (App\Services\Social\PersonalRooms). The words "start my personal room" and the page
 * /civic/rooms/mine open that room. Empty on every other room.
 *
 * COST ON A LARGE BOX: one nullable column with no default. PostgreSQL changes the catalogue
 * only. No existing row is read or written. The rooms a person owns are read through the
 * existing index on owner_user_id, so no new index is made. The step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_spaces') && ! Schema::hasColumn('social_spaces', 'is_personal')) {
            Schema::table('social_spaces', function (Blueprint $t) {
                $t->boolean('is_personal')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('social_spaces') && Schema::hasColumn('social_spaces', 'is_personal')) {
            Schema::table('social_spaces', function (Blueprint $t) {
                $t->dropColumn('is_personal');
            });
        }
    }
};
