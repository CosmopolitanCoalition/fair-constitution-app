<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0543: what the stream server reported about each place of a broadcast: waiting, accepted or
 * refused, in the order of the places. It holds no address and no key. Existing rows stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_broadcasts', function (Blueprint $t) {
            $t->json('place_states')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_broadcasts', function (Blueprint $t) {
            $t->dropColumn('place_states');
        });
    }
};
