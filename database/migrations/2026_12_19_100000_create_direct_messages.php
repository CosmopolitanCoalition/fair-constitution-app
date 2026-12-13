<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Person-to-person messages.
 *
 * dm_conversations  one conversation: two people, or a group. `mode` says how it is protected:
 *                   "matrix" is an encrypted Matrix room, "sealed" is sealed storage on this box.
 * dm_members        who is in a conversation. A person on this node has a user_id. A person on
 *                   another node has an address and the id of that node.
 * dm_messages       the messages of a sealed conversation. The text is sealed. `seq` counts up
 *                   inside one conversation and is the key every page of messages is read by.
 * dm_attachments    the file of a message. The bytes are on the private disk.
 * dm_blocks         a person stops messages from another person.
 * dm_reports        a person reports a conversation or one message to the people who run the node.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dm_conversations')) {
            Schema::create('dm_conversations', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('kind', 8); // direct | group
                $t->string('title', 120)->nullable(); // a group has a title
                // One row for one pair of people. Null for a group.
                $t->string('direct_key', 190)->nullable()->unique();
                $t->uuid('household_id')->nullable()->index(); // set when the group is a household
                $t->uuid('created_by');
                $t->string('mode', 8)->default('sealed'); // sealed | matrix
                $t->string('matrix_room_id', 255)->nullable();
                $t->unsignedBigInteger('last_seq')->default(0);
                // The time of the last message in milliseconds. The list of conversations is read by this.
                $t->unsignedBigInteger('last_activity_ms')->default(0);
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('dm_members')) {
            Schema::create('dm_members', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('conversation_id');
                $t->uuid('user_id')->nullable(); // a person on this node
                $t->string('remote_address', 320)->nullable(); // a person on another node
                $t->uuid('remote_server_id')->nullable();
                $t->string('label', 160);
                $t->string('role', 8)->default('member'); // owner | member
                $t->unsignedBigInteger('last_read_seq')->default(0);
                $t->timestampTz('muted_at')->nullable();
                $t->timestampTz('left_at')->nullable();
                $t->timestampsTz();
                $t->unique(['conversation_id', 'user_id']);
                $t->index(['user_id', 'left_at']);
            });
        }

        if (! Schema::hasTable('dm_messages')) {
            Schema::create('dm_messages', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('conversation_id');
                $t->unsignedBigInteger('seq');
                $t->uuid('sender_user_id')->nullable(); // null when the sender is on another node
                $t->string('sender_label', 160);
                $t->string('kind', 8)->default('text'); // text | file | call
                $t->text('body_sealed')->nullable();
                $t->uuid('reply_to_id')->nullable();
                // The same value on both nodes. A message that arrives twice never makes a second row.
                $t->uuid('wire_id')->nullable()->unique();
                $t->string('delivery', 10)->default('here'); // here | sent | failed | received
                $t->timestampTz('created_at')->nullable();
                $t->timestampTz('deleted_at')->nullable();
                $t->unique(['conversation_id', 'seq']);
            });
        }

        if (! Schema::hasTable('dm_attachments')) {
            Schema::create('dm_attachments', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('conversation_id');
                $t->uuid('message_id')->index();
                $t->uuid('user_id');
                $t->string('name', 190);
                $t->string('mime', 120);
                $t->unsignedBigInteger('bytes');
                $t->string('path', 255);
                $t->timestampTz('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('dm_blocks')) {
            Schema::create('dm_blocks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id'); // the person who blocks
                $t->uuid('blocked_user_id')->nullable(); // a person on this node
                $t->string('blocked_address', 320)->nullable(); // a person on another node
                $t->string('label', 160);
                $t->timestampTz('created_at')->nullable();
                $t->index(['user_id', 'blocked_user_id']);
                $t->index(['blocked_user_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('dm_reports')) {
            Schema::create('dm_reports', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('reporter_user_id');
                $t->string('reporter_label', 160);
                $t->uuid('conversation_id');
                $t->uuid('message_id')->nullable();
                $t->uuid('reported_user_id')->nullable();
                $t->string('reported_label', 160)->nullable();
                $t->string('reason', 500);
                // A sealed copy of the reported message, so the people who run the node can read what was reported.
                $t->text('copy_sealed')->nullable();
                $t->string('status', 8)->default('open'); // open | closed
                $t->uuid('closed_by')->nullable();
                $t->timestampTz('closed_at')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->index(['status', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['dm_reports', 'dm_blocks', 'dm_attachments', 'dm_messages', 'dm_members', 'dm_conversations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
