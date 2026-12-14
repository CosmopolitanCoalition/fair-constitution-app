<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane subkeys (W-0530): a model key shared with the operator of a linked node.
 *
 * On the issuing node, assistant_subkeys gains the receiving node. For such a row receiver_id
 * holds the server id of that node, receiver_server_id holds it too, link_id names the approved
 * peer link, and consent_grant_id names the consent ledger grant ("compute", verb "call") that
 * lets the call run. peer_told is the state ("live" or "ended") the other node was last told.
 *
 * On the receiving node, assistant_peer_subkeys holds a marked copy of what the issuing node
 * said about a key it shares: its name, its model, its limits and the last counts. The key
 * itself never arrives. A share arrives as an offer and is used after the operator accepts it. No text of any request or answer is kept on either node.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_subkeys')) {
            Schema::table('assistant_subkeys', function (Blueprint $t) {
                if (! Schema::hasColumn('assistant_subkeys', 'receiver_server_id')) {
                    $t->uuid('receiver_server_id')->nullable();
                    $t->index('receiver_server_id', 'assistant_subkeys_receiver_server_idx');
                }
                if (! Schema::hasColumn('assistant_subkeys', 'receiver_label')) {
                    $t->string('receiver_label', 160)->nullable();
                }
                if (! Schema::hasColumn('assistant_subkeys', 'link_id')) {
                    $t->uuid('link_id')->nullable();
                }
                if (! Schema::hasColumn('assistant_subkeys', 'consent_grant_id')) {
                    $t->uuid('consent_grant_id')->nullable();
                }
                if (! Schema::hasColumn('assistant_subkeys', 'peer_told')) {
                    $t->string('peer_told', 8)->nullable();
                }
            });
        }

        if (! Schema::hasTable('assistant_peer_subkeys')) {
            Schema::create('assistant_peer_subkeys', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('peer_server_id'); // the node that shares the key and holds it
                $t->uuid('wire_id'); // the id of the share on that node
                $t->string('label', 80);
                $t->string('model', 120);
                $t->string('issuer', 160); // who shares it, as that node names them
                $t->json('limits'); // requests and tokens per day and per month, as that node set them
                $t->json('used')->nullable(); // the last counts that node sent: requests and tokens today and this month
                $t->string('status', 8)->default('offered'); // offered | live | ended. The operator of this node accepts an offer.
                $t->timestampTz('expires_at')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->unique(['peer_server_id', 'wire_id'], 'assistant_peer_subkeys_wire_unique');
                $t->index('status', 'assistant_peer_subkeys_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_peer_subkeys');
        if (Schema::hasTable('assistant_subkeys') && Schema::hasColumn('assistant_subkeys', 'receiver_server_id')) {
            Schema::table('assistant_subkeys', function (Blueprint $t) {
                $t->dropIndex('assistant_subkeys_receiver_server_idx');
                $t->dropColumn(['receiver_server_id', 'receiver_label', 'link_id', 'consent_grant_id', 'peer_told']);
            });
        }
    }
};
