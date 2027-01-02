<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two players take turns in one live workout (operator, 2027-01-02).
 *
 * workout_sessions.partner_name  the name of the guest who takes turns, or null for one player.
 * workout_sessions.live_turn     0 when the owner does the set now, 1 when the guest does it.
 * workout_sessions.partner_sets  the sets of the guest, as JSON. They are not sets of the owner.
 *
 * Existing rows need no work: a session with no name is a workout of one player, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workout_sessions') || Schema::hasColumn('workout_sessions', 'partner_name')) {
            return;
        }
        Schema::table('workout_sessions', function (Blueprint $t) {
            $t->string('partner_name', 40)->nullable();
            $t->unsignedTinyInteger('live_turn')->default(0);
            $t->text('partner_sets')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('workout_sessions') && Schema::hasColumn('workout_sessions', 'partner_name')) {
            Schema::table('workout_sessions', function (Blueprint $t) {
                $t->dropColumn(['partner_name', 'live_turn', 'partner_sets']);
            });
        }
    }
};
