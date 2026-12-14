<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane brain-voices (W-0732, W-0744).
 *
 * assistant_brain_voices    one row for each brain of a person that the person changed: the voice
 *                           it speaks with, a spoken name, whether the person marks it as paid, and
 *                           for the local model the keep-loaded time and the unload time its server reported.
 * assistant_brain_switches  the brain a conversation was switched to, the brain before it, and the
 *                           short brief a carry switch passed on. One row for each conversation. It is
 *                           deleted with the conversation.
 * assistant_voice_boxes     the voices installed on each voice display of a person, and when the
 *                           display last reported. One row for each voice key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assistant_brain_voices')) {
            Schema::create('assistant_brain_voices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id')->index();
                $t->string('brain', 80);              // rules | local | own | node | subkey:<id>
                $t->string('voice', 120)->nullable();  // a voice name the display box reported
                $t->string('spoken_name', 60)->nullable();
                $t->boolean('paid')->default(false);
                $t->integer('keep_seconds')->nullable();          // the person's own keep-loaded time
                $t->integer('server_unload_seconds')->nullable(); // learned from the local server
                $t->timestampsTz();
                $t->unique(['user_id', 'brain']);
            });
        }

        if (! Schema::hasTable('assistant_brain_switches')) {
            Schema::create('assistant_brain_switches', function (Blueprint $t) {
                $t->uuid('id')->primary();
                if (Schema::hasTable('assistant_conversations')) {
                    $t->foreignUuid('conversation_id')->unique()->constrained('assistant_conversations')->cascadeOnDelete();
                } else {
                    $t->uuid('conversation_id')->unique();
                }
                $t->uuid('user_id')->index();
                $t->string('brain', 80);
                $t->string('previous', 80)->nullable();
                $t->text('brief')->nullable();
                $t->string('brief_from', 80)->nullable();
                $t->bigInteger('since_seq')->default(0); // turns with a higher place came after the switch
                $t->timestampTz('switched_at')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('assistant_voice_boxes')) {
            Schema::create('assistant_voice_boxes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('api_key_id', 64);
                $t->text('voices')->nullable(); // a JSON list of voice names
                $t->timestampTz('seen_at')->nullable();
                $t->timestampsTz();
                $t->unique(['user_id', 'api_key_id']);
                $t->index(['user_id', 'seen_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_voice_boxes');
        Schema::dropIfExists('assistant_brain_switches');
        Schema::dropIfExists('assistant_brain_voices');
    }
};
