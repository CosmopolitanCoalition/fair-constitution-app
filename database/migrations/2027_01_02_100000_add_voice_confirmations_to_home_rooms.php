<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-sounds (W-0731): how a room confirms a spoken request.
 *
 * speak_confirmations  true: a sentence is said after an action as well as the sound, for a person
 *                      who cannot hear the difference between the tones.
 * confirm_sounds       false: no confirmation sound plays in this room; sentences are said instead.
 *
 * A person sets the same two choices for themselves (node_choices, key "voice"). The room and the
 * person are read together: either one turns sentences on, either one turns sounds off.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('home_rooms')) {
            return;
        }
        Schema::table('home_rooms', function (Blueprint $t) {
            if (! Schema::hasColumn('home_rooms', 'speak_confirmations')) {
                $t->boolean('speak_confirmations')->default(false);
            }
            if (! Schema::hasColumn('home_rooms', 'confirm_sounds')) {
                $t->boolean('confirm_sounds')->default(true);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('home_rooms')) {
            return;
        }
        Schema::table('home_rooms', function (Blueprint $t) {
            $t->dropColumn(['speak_confirmations', 'confirm_sounds']);
        });
    }
};
