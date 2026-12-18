<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-quality: how the assistant's speech sounds in a room.
 *
 * speech_speed   slower, normal, quicker or quick; null keeps the box's own speed.
 * speech_volume  the speech volume in percent (50 to 150), separate from the volume of music; null keeps 100.
 *
 * A person sets the same two for themselves (node_choices, key "voice"); the person's choice wins.
 * App\Services\Assistant\Voice\SpeechStyle reads them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('home_rooms')) {
            return;
        }
        Schema::table('home_rooms', function (Blueprint $t) {
            if (! Schema::hasColumn('home_rooms', 'speech_speed')) {
                $t->string('speech_speed', 16)->nullable();
            }
            if (! Schema::hasColumn('home_rooms', 'speech_volume')) {
                $t->smallInteger('speech_volume')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('home_rooms')) {
            return;
        }
        Schema::table('home_rooms', function (Blueprint $t) {
            $t->dropColumn(['speech_speed', 'speech_volume']);
        });
    }
};
