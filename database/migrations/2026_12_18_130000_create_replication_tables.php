<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Copies of a person's or a household's data on other boxes (W-0505).
 *
 * replication_copies    the owner's side: one store, copied to one linked box. The key of the copy
 *                       is kept in credential_owner_keys under the owner type "copy_key".
 * replication_parts     the owner's side: one sealed part of a copy, with the hashes the owner
 *                       checks and the proof questions the owner can still ask.
 * replication_holdings  the holder's side: one copy this box keeps for another box. The parts are
 *                       files this box cannot read. The row holds counts and sizes only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('replication_copies')) {
            Schema::create('replication_copies', function (Blueprint $t) {
                $t->uuid('id')->primary(); // also the name of the copy on the wire
                $t->string('owner_type', 10); // person | household
                $t->uuid('owner_id');
                $t->uuid('created_by_user_id');
                $t->string('store', 40);
                $t->uuid('link_id'); // peer_links.id on this box
                $t->uuid('link_wire_id'); // the same link as the other box names it
                $t->uuid('holder_server_id');
                $t->string('holder_name', 160)->nullable();
                $t->string('status', 10)->default('active'); // active | revoked
                $t->unsignedInteger('key_version')->default(1);
                $t->unsignedInteger('walk')->default(0); // the number of the last walk over the store
                $t->unsignedInteger('parts_total')->default(0);
                $t->unsignedInteger('parts_held')->default(0);
                $t->unsignedInteger('parts_bad')->default(0);
                $t->unsignedBigInteger('bytes_held')->default(0);
                $t->unsignedInteger('no_answer')->default(0); // rounds in a row in which the holder did not answer
                $t->timestampTz('synced_at')->nullable(); // the last walk that found every part held
                $t->timestampTz('proved_at')->nullable(); // the last round of proofs that was answered
                $t->string('last_error', 300)->nullable();
                // Set to "revoke" while the holder has not yet confirmed that it deleted the copy.
                $t->string('owed', 10)->nullable();
                $t->timestampTz('revoked_at')->nullable();
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id', 'store', 'link_id'], 'replication_copies_one_per_link');
                $t->index(['status', 'updated_at']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('replication_parts')) {
            Schema::create('replication_parts', function (Blueprint $t) {
                $t->uuid('id')->primary(); // also the name of the part on the wire
                $t->uuid('copy_id');
                $t->string('unit', 120); // a table name, or "file:<id>"
                $t->unsignedInteger('seq');
                $t->char('plain_sha', 64); // of the data before it is sealed. It never leaves this box.
                $t->char('cipher_sha', 64); // of the sealed part as the holder stores it
                $t->unsignedInteger('bytes'); // size of the sealed part
                $t->unsignedInteger('key_version');
                $t->string('state', 8)->default('pending'); // pending | held | bad
                $t->text('proofs')->nullable(); // the proof questions not asked yet, each with its answer
                $t->unsignedInteger('walk')->default(0); // the last walk that saw this part in the store
                $t->unsignedInteger('failures')->default(0);
                $t->timestampTz('sent_at')->nullable();
                $t->timestampTz('proved_at')->nullable();
                $t->timestampsTz();
                $t->unique(['copy_id', 'unit', 'seq']);
                $t->index(['copy_id', 'state', 'proved_at']);
            });
        }

        if (! Schema::hasTable('replication_holdings')) {
            Schema::create('replication_holdings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('copy_wire_id')->unique();
                $t->uuid('owner_server_id');
                $t->string('owner_name', 160)->nullable();
                $t->uuid('link_id'); // peer_links.id on this box
                $t->unsignedInteger('parts')->default(0);
                $t->unsignedBigInteger('bytes')->default(0);
                $t->string('status', 8)->default('holding'); // holding | deleted
                $t->timestampTz('deleted_at_holder')->nullable();
                $t->timestampsTz();
                $t->index(['link_id', 'status']);
                $t->index(['status', 'updated_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('replication_holdings');
        Schema::dropIfExists('replication_parts');
        Schema::dropIfExists('replication_copies');
    }
};
