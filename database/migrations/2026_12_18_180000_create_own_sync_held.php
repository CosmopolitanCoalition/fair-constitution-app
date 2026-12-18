<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lane home-shares (W-0723): the own-sync of one person's calendar and tasks.
 *
 *   own_sync_held   per item and per other node of the person: the change time and the hash of
 *                   the item as that node holds it. A row is written after the item is stored
 *                   from that node, and after the item was sent and that node took it. While the
 *                   item here still has that change time and that hash, it is not sent to that
 *                   node again and not counted as changed here.
 *
 * own_sync_fields does not fit: it holds one row per field with no other node in its key, and a
 * person can have more than one other node. An item received from one node must still go to the
 * others. Its hash is also written before a send is confirmed, so it cannot say what the other
 * node holds.
 *
 * The table references no other table, so its date does not depend on the own-sync tables.
 * The create is guarded, so a second run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('own_sync_held')) {
            return;
        }
        Schema::create('own_sync_held', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('owner_user_id');
            $t->string('store', 16); // calendar | tasks
            $t->uuid('item_id');
            $t->uuid('peer_server_id');
            $t->string('item_changed_at', 19); // "Y-m-d H:i:s" UTC, the change time of the item here
            $t->string('hash', 64); // the hash of every field value of the item
            $t->timestampsTz();
            $t->unique(['store', 'item_id', 'peer_server_id']);
            $t->index(['owner_user_id', 'store']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('own_sync_held');
    }
};
