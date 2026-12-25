<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1118 - calls with people outside. Three new, empty tables.
 *
 * bridge_calls        a call a person opened from a chat of WhatsApp, Signal, Telegram or Discord: the
 *                     private room it is in and the guest link that was posted in the chat.
 * guest_call_codes    the code a person keys in on a telephone to join by a guest link. The code is found
 *                     by its hash, and it is kept sealed so its maker can read it again.
 * guest_phone_calls   one telephone call that asked for a code: its tries, its guest seat and the hash of
 *                     the mark that its sound stream carries.
 *
 * bridge_accounts gets told_at: when the person was told that the link must be made again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bridge_calls', function (Blueprint $t) {
            $t->uuid('id')->primary(); // also the id of the message in the chat
            $t->foreignUuid('chat_id')->constrained('bridge_chats')->cascadeOnDelete();
            $t->uuid('user_id');
            $t->uuid('space_id'); // the private room of the person
            $t->uuid('invite_id'); // the guest link
            $t->timestampsTz();
            $t->index(['chat_id', 'created_at']);
        });

        Schema::create('guest_call_codes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('invite_id')->unique();
            $t->uuid('channel_id'); // the telephone number (outside_channels)
            $t->string('code_hash', 64);
            $t->text('code_sealed');
            $t->timestampTz('expires_at');
            $t->timestampsTz();
            $t->unique(['channel_id', 'code_hash']);
            $t->index('expires_at');
        });

        Schema::create('guest_phone_calls', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('call_id')->unique(); // telephone_calls
            $t->uuid('channel_id');
            $t->uuid('seat_id')->nullable()->index(); // guest_call_seats, after a right code
            $t->unsignedSmallInteger('tries')->default(0);
            $t->string('stream_mark', 64)->nullable();
            $t->timestampsTz();
        });

        Schema::table('bridge_accounts', fn (Blueprint $t) => $t->timestampTz('told_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('bridge_accounts', fn (Blueprint $t) => $t->dropColumn('told_at'));
        foreach (['guest_phone_calls', 'guest_call_codes', 'bridge_calls'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
