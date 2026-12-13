<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Older channels (W-0547): email and the telephone, for people who have no node.
 *
 * outside_channels  one row per channel a person set up. An email channel names a mail account the
 *                   person already connected. A telephone channel names a provider's addresses and
 *                   points at a stored credential. No secret is kept in this table.
 * outside_threads   one row per outside address a person talks with, matched to a contact card.
 * outside_messages  the messages of a thread, both ways. An outbound message waits as "pending"
 *                   until its owner says yes in a signed-in session.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outside_channels')) {
            Schema::create('outside_channels', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->string('kind', 16); // email|telephone
                $t->string('label', 80);
                $t->string('account', 80)->nullable(); // email: the mailbox label used in mail_messages
                $t->json('config')->nullable(); // telephone: provider name, addresses and field names
                if (Schema::hasTable('user_secrets')) {
                    $t->foreignUuid('secret_id')->nullable()->constrained('user_secrets')->nullOnDelete();
                    $t->foreignUuid('signing_secret_id')->nullable()->constrained('user_secrets')->nullOnDelete();
                } else {
                    $t->uuid('secret_id')->nullable();
                    $t->uuid('signing_secret_id')->nullable();
                }
                $t->string('hook_token', 64)->nullable()->unique(); // names the channel in its webhook address
                $t->boolean('enabled')->default(true);
                $t->timestampTz('collected_at')->nullable(); // email: mail up to this moment was read
                $t->timestampsTz();
                $t->index(['user_id', 'kind']);
            });
        }

        if (! Schema::hasTable('outside_threads')) {
            Schema::create('outside_threads', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->string('channel_kind', 16);
                $t->string('address', 255); // lower-case email, or a number with a leading +
                $t->uuid('contact_id')->nullable(); // the matched contact card, when there is one
                $t->string('name', 160)->nullable();
                $t->timestampTz('last_at')->nullable();
                $t->string('last_preview', 200)->nullable();
                $t->unsignedInteger('unread')->default(0);
                $t->timestampsTz();
                $t->unique(['user_id', 'channel_kind', 'address']);
                $t->index(['user_id', 'last_at']);
            });
        }

        if (! Schema::hasTable('outside_messages')) {
            Schema::create('outside_messages', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('thread_id')->constrained('outside_threads')->cascadeOnDelete();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->uuid('channel_id')->nullable();
                $t->string('direction', 4); // in|out
                $t->string('kind', 8)->default('message'); // message|call
                $t->string('subject', 400)->nullable();
                $t->text('body');
                $t->string('external_id', 200)->nullable(); // the sender's own id, so a repeat is stored once
                // in: received. out: pending -> approved -> sent, or rejected, failed, needs_service.
                $t->string('status', 16);
                $t->uuid('mail_draft_id')->nullable(); // email: the row in the mail approval list
                $t->string('error', 200)->nullable();
                $t->timestampTz('approved_at')->nullable();
                $t->timestampTz('sent_at')->nullable();
                $t->timestampsTz();
                $t->index(['thread_id', 'created_at']);
                $t->index(['user_id', 'status']);
                $t->unique(['channel_id', 'external_id'], 'outside_messages_external_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outside_messages');
        Schema::dropIfExists('outside_threads');
        Schema::dropIfExists('outside_channels');
    }
};
