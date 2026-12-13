<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The consent ledger (W-0503).
 *
 * consent_entries is the record. Each row is one signed step of one grant: the grant, a change,
 * the withdrawal by the giver, or the release by the receiver. The signed text is kept as it was
 * signed. Each row names the hash of the row before it in the chain of the party that acted.
 * Rows are added and never rewritten. Only the two delivery columns change after a row is made.
 *
 * consent_grants is the present state of each grant, built from the entries. The ledger class
 * checks it against the signed entry before it answers a call.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('consent_entries')) {
            Schema::create('consent_entries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The node and the party that acted: "<server>:<type>:<id>".
                $t->string('chain_key', 120);
                $t->unsignedInteger('seq');
                $t->uuid('grant_id')->index();
                $t->string('action', 10); // grant | change | withdraw | release
                $t->uuid('signer_server_id');
                $t->text('body'); // the exact text that was signed
                $t->string('prev_hash', 64)->nullable();
                $t->string('entry_hash', 64)->unique();
                $t->text('signature');
                $t->string('signed_at', 32); // the time inside the signed text, UTC
                $t->string('origin', 8); // local | peer
                // The other node that has not received this entry yet.
                $t->uuid('owed_server_id')->nullable()->index();
                $t->string('owed_note', 20)->nullable(); // the answer of the other node when it did not take the entry
                $t->timestampTz('created_at');
                $t->unique(['chain_key', 'seq']);
            });
        }

        if (! Schema::hasTable('consent_grants')) {
            Schema::create('consent_grants', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id')->index(); // the peer_links row on this node
                $t->uuid('link_wire_id');
                $t->string('grantor_side', 10); // requester | target: the side of the link that gives
                $t->string('grantor_type', 14); // person | household | organization | node
                $t->uuid('grantor_id')->nullable();
                $t->uuid('grantor_server_id');
                $t->string('grantor_name', 160);
                $t->string('grantee_type', 14);
                $t->uuid('grantee_id')->nullable();
                $t->uuid('grantee_server_id');
                $t->string('grantee_name', 160);
                $t->string('what_type', 6); // store | kind
                $t->string('what_id', 40);
                $t->json('verbs'); // read | call | sync | moderate
                $t->string('expires_at', 32)->nullable(); // UTC, or null for "until withdrawn"
                $t->string('status', 10)->default('active'); // active | withdrawn | released
                $t->unsignedInteger('grantor_seq'); // the place of the last applied entry in the giver's chain
                $t->uuid('head_entry_id'); // the entry that states the present terms
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->index(['grantee_type', 'grantee_id', 'what_id', 'status'], 'consent_grants_grantee_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('consent_grants');
        Schema::dropIfExists('consent_entries');
    }
};
