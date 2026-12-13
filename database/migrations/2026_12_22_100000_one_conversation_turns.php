<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One conversation for typed and spoken turns (W-0588).
 *
 * A conversation gets a change counter, so a second screen learns cheaply that a turn was added.
 * A turn gets its channel (typed or spoken), the device it came from, its place in the
 * conversation and a few plain facts about the answer. No new table: the turns stay in
 * assistant_messages, which already belongs to one person and is deleted with the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_conversations') && ! Schema::hasColumn('assistant_conversations', 'revision')) {
            Schema::table('assistant_conversations', function (Blueprint $t) {
                $t->unsignedBigInteger('revision')->default(0);
            });
        }
        if (Schema::hasTable('assistant_messages') && ! Schema::hasColumn('assistant_messages', 'seq')) {
            Schema::table('assistant_messages', function (Blueprint $t) {
                $t->string('channel', 12)->nullable();      // typed|spoken
                $t->string('device_id', 64)->nullable();    // the browser or the voice key the turn came from
                $t->string('device_kind', 16)->nullable();  // phone|tablet|desktop|tv|car|display|voice|other
                $t->unsignedBigInteger('seq')->nullable();  // the turn's place in its conversation
                $t->text('meta')->nullable();               // plain facts about the answer, with secret fields removed
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('assistant_messages') && Schema::hasColumn('assistant_messages', 'seq')) {
            Schema::table('assistant_messages', function (Blueprint $t) {
                $t->dropColumn(['channel', 'device_id', 'device_kind', 'seq', 'meta']);
            });
        }
        if (Schema::hasTable('assistant_conversations') && Schema::hasColumn('assistant_conversations', 'revision')) {
            Schema::table('assistant_conversations', function (Blueprint $t) {
                $t->dropColumn('revision');
            });
        }
    }
};
