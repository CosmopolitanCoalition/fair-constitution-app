<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-join: the default mode of a room.
 *
 * home_rooms.default_mode  the mode every screen of the room goes back to after the idle time,
 *                          unless the screen set a default of its own (display_modes.default_mode).
 *                          Null means Home.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('home_rooms') || Schema::hasColumn('home_rooms', 'default_mode')) {
            return;
        }
        Schema::table('home_rooms', function (Blueprint $t) {
            $t->string('default_mode', 40)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('home_rooms') || ! Schema::hasColumn('home_rooms', 'default_mode')) {
            return;
        }
        Schema::table('home_rooms', function (Blueprint $t) {
            $t->dropColumn('default_mode');
        });
    }
};
