<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane record-translation (W-0705): public records published before a language was chosen are
 * queued for translation too.
 *
 * Two columns on the one settings row. No existing row is rewritten: both columns take their
 * default, which means "the older records are not queued yet". The sweep then walks the records
 * from the newest to the oldest in bounded steps and keeps its place here.
 *
 *   backfill_seq   the lowest record number the walk has queued so far. Empty: not started.
 *   backfill_done  true when the walk reached the oldest record. Choosing a new language sets it
 *                  back to false, so the walk runs again for that language.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('record_translation_settings')) {
            return;
        }
        Schema::table('record_translation_settings', function (Blueprint $t) {
            if (! Schema::hasColumn('record_translation_settings', 'backfill_seq')) {
                $t->unsignedBigInteger('backfill_seq')->nullable();
            }
            if (! Schema::hasColumn('record_translation_settings', 'backfill_done')) {
                $t->boolean('backfill_done')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('record_translation_settings')) {
            return;
        }
        foreach (['backfill_seq', 'backfill_done'] as $column) {
            if (Schema::hasColumn('record_translation_settings', $column)) {
                Schema::table('record_translation_settings', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
