<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0517 - the assistant memory store.
 *
 * from_stores: the shared stores (of a household, an organization or a community) that the
 * assistant read in the turn a note came from, as a JSON list of {store, kind, id}. A note with
 * such a source is shown and used only while the owner's policy lets the person read that store.
 *
 * deleted_at: the mark of a note the person deleted after the note went to another box of the
 * person. The text is removed at once. The mark stays so the other box removes its copy too.
 * A note that never left this box is removed as a whole row, as before.
 *
 * Two new empty columns. No row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assistant_memories')) {
            return;
        }
        if (! Schema::hasColumn('assistant_memories', 'from_stores')) {
            Schema::table('assistant_memories', function (Blueprint $t) {
                $t->text('from_stores')->nullable();
            });
        }
        if (! Schema::hasColumn('assistant_memories', 'deleted_at')) {
            Schema::table('assistant_memories', function (Blueprint $t) {
                $t->timestampTz('deleted_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['from_stores', 'deleted_at'] as $column) {
            if (Schema::hasTable('assistant_memories') && Schema::hasColumn('assistant_memories', $column)) {
                Schema::table('assistant_memories', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
