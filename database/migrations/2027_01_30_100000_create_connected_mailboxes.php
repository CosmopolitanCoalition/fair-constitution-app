<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0568, W-0547: the plain mailboxes (IMAP and SMTP) a person connected. The passwords stay in the
 * vault (user_secrets). A row here names the two credentials, the place reached in the inbox and the
 * state of the last copy. No existing row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('connected_mailboxes')) {
            return;
        }
        Schema::create('connected_mailboxes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('account', 80); // the key in mail_messages.account and mail_drafts.account
            $t->string('name', 80);
            $t->string('address', 255);
            $t->uuid('imap_secret_id');
            $t->uuid('smtp_secret_id')->nullable(); // null: this mailbox only reads
            $t->boolean('own_secrets')->default(false); // the credentials were made with the mailbox and go with it
            $t->boolean('enabled')->default(true);
            $t->unsignedBigInteger('uid_validity')->nullable();
            $t->unsignedBigInteger('last_uid')->nullable();
            $t->string('last_status', 12)->nullable();
            $t->string('last_message', 200)->nullable();
            $t->timestampTz('last_checked_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'account']);
            $t->index(['enabled', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connected_mailboxes');
    }
};
