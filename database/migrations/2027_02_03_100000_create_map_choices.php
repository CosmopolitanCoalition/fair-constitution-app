<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1116: how a person, an organization or this node shows on the map. One row for each of them,
 * made at the first choice. Somebody with no row is hidden, unless one of the older on and off rows
 * (atlas_people_optins, atlas_listed_points) says otherwise. Those rows keep their meaning and none
 * of them is changed here.
 *
 * The table holds no position. A closer level is kept as a square of a fixed world grid: the size in
 * whole kilometres, the row and the column. The four edges are those of the chosen shape. The home place is not kept either: residence_mark is a
 * keyed hash that says only whether the home is still the one the choice was made for.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('map_choices')) {
            return;
        }
        Schema::create('map_choices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('subject_type', 16); // person|organization|node
            $t->string('subject_id', 64); // the id of the person or organization; 'self' for this node
            $t->uuid('user_id')->nullable(); // the person of a person row
            $t->string('level', 16)->default('hidden'); // hidden|counted|area|square
            $t->uuid('place_id')->nullable();
            $t->unsignedSmallInteger('square_km')->nullable();
            $t->unsignedInteger('square_row')->nullable();
            $t->unsignedInteger('square_col')->nullable();
            // The edges of the chosen shape (the place or the square), so a map reads only what is in view.
            foreach (['south', 'west', 'north', 'east'] as $edge) {
                $t->double($edge)->nullable();
            }
            $t->string('residence_mark', 64)->nullable();
            $t->string('audience', 16)->nullable(); // household|organization|circle|signed_in|linked|public
            $t->uuid('audience_ref')->nullable();
            $t->json('fields')->nullable(); // the list of the things that show
            $t->string('note', 160)->nullable();
            $t->timestampTz('review_at')->nullable();
            $t->timestampTz('held_at')->nullable(); // hidden after a move until the owner chooses again
            $t->unsignedInteger('revision')->default(1); // grows with each change
            $t->uuid('chosen_by')->nullable();
            $t->timestampsTz();
            $t->unique(['subject_type', 'subject_id']);
            $t->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('map_choices');
    }
};
