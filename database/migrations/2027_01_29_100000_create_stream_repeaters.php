<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0544: the repeater. The owner of this box lets another box send one stream here, and
 * this box sends it on to several services. The permission is one row that can be withdrawn.
 *
 * "given" is a permission this box gave. "held" is a permission another box gave to this box.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stream_repeaters', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('direction', 6); // given | held
            $t->uuid('peer_server_id');
            $t->string('peer_name', 160);
            $t->unsignedSmallInteger('max_places');
            $t->unsignedSmallInteger('max_streams');
            $t->foreignUuid('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('status', 10)->default('active'); // active | withdrawn
            $t->timestampTz('told_at')->nullable(); // given only: when the other box took the news
            $t->timestampTz('withdrawn_at')->nullable();
            $t->timestampsTz();
            $t->unique(['direction', 'peer_server_id']);
        });
        Schema::create('stream_repeater_choices', function (Blueprint $t) {
            $t->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->foreignUuid('repeater_id')->constrained('stream_repeaters')->cascadeOnDelete();
            $t->timestampsTz();
        });
        Schema::table('room_broadcasts', function (Blueprint $t) {
            // On the box that sends: the repeater the stream goes through.
            $t->uuid('repeater_id')->nullable();
            $t->string('repeater_name', 160)->nullable();
            // On the repeater: the box the stream comes from, its own id of the broadcast, and until when it stands without news.
            $t->uuid('origin_server_id')->nullable();
            $t->string('origin_name', 160)->nullable();
            $t->uuid('origin_broadcast_id')->nullable();
            $t->timestampTz('lease_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_broadcasts', fn (Blueprint $t) => $t->dropColumn(['repeater_id', 'repeater_name', 'origin_server_id', 'origin_name', 'origin_broadcast_id', 'lease_until']));
        Schema::dropIfExists('stream_repeater_choices');
        Schema::dropIfExists('stream_repeaters');
    }
};
