<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The player position follows the person (W-0594).
 *
 * play_positions holds one row for each person and each film or sound file that person played
 * from their media folder: how far they got, how long the item is, and whether they finished it.
 * A row belongs to one person. Only that person's own signed-in sessions read it. It holds the
 * path, the name and numbers, and nothing else. The service keeps a bounded number of rows for
 * each person.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('play_positions')) {
            return;
        }
        Schema::create('play_positions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            // The sha256 of the path, so one person has one row for one item.
            $t->char('item_hash', 64);
            // video or audio.
            $t->string('kind', 8);
            // The path inside the person's media folder, and the name the player showed.
            $t->string('path', 1000);
            $t->string('name', 255);
            $t->unsignedInteger('position_seconds')->default(0);
            // Null until the player knows the length.
            $t->unsignedInteger('length_seconds')->nullable();
            $t->boolean('finished')->default(false);
            $t->timestampsTz();
            $t->unique(['user_id', 'item_hash'], 'play_positions_person_item_uq');
            $t->index(['user_id', 'finished', 'updated_at'], 'play_positions_person_recent_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('play_positions');
    }
};
