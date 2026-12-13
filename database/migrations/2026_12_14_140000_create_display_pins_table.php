<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * display_pins: one short PIN per person, used only to take over a shared household display.
 * Only the hash of the PIN is stored. The PIN never signs a person in anywhere else.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('display_pins')) {
            return;
        }
        Schema::create('display_pins', function (Blueprint $t) {
            $t->foreignUuid('user_id')->primary()->constrained()->cascadeOnDelete();
            $t->string('pin_hash', 255);
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('display_pins');
    }
};
