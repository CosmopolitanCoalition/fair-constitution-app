<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane node-block-receipts (W-0691, W-0695).
 *
 *   peer_blocks       one row for each block of a linked node: who blocked it, when, why, the
 *                     request that asks the operators to end it, and when it ended. A row with no
 *                     ended_at is a block in force. Old rows stay as the record.
 *   carried_filings   on the node of the person who filed: one row for each filing carried to the
 *                     node that holds the place. The reference is the idempotency key on both
 *                     nodes, so sending it again never files twice.
 *   filing_answers    on the node that holds the place: the answer owed to the node a filing came
 *                     from, sent as a signed message and sent again until that node takes it.
 *
 * Every table is new and small. Nothing here rewrites a large table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('peer_blocks')) {
            Schema::create('peer_blocks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('server_id', 64); // the blocked node
                $t->string('peer_name', 160)->nullable(); // its name as this node knew it at the block
                $t->string('reason', 300); // why, in the operator's words
                $t->uuid('blocked_by_user_id')->nullable();
                $t->string('blocked_by_name', 160);
                $t->timestampTz('blocked_at');
                $t->uuid('unblock_request_id')->nullable(); // the join_requests row the operators approve to end the block
                $t->string('unblock_asked_by_name', 160)->nullable();
                $t->timestampTz('unblock_asked_at')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->string('ended_by_name', 160)->nullable();
                $t->timestampsTz();
                $t->index(['server_id', 'ended_at']);
                $t->index('ended_at');
            });
        }
        if (! Schema::hasTable('carried_filings')) {
            Schema::create('carried_filings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('reference')->unique(); // the idempotency key on both nodes
                $t->uuid('user_id'); // the person who filed
                $t->string('form_id', 64);
                $t->uuid('jurisdiction_id')->nullable();
                $t->string('place_name', 200)->nullable();
                $t->string('peer_server_id', 64); // the node that holds the place
                $t->string('peer_name', 160)->nullable();
                $t->text('envelope'); // the exact message sent, so a retry sends the same thing
                $t->string('state', 12)->default('waiting'); // waiting | accepted | refused
                $t->string('reason_code', 64)->nullable(); // the code of a refusal, from the other node
                $t->string('citation', 300)->nullable(); // the rule the other node cited, as given
                $t->unsignedInteger('tries')->default(0);
                $t->timestampTz('last_try_at')->nullable();
                $t->string('last_error', 120)->nullable(); // why the last send did not reach the other node
                $t->timestampTz('carried_at')->nullable(); // when the other node first took the message
                $t->timestampTz('answered_at')->nullable(); // when its signed answer arrived
                $t->unsignedInteger('answers')->default(0); // how many signed answers arrived, repeats included
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
            });
        }
        if (! Schema::hasTable('filing_answers')) {
            Schema::create('filing_answers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('origin_server_id', 64); // the node the filing came from
                $t->uuid('reference'); // its reference, as that node gave it
                $t->string('state', 12); // accepted | refused
                $t->string('reason_code', 64)->nullable();
                $t->string('citation', 300)->nullable();
                $t->boolean('owed')->default(true); // true until the origin node takes the answer
                $t->unsignedInteger('tries')->default(0);
                $t->timestampTz('sent_at')->nullable();
                $t->timestampsTz();
                $t->unique(['origin_server_id', 'reference']);
                $t->index('owed');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('filing_answers');
        Schema::dropIfExists('carried_filings');
        Schema::dropIfExists('peer_blocks');
    }
};
