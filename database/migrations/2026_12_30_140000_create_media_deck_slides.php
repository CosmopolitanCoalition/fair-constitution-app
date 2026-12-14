<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane deck-factory (W-0646). The slides of a pitch deck.
 *
 * A deck is one item of a content project: a row of media_project_items with the kind "deck".
 * The item holds the name of the deck and, in its facts, the concept it was built from. This
 * table holds the slides of the deck in their order. A slide may point to a picture in the
 * owner's media folder by a path relative to that folder. No table holds the picture itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_deck_slides')) {
            return;
        }
        Schema::create('media_deck_slides', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // The deck: the id of its row in media_project_items.
            $t->uuid('deck_id');
            // The place of the slide in the deck, from 1.
            $t->integer('position');
            // title|statement|two_columns|picture_text|numbers|ask
            $t->string('layout', 16);
            $t->string('heading', 200)->default('');
            $t->text('body')->nullable();
            // The picture, relative to the owner's media folder. Never an absolute path.
            $t->string('picture_path', 1000)->nullable();
            $t->text('notes')->nullable();
            $t->timestampsTz();
            $t->index(['deck_id', 'position'], 'media_deck_slides_deck_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_deck_slides');
    }
};
