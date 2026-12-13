<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The locked area of a person (W-0607).
 *
 * locked_areas: one row names one thing a person locked, by kind and id. The thing is a container
 * (a folder, a library, a project) or one single note. The row holds no title and no content.
 * locked_area_pins: the PIN a person chose for the second unlock, kept as a strong hash, with the
 * count of wrong tries and the time until which the PIN is refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('locked_areas')) {
            Schema::create('locked_areas', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->string('kind', 24);
                $t->uuid('item_id');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['user_id', 'kind', 'item_id']);
                // A reader asks "is this item locked" by kind and id.
                $t->index(['kind', 'item_id']);
            });
        }
        if (! Schema::hasTable('locked_area_pins')) {
            Schema::create('locked_area_pins', function (Blueprint $t) {
                $t->foreignUuid('user_id')->primary()->constrained()->cascadeOnDelete();
                $t->string('pin_hash');
                $t->unsignedSmallInteger('failed')->default(0);
                $t->timestampTz('blocked_until')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('locked_area_pins');
        Schema::dropIfExists('locked_areas');
    }
};
