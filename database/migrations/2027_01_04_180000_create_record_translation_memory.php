<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane record-translation (W-0705): translation of public records into the languages readers chose.
 *
 * Three new tables. No existing table is changed.
 *
 *   record_translation_settings  one row: the languages this node translates public records into,
 *                                and whether the operator allows the node's shared model for it.
 *                                It also holds what the last sweep did.
 *   record_translation_memory    one row for each text segment (the title or one paragraph) and target
 *                                language. A row is pending until the sweep fills it. The same segment
 *                                in a later record reuses the row, so an edit makes new rows only for
 *                                the changed paragraphs.
 *   record_translation_reviews   the history of each correction a reviewer made to a segment.
 *
 * The original text of a record stays in public_records. It is always the legal text.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('record_translation_settings')) {
            Schema::create('record_translation_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The target languages as a JSON list of language codes.
                $t->text('languages')->nullable();
                // True when the operator allows the node's shared model to translate public records.
                $t->boolean('use_node_model')->default(false);
                $t->uuid('set_by')->nullable();
                // What the last sweep did, for the settings page.
                $t->timestampTz('last_sweep_at')->nullable();
                $t->unsignedInteger('last_sweep_filled')->default(0);
                $t->unsignedInteger('last_sweep_failed')->default(0);
                $t->unsignedInteger('last_sweep_left')->default(0);
                $t->string('last_sweep_note', 300)->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('record_translation_memory')) {
            Schema::create('record_translation_memory', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // sha256 of the segment text.
                $t->string('source_hash', 64);
                $t->string('source_lang', 16);
                $t->string('target_lang', 16);
                // The engine that wrote the translation. Empty while the row is pending.
                $t->string('engine', 80)->default('');
                $t->text('source_text');
                $t->text('translated_text')->nullable();
                // pending, machine, reviewed or failed.
                $t->string('state', 12)->default('pending');
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->uuid('reviewed_by')->nullable();
                $t->timestampTz('reviewed_at')->nullable();
                $t->timestampsTz();
                $t->unique(['source_hash', 'source_lang', 'target_lang', 'engine'], 'rtm_key_unique');
                // The sweep reads the oldest pending rows first.
                $t->index(['state', 'created_at'], 'rtm_state_created_idx');
            });
        }

        if (! Schema::hasTable('record_translation_reviews')) {
            Schema::create('record_translation_reviews', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('memory_id');
                $t->uuid('user_id');
                $t->text('previous_text')->nullable();
                $t->text('new_text');
                $t->string('previous_state', 12);
                $t->timestampTz('created_at')->nullable();
                $t->index(['memory_id', 'created_at'], 'rtr_review_memory_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('record_translation_reviews');
        Schema::dropIfExists('record_translation_memory');
        Schema::dropIfExists('record_translation_settings');
    }
};
