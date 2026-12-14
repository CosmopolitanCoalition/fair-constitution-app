<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane node-mail (W-0501, W-0683): mail on the node domain, and password reset and address
 * confirmation by mail.
 *
 * node_mail_settings         one row: the mail server switch and the limits. An empty limit uses the default in config/nodemail.php.
 * node_mail_log              one row for each message the node took, refused or sent. The rate limits count these rows.
 * node_mail_attachments      the files of a received message. The bytes are in the file store of the messages.
 * account_mail_confirmations a one-use link that confirms a person's mail address. Only the SHA-256 of the token is kept.
 * account_reset_requests     each "forgot password" request, for the limits per address and per sender. Only hashes are kept.
 *
 * Received mail itself is stored in the existing inbox (mail_messages) and the existing threads
 * (outside_threads). A reset link is a row of the existing account_reset_links.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_mail_settings')) {
            Schema::create('node_mail_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->boolean('enabled')->default(false);
                $t->unsignedInteger('max_message_kb')->nullable();
                $t->unsignedInteger('max_attachment_kb')->nullable();
                $t->unsignedInteger('inbound_per_sender_hour')->nullable();
                $t->unsignedInteger('outbound_per_person_hour')->nullable();
                $t->unsignedInteger('reset_per_address_hour')->nullable();
                $t->unsignedInteger('reset_per_sender_hour')->nullable();
                $t->unsignedInteger('reset_link_minutes')->nullable();
                $t->string('dkim_selector', 63)->default('cga1');
                $t->uuid('updated_by')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('node_mail_log')) {
            Schema::create('node_mail_log', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('direction', 8); // in | out | refused
                $t->string('peer', 255)->nullable(); // in: the sender address. out: the recipient address.
                $t->string('local', 255)->nullable(); // in: the recipient on this node. out: the sender on this node.
                $t->uuid('user_id')->nullable(); // out: the person who sent. in: the person who received.
                $t->string('way', 8)->nullable(); // out: here | mesh | mail
                $t->string('outcome', 16); // kept | sent | unknown | relay | too_big | slow_down | off | failed
                $t->unsignedInteger('bytes')->default(0);
                $t->uuid('mail_message_id')->nullable();
                $t->uuid('draft_id')->nullable();
                $t->string('note', 200)->nullable();
                $t->timestampTz('created_at');
                $t->index(['direction', 'peer', 'created_at'], 'node_mail_log_peer_idx');
                $t->index(['user_id', 'direction', 'created_at'], 'node_mail_log_user_idx');
            });
        }

        if (! Schema::hasTable('node_mail_attachments')) {
            Schema::create('node_mail_attachments', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('mail_message_id');
                $t->uuid('user_id');
                $t->string('name', 180);
                $t->string('mime', 120)->nullable();
                $t->unsignedBigInteger('bytes')->default(0);
                $t->string('path', 255);
                $t->timestampTz('created_at');
                $t->index('mail_message_id');
                $t->index('user_id');
            });
        }

        if (! Schema::hasTable('account_mail_confirmations')) {
            Schema::create('account_mail_confirmations', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('email', 255);
                $t->string('token_hash', 64)->unique();
                $t->timestampTz('expires_at');
                $t->timestampTz('used_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'used_at']);
            });
        }

        if (! Schema::hasTable('account_reset_requests')) {
            Schema::create('account_reset_requests', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('address_hash', 64);
                $t->string('sender_hash', 64);
                $t->boolean('sent')->default(false);
                $t->timestampTz('created_at');
                $t->index(['address_hash', 'created_at']);
                $t->index(['sender_hash', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_reset_requests');
        Schema::dropIfExists('account_mail_confirmations');
        Schema::dropIfExists('node_mail_attachments');
        Schema::dropIfExists('node_mail_log');
        Schema::dropIfExists('node_mail_settings');
    }
};
