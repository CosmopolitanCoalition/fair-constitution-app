<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * First start, "Your places": the places a person names (home, work, a second home).
 *
 * One row per place. The person types the label. A fixed place keeps the id of the smallest
 * jurisdiction that holds it. Coordinates are never stored here: the point is resolved to a place
 * and then dropped. A place "on the move" (a car or travel box) has no jurisdiction.
 * is_home marks the place whose residency claim the person filed. position keeps the order the
 * person gave. Written only by App\Services\FirstStart\PersonPlaces.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('person_places')) {
            return;
        }
        Schema::create('person_places', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->string('label', 60);
            // current | address | coords | place | move
            $t->string('mode', 16);
            $t->uuid('jurisdiction_id')->nullable();
            $t->boolean('is_home')->default(false);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestampsTz();
            $t->index(['user_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_places');
    }
};
