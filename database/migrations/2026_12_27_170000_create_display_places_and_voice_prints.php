<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People at one screen (W-0538).
 *
 * display_places: the page and the open tab group one person had on one display. It comes back when
 * that person takes the display again. One row per person and display.
 * voice_prints: the voice print a person chose to enrol, sealed with that person's own owner key.
 * One row per person. The person deletes it at any time. It never leaves this node.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('display_places')) {
            Schema::create('display_places', function (Blueprint $t) {
                $t->uuid('user_id');
                // The same display name the tab groups use: "key:<device key>", "kiosk" or "own".
                $t->string('display_key', 64);
                // A path on this node, never a link to another site.
                $t->string('path', 320);
                $t->uuid('group_id')->nullable();
                $t->timestampTz('updated_at')->nullable();
                $t->primary(['user_id', 'display_key']);
            });
        }
        if (! Schema::hasTable('voice_prints')) {
            Schema::create('voice_prints', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->unique()->constrained()->cascadeOnDelete();
                // The owner of the seal. Always the person: owner_type "user", owner_id the person's id.
                $t->string('owner_type', 16)->default('user');
                $t->uuid('owner_id');
                $t->text('ciphertext');
                $t->text('wrapped_key');
                $t->unsignedSmallInteger('dims');
                $t->unsignedSmallInteger('samples');
                // The name of the model on the room box that made the print. Prints of two models never compare.
                $t->string('model', 60)->default('');
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_prints');
        Schema::dropIfExists('display_places');
    }
};
