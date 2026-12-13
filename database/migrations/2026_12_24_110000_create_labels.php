<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Labels, tags and projects (W-0604).
 *
 *   - labels       one row per label. The owner is a person or an organization (owner_type and
 *                  owner_id, the same pair that owned credentials use). The kind is label, tag or
 *                  project. A project is a label that also holds a description and two dates.
 *   - label_items  one row per label on one item. The item is a note, a contact, a task, a mail
 *                  message or a media file. item_id holds the row id of the first four kinds.
 *                  A media file has no row, so item_path holds its path in the person's media
 *                  folder. item_key is the id, or the SHA-256 of the path, and makes the row unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('labels')) {
            Schema::create('labels', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 16); // user|organization
                $t->uuid('owner_id');
                $t->string('kind', 12)->default('label'); // label|tag|project
                $t->string('name', 80);
                $t->string('color', 9)->nullable();
                $t->text('description')->nullable();
                $t->date('starts_on')->nullable();
                $t->date('ends_on')->nullable();
                $t->string('status', 12)->default('active'); // active|archived
                $t->uuid('created_by');
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id', 'kind', 'name'], 'labels_owner_kind_name_unique');
            });
        }

        if (! Schema::hasTable('label_items')) {
            Schema::create('label_items', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('label_id')->constrained('labels')->cascadeOnDelete();
                $t->string('item_kind', 12); // note|contact|task|mail|media
                $t->uuid('item_id')->nullable();
                $t->string('item_key', 64);
                $t->text('item_path')->nullable();
                $t->uuid('added_by');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['label_id', 'item_kind', 'item_key'], 'label_items_label_kind_key_unique');
                $t->index(['item_kind', 'item_key'], 'label_items_kind_key_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('label_items');
        Schema::dropIfExists('labels');
    }
};
