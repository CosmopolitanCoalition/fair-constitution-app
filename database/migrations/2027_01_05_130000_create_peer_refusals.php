<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0658 (lane sec-hostile-node) - the record of refused messages from other nodes. Each row is
 * one kind of refusal from one node on one path within one short span of time: the same refusal
 * again in that span adds to the count of the row, so a flood of bad messages makes few rows.
 * The mesh health page shows the newest rows with the node, the time and the reason.
 *
 * server_id is text, not a uuid column: a refused message may carry any text in its sender
 * header. Only the id of a known node is kept; an unknown sender is kept as null.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('peer_refusals')) {
            return;
        }
        Schema::create('peer_refusals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('server_id', 64)->nullable(); // the known node that sent the message, or null for a sender this node does not know
            $t->string('reason', 40); // a fixed word, explained in plain words by App\Services\Mesh\PeerRefusals
            $t->string('path', 190)->nullable(); // the address of the message on this node, without its query
            $t->string('detail', 300)->nullable(); // a short fixed note, never the body of the message
            $t->unsignedInteger('count')->default(1);
            $t->timestampTz('first_at');
            $t->timestampTz('last_at');
            $t->timestampsTz();
            $t->index('last_at');
            $t->index(['server_id', 'reason', 'last_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('peer_refusals');
    }
};
