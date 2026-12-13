<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0605: note folders, contact books and media libraries of one person.
 *
 *   - personal_groupings   one row per folder, book or library. The kind column says which.
 *     The three kinds have the same shape and the same acts, so they share one table.
 *   - personal_notes.grouping_id and crm_contacts.grouping_id   the folder of a note and the
 *     book of a contact. Null means the default one, so no existing row is rewritten.
 *   - media_library_items  the library of one path in the person's media folder. A media item is
 *     a file on disk and has no row of its own. A path with no row here is in the default library.
 *
 * Every create is guarded, so a second run does nothing. It runs on Postgres and on SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('personal_groupings')) {
            Schema::create('personal_groupings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                // note_folder | contact_book | media_library
                $t->string('kind', 16);
                $t->string('name', 80);
                $t->timestampsTz();
                // The list of one person and one kind reads through this index.
                $t->unique(['user_id', 'kind', 'name'], 'personal_groupings_owner_kind_name_unique');
            });
        }

        foreach (['personal_notes' => 'personal_notes_owner_grouping_idx', 'crm_contacts' => 'crm_contacts_owner_grouping_idx'] as $table => $index) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'grouping_id')) {
                Schema::table($table, function (Blueprint $t) use ($index) {
                    $t->uuid('grouping_id')->nullable();
                    $t->index(['user_id', 'grouping_id'], $index);
                });
            }
        }

        if (! Schema::hasTable('media_library_items')) {
            Schema::create('media_library_items', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->foreignUuid('grouping_id')->constrained('personal_groupings')->cascadeOnDelete();
                // sha256 of path: a fixed-width unique key for a long path
                $t->string('path_key', 64);
                // relative to the person's media folder
                $t->string('path', 1024);
                $t->timestampsTz();
                $t->unique(['user_id', 'path_key'], 'media_library_items_owner_path_unique');
                $t->index('grouping_id', 'media_library_items_grouping_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_library_items');
        foreach (['personal_notes' => 'personal_notes_owner_grouping_idx', 'crm_contacts' => 'crm_contacts_owner_grouping_idx'] as $table => $index) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'grouping_id')) {
                Schema::table($table, function (Blueprint $t) use ($index) {
                    $t->dropIndex($index);
                    $t->dropColumn('grouping_id');
                });
            }
        }
        Schema::dropIfExists('personal_groupings');
    }
};
