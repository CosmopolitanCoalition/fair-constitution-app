<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane credential-homes (W-0681). Homes for a person's credentials.
 *
 * On the node where the person keeps a credential (the origin):
 *   credential_homes         one row per linked node the owner chose as a home, with what it holds
 *   credential_home_sent     the version of each credential that a home last received
 *   credential_authorities   the home that renews a credential, when the owner named one; no row means the origin
 *
 * On a node that was chosen as a home (the holder):
 *   credential_home_keys     the owner key, sealed to this node's public key, one row per origin and owner
 *   credential_home_copies   the sealed copies of the credentials, as the origin sealed them
 *   credential_home_uses     uses of a copy here, waiting to be reported to the origin
 *
 * On both sides:
 *   credential_home_messages each message id taken once, and the mark that a home was removed
 *
 * All tables are new and small: at most 100 credentials a person, and a home per linked node.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('credential_homes')) {
            Schema::create('credential_homes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The same value on both nodes. Every message about this home carries it.
                $t->uuid('wire_id')->unique();
                $t->uuid('owner_user_id');
                $t->uuid('link_id');
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->string('selection', 12)->default('all'); // all | connections
                $t->json('connections')->nullable(); // the connection keys the owner chose, when selection = connections
                $t->string('status', 12)->default('active'); // active | removing | removed
                // The message this node still owes the home: store | remove.
                $t->string('owed', 10)->nullable();
                // How the removal ended: confirmed (the node deleted its copy) | unconfirmed (no answer) | unlinked (the link ended).
                $t->string('removal', 12)->nullable();
                $t->unsignedInteger('held_count')->default(0);
                $t->timestampTz('confirmed_at')->nullable();
                $t->timestampTz('removed_at')->nullable();
                $t->string('last_problem', 200)->nullable();
                $t->timestampsTz();
                $t->index(['owner_user_id', 'status']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('credential_home_sent')) {
            Schema::create('credential_home_sent', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('home_id');
                $t->uuid('credential_id');
                $t->unsignedBigInteger('version');
                $t->timestampsTz();
                $t->unique(['home_id', 'credential_id']);
            });
        }

        if (! Schema::hasTable('credential_authorities')) {
            Schema::create('credential_authorities', function (Blueprint $t) {
                $t->uuid('credential_id')->primary();
                $t->uuid('server_id');
                $t->uuid('set_by_user_id');
                $t->timestampsTz();
                $t->index('server_id');
            });
        }

        if (! Schema::hasTable('credential_home_keys')) {
            Schema::create('credential_home_keys', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique();
                $t->uuid('from_server_id');
                $t->uuid('owner_user_id');
                $t->uuid('link_wire_id');
                // The owner key sealed to this node's public key. Only this node's private key opens it.
                $t->text('sealed_key');
                $t->string('key_fingerprint', 64);
                // The connection rows this node made from the copies. They are deleted with the home.
                $t->json('made_integrations')->nullable();
                $t->timestampsTz();
                $t->unique(['from_server_id', 'owner_user_id']);
                $t->index('owner_user_id');
            });
        }

        if (! Schema::hasTable('credential_home_copies')) {
            Schema::create('credential_home_copies', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id');
                $t->uuid('from_server_id');
                $t->uuid('owner_user_id');
                $t->uuid('credential_id');
                $t->string('name', 80);
                $t->string('provider', 40);
                $t->string('kind', 16)->default('api_key');
                $t->string('credential_type', 32)->nullable();
                $t->string('hint', 8)->nullable();
                $t->text('ciphertext');
                $t->text('wrapped_key');
                $t->timestampTz('expires_at')->nullable();
                $t->unsignedBigInteger('version');
                // The node that renews this credential. Null means the origin.
                $t->uuid('authority_server_id')->nullable();
                $t->json('grants')->nullable();
                $t->timestampsTz();
                $t->unique(['from_server_id', 'credential_id']);
                $t->index(['wire_id']);
                $t->index(['credential_id']);
            });
        }

        if (! Schema::hasTable('credential_home_uses')) {
            Schema::create('credential_home_uses', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id');
                $t->uuid('credential_id');
                $t->uuid('actor_id')->nullable();
                $t->string('use', 40);
                $t->string('outcome', 12);
                $t->timestampTz('used_at');
                $t->index(['wire_id', 'used_at']);
            });
        }

        if (! Schema::hasTable('credential_home_messages')) {
            Schema::create('credential_home_messages', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('from_server_id');
                $t->uuid('msg_id');
                $t->uuid('wire_id');
                $t->string('type', 12);
                $t->timestampTz('received_at');
                $t->unique(['from_server_id', 'msg_id']);
                $t->index(['wire_id', 'type']);
                $t->index('received_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['credential_home_messages', 'credential_home_uses', 'credential_home_copies', 'credential_home_keys',
            'credential_authorities', 'credential_home_sent', 'credential_homes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
