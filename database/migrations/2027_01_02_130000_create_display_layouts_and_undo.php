<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane layouts-undo (W-0734, W-0735): screen layouts per display, and the actions a person can undo.
 *
 * display_layouts       the layout one person keeps on one display: the tiles, the tile in focus,
 *                       the last screen size the display reported, and a short list of earlier layouts
 * display_undo_actions  one device, media or mode action, with the state it replaced and the words
 *                       that set that state back. An action that cannot be undone is kept too, so
 *                       "undo that" never reaches past it to an older action.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('display_layouts')) {
            Schema::create('display_layouts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                // The key of the display's own sign-in key, or "own" for the person's own devices.
                $t->string('display_key', 64);
                // single, split, vsplit, three, quad, six or eight.
                $t->string('layout', 16)->default('single');
                // A JSON list of tiles. Each tile is a kind, a label and a path or an address.
                $t->text('tiles');
                $t->unsignedSmallInteger('focus')->default(0);
                $t->unsignedInteger('viewport_w')->nullable();
                $t->unsignedInteger('viewport_h')->nullable();
                // A JSON list of earlier layouts, newest last. Its length is a setting.
                $t->text('history');
                $t->timestampTz('changed_at')->nullable();
                $t->timestampsTz();
                $t->unique(['user_id', 'display_key']);
                $t->index(['user_id', 'updated_at']);
            });
        }
        if (! Schema::hasTable('display_undo_actions')) {
            Schema::create('display_undo_actions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('display_key', 64);
                // device, media, mode or message.
                $t->string('kind', 16);
                // The words of the action, in lower case.
                $t->string('words', 200);
                // The state the action replaced, as JSON. Null when it was not read.
                $t->text('prior')->nullable();
                // The words that set the prior state back through the same command path. Null when none.
                $t->string('inverse', 200)->nullable();
                $t->boolean('reversible')->default(false);
                $t->timestampTz('done_at');
                $t->timestampTz('undone_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'display_key', 'done_at']);
                $t->index(['display_key', 'done_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('display_undo_actions');
        Schema::dropIfExists('display_layouts');
    }
};
