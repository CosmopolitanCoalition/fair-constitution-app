<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane translate-button (W-0694). The translate control on messages.
 *
 * message_translations      one machine translation of one message, kept so the next press does
 *                           not call the engine again. A row is for one message, one target
 *                           language, one engine and one audience. `source_hash` is a hash of the
 *                           message text the row was made from: a changed text means the message was
 *                           edited, and the row is removed. The translated text is sealed.
 * message_translate_choices the languages a person asked to have always translated in one
 *                           conversation or room.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('message_translations')) {
            Schema::create('message_translations', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('source_kind', 8); // dm | room
                $t->string('source_id', 255); // the conversation id or the Matrix room id
                $t->string('message_key', 255); // the message id or the Matrix event id
                $t->string('target', 16);
                $t->string('engine', 80); // node:<name> | own_key | self_hosted
                $t->string('audience', 80); // shared | user:<id>
                $t->string('source_hash', 64);
                $t->text('translated_sealed');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['source_kind', 'message_key', 'target', 'engine', 'audience'], 'message_translations_one_idx');
                $t->index(['source_kind', 'source_id'], 'message_translations_source_idx');
            });
        }
        if (! Schema::hasTable('message_translate_choices')) {
            Schema::create('message_translate_choices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('source_kind', 8);
                $t->string('source_id', 255);
                $t->string('language', 16);
                $t->timestampsTz();
                $t->unique(['user_id', 'source_kind', 'source_id', 'language'], 'message_translate_choices_one_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('message_translate_choices');
        Schema::dropIfExists('message_translations');
    }
};
