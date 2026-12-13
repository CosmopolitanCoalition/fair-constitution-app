<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The change feed of one person (W-0590).
 *
 * One row says that one item of one person was added, changed or removed. The row holds the kind
 * and the id of the item, and no content. A screen reads the rows after the last sequence number
 * it saw, and loads the changed items through the normal read paths. The rows go with the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('person_change_feed')) {
            return;
        }
        Schema::create('person_change_feed', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 16); // task|note|event|contact
            $t->uuid('item_id')->nullable(); // null: many items of this kind changed at once
            $t->string('act', 12); // added|changed|removed|synced
            $t->timestampTz('created_at')->nullable();
            $t->index(['user_id', 'seq'], 'person_change_feed_user_seq_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_change_feed');
    }
};
