<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane assistant-modes (W-0733).
 *
 * assistant_modes  a mode that a person or a household made or changed. The modes that ship with
 *                  the node (Home, Network, Dictation, Developer, Comms, Media, Studio) are data in
 *                  app/Services/Assistant/Modes/default_modes.json. A row here with the same key
 *                  replaces the shipped mode for its owner. A row with a new key adds a mode.
 * display_modes    the mode one display is in now, the default it goes back to after the idle
 *                  time, and when it was last used. One row per display.
 *
 * No row holds words a person said.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assistant_modes')) {
            Schema::create('assistant_modes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // person or household.
                $t->string('owner_kind', 12);
                $t->uuid('owner_id');
                $t->string('mode_key', 40);
                $t->string('name', 60);
                // The screen layout: the page that opens and the tabs beside it, as JSON.
                $t->text('layout');
                // Words and phrases the speech recognition hears first, as a JSON list.
                $t->text('primed');
                // The assistant toolkits that are tried first, as a JSON list.
                $t->text('toolkits');
                // In a dictation mode speech is typed into the focused field.
                $t->boolean('dictation')->default(false);
                // The words that end a dictation, as a JSON list. Empty outside a dictation mode.
                $t->text('end_words')->nullable();
                $t->uuid('updated_by')->nullable();
                $t->timestampsTz();
                $t->unique(['owner_kind', 'owner_id', 'mode_key']);
            });
        }
        if (! Schema::hasTable('display_modes')) {
            Schema::create('display_modes', function (Blueprint $t) {
                // The name of the display: "key:" and the id of its device key, or "own:" and a person id.
                $t->string('display_key', 80)->primary();
                $t->string('mode_key', 40);
                // The mode the display goes back to after the idle time. Null means Home.
                $t->string('default_mode', 40)->nullable();
                // The mode before a dictation started. Ending the dictation goes back to it.
                $t->string('before_mode', 40)->nullable();
                // A new id for every change, so a screen applies each change once.
                $t->uuid('change_id');
                // person, voice, key, touch, idle or alert: what made the last change.
                $t->string('changed_by', 12)->default('person');
                $t->uuid('set_by')->nullable();
                $t->timestampTz('used_at')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('display_modes');
        Schema::dropIfExists('assistant_modes');
    }
};
