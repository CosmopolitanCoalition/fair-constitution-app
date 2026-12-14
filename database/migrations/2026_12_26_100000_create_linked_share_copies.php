<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane linked-shares (W-0617): the marked copies of items that another node shares with a person
 * on this node. Each row is one calendar, event, note or file, read from the node that owns it,
 * under one join link and one grant of the consent ledger.
 *
 * A copy is data, never a local row: it lives in its own table, it names the node it came from,
 * it is read-only, and it is replaced as a whole on each read. When the other node stops sharing
 * an item, the next read drops its copy. A file copy holds only the name, type and size. The bytes
 * are read from the other node each time the person opens the file.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('linked_share_copies')) {
            return;
        }
        Schema::create('linked_share_copies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id'); // the person on this node who sees the copy
            $t->uuid('link_id'); // the peer_links row on this node
            $t->uuid('source_server_id'); // the node the item came from
            $t->string('source_node', 160)->nullable(); // its name, as this node knows it
            $t->uuid('grant_id')->nullable(); // the grant of the consent ledger that covers it
            $t->string('kind', 10); // calendar | event | note | file
            $t->uuid('source_id'); // the id of the item on the node it came from
            $t->uuid('parent_source_id')->nullable(); // the calendar of an event
            $t->string('owner_name', 160)->nullable(); // who shares it
            $t->string('title', 200)->nullable();
            $t->text('body')->nullable(); // the text of a note, the notes of an event
            $t->string('starts_at', 32)->nullable(); // UTC, for an event
            $t->string('ends_at', 32)->nullable();
            $t->boolean('all_day')->default(false);
            $t->string('location', 200)->nullable();
            $t->string('status', 12)->nullable();
            $t->string('mime', 120)->nullable(); // for a file
            $t->unsignedBigInteger('bytes')->nullable();
            $t->string('changed_at', 32)->nullable(); // when the owner last changed it, UTC
            $t->timestampTz('read_at'); // when this node last read it from the other node
            $t->timestampsTz();
            $t->unique(['user_id', 'link_id', 'kind', 'source_id'], 'linked_share_copies_unique');
            $t->index(['user_id', 'kind'], 'linked_share_copies_user_kind');
            $t->index('link_id', 'linked_share_copies_link');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('linked_share_copies');
    }
};
