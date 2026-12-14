<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane profile-card (W-0679): the profile card of a person, its outside links with their proofs,
 * and the contact exchange between two people on two linked nodes.
 *
 * profile_card_settings  one row per person: may other nodes find the person by name (default no),
 *                        and the mail, phone and chat handles the person may disclose in an exchange.
 * profile_links          the outside links on the card: a label, an address, a kind and an audience,
 *                        with the state of its proof.
 * contact_exchanges      one exchange of contact handles under an approved person link. Both nodes
 *                        hold a row with the same wire_id. Nothing is disclosed before both approve.
 *
 * New tables only. No existing table is changed. Every step is guarded, so a second run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('profile_card_settings')) {
            Schema::create('profile_card_settings', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                // Off by default. Only a person who chose it is answered by name to other nodes.
                $t->boolean('findable')->default(false);
                // The handles a person may disclose in a contact exchange. Never shown on the card.
                $t->string('contact_mail', 255)->nullable();
                $t->string('contact_phone', 40)->nullable();
                $t->string('contact_chat', 255)->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('profile_links')) {
            Schema::create('profile_links', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id')->index();
                $t->string('kind', 16); // website | social | code | video | writing | other
                $t->string('label', 80);
                $t->string('address', 500);
                $t->string('audience', 12)->default('me'); // me | household | organization | circle | public
                $t->uuid('audience_ref')->nullable(); // the household, organization or circle
                $t->smallInteger('position')->default(0);
                // The short code the owner may place on the outside page.
                $t->string('proof_code', 32);
                // none | proven | lapsed | failed
                $t->string('proof_state', 8)->default('none');
                $t->string('proof_method', 8)->nullable(); // backlink | code
                $t->timestampTz('proven_at')->nullable();
                $t->timestampTz('last_checked_at')->nullable();
                $t->smallInteger('check_failures')->default(0);
                $t->string('last_check_note', 40)->nullable();
                // The slow check of a proven link. The owner can turn it off.
                $t->boolean('recheck')->default(true);
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['proof_state', 'last_checked_at']);
            });
        }

        if (! Schema::hasTable('contact_exchanges')) {
            Schema::create('contact_exchanges', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id'); // the same value on both nodes
                $t->uuid('link_id')->index(); // the person link (peer_links) the exchange stands on
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->uuid('user_id')->index(); // the person on this node
                $t->string('other_name', 160); // the person on the other node
                $t->string('direction', 4); // out: this person asked | in: the other person asked
                // asked | waiting | active | declined | ended
                $t->string('status', 8);
                $t->json('my_kinds')->nullable(); // the kinds of handle this person discloses
                $t->json('their_kinds')->nullable(); // the kinds the other person said they disclose (names only)
                $t->json('received')->nullable(); // the handles the other person disclosed, after both approved
                $t->unsignedInteger('my_seq')->default(0); // the number of the last set of handles sent
                $t->unsignedInteger('their_seq')->default(0); // the number of the last set of handles taken
                $t->string('sent_hash', 64)->nullable(); // the hash of the last set of handles sent
                $t->uuid('contact_id')->nullable(); // the contact card made from the received handles
                // The message this node still has to deliver: request | approve | decline | handles | end.
                $t->string('owed', 8)->nullable();
                $t->string('ended_side', 6)->nullable(); // mine | theirs
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->unique(['peer_server_id', 'wire_id'], 'contact_exchanges_wire_unique');
                $t->index('owed');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_exchanges');
        Schema::dropIfExists('profile_links');
        Schema::dropIfExists('profile_card_settings');
    }
};
