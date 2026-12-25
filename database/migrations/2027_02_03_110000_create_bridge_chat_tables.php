<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1118 - the chats a bridge brings in (WhatsApp, Signal, Telegram, Discord). Four new, empty tables.
 *
 * bridge_chats      one row per person and outside chat: whose it is, the service, the linked account
 *                   and the room on this box's chat server. Two people of the box in one outside group
 *                   have a row each, so neither reads through the other.
 * bridge_members    the people of a chat, by their name on the chat server.
 * bridge_messages   the messages, each event of the chat server once. The text is sealed with the vault of
 *                   the box (SecretVault, id "bridge:<chat>"). The box can open it, and the pages say so.
 * bridge_reactions  the reactions, each one with its own event, so it can be taken back.
 *
 * These rows are the person's own. They are in no list of tables that goes to another node.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bridge_chats', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('service', 20); // an id of BridgeCatalog
            $t->string('account', 160)->default(''); // the linked account in the words of the bridge; empty when the service shares a chat
            $t->string('remote_id', 255); // the chat in the words of the bridge
            $t->string('room_id', 255); // the room on this box
            $t->string('mxid', 255); // the owner's name on the chat server
            $t->string('kind', 8); // direct|group
            $t->string('title', 255)->default('');
            $t->uuid('last_message_id')->nullable();
            $t->bigInteger('last_ms')->default(0);
            $t->bigInteger('read_ms')->default(0); // the owner read up to this moment, here or on the phone
            $t->unsignedInteger('unread')->default(0);
            $t->timestampTz('muted_at')->nullable();
            $t->timestampTz('left_at')->nullable(); // the owner is no longer in the chat; what is stored stays readable
            $t->timestampsTz();
            $t->unique(['user_id', 'service', 'account', 'remote_id'], 'bridge_chats_chat_unique');
            $t->unique(['room_id', 'user_id']);
            $t->index(['user_id', 'last_ms']);
        });

        Schema::create('bridge_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('chat_id')->constrained('bridge_chats')->cascadeOnDelete();
            $t->string('mxid', 255);
            $t->string('name', 255)->default('');
            $t->timestampTz('left_at')->nullable(); // kept, so an old message still has a name
            $t->timestampsTz();
            $t->unique(['chat_id', 'mxid']);
        });

        Schema::create('bridge_messages', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('chat_id')->constrained('bridge_chats')->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('event_id', 255)->nullable(); // null until the chat server took a message written here
            $t->string('sender', 255);
            $t->string('direction', 4); // in|out
            $t->string('kind', 12); // text|notice|image|sticker|video|audio|voice|file|location
            $t->text('body_sealed')->nullable();
            $t->json('media')->nullable(); // url (mxc), name, mime, bytes, width, height, seconds
            $t->string('reply_to', 255)->nullable(); // the event it answers
            $t->string('status', 12); // in: received. out: sending -> sent, or failed
            $t->string('error', 200)->nullable();
            $t->bigInteger('at_ms');
            $t->bigInteger('edited_ms')->nullable();
            $t->bigInteger('read_ms')->nullable(); // direct chat: the other person read it
            $t->timestampTz('removed_at')->nullable(); // its writer took it back; the text and the file are gone from the row
            $t->timestampsTz();
            $t->unique(['chat_id', 'event_id']);
            $t->index(['chat_id', 'at_ms', 'id']);
            $t->index('user_id');
        });

        Schema::create('bridge_reactions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('chat_id')->constrained('bridge_chats')->cascadeOnDelete();
            $t->string('event_id', 255);
            $t->string('target', 255); // the event it stands on
            $t->string('sender', 255);
            $t->string('mark', 191); // the sign, for example a heart
            $t->timestampsTz();
            $t->unique(['chat_id', 'event_id']);
            $t->index(['chat_id', 'target']);
        });
    }

    public function down(): void
    {
        foreach (['bridge_reactions', 'bridge_messages', 'bridge_members', 'bridge_chats'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
