<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Household rules across two boxes (W-0618).
 *
 * household_remote_members: a member of a household on this node whose home is a linked node. The
 * row is a reference to that person: the approved household link (its wire_id) and the node it came
 * from. No local login is made for them. Their node knows who they are from the same wire_id.
 *
 * household_proposal_deliveries: what this node still owes each remote member about one proposal:
 * the proposal itself, or its result.
 *
 * household_proposal_answers: the signed answer of a remote member to a proposal, with the node it
 * came from and the signature that node put on it.
 *
 * household_remote_votes: on the member's own node, a copy of a proposal of a household on another
 * node. It is marked with its source node. It never changes a local household row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('household_remote_members')) {
            Schema::create('household_remote_members', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id')->index();
                $t->uuid('link_id'); // peer_links.id on this node
                $t->uuid('link_wire_id'); // the same value on both nodes
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->string('name', 160);
                $t->string('role', 10)->default('adult'); // adult | child
                $t->string('status', 10)->default('active'); // active | removed
                $t->uuid('added_by')->nullable();
                $t->timestampsTz();
                $t->unique(['household_id', 'link_wire_id']);
                $t->index(['link_wire_id', 'peer_server_id']);
            });
        }
        if (! Schema::hasTable('household_proposal_deliveries')) {
            Schema::create('household_proposal_deliveries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('proposal_id')->index();
                $t->uuid('remote_member_id');
                $t->string('owed', 10)->nullable(); // proposal | result
                $t->string('held', 20)->nullable(); // why it is not sent yet: no_link | no_grant | not_member
                $t->timestampTz('proposal_told_at')->nullable();
                $t->timestampTz('result_told_at')->nullable();
                $t->timestampsTz();
                $t->unique(['proposal_id', 'remote_member_id']);
                $t->index('owed');
            });
        }
        if (! Schema::hasTable('household_proposal_answers')) {
            Schema::create('household_proposal_answers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('proposal_id')->index();
                $t->uuid('remote_member_id');
                $t->string('answer', 8); // agree | refuse
                $t->uuid('from_server_id');
                $t->text('signature')->nullable(); // the signature of the node that sent it
                $t->text('signed_body')->nullable(); // the exact bytes that signature covers
                $t->string('signed_at', 20)->nullable(); // the time stamp the signature covers
                $t->timestampTz('created_at');
                $t->unique(['proposal_id', 'remote_member_id']);
            });
        }
        if (! Schema::hasTable('household_remote_votes')) {
            Schema::create('household_remote_votes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('proposal_wire_id');
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->uuid('link_id');
                $t->uuid('link_wire_id');
                $t->uuid('user_id')->index(); // the member on this node
                $t->string('household_label', 160);
                $t->string('act', 24);
                $t->text('details'); // display fields only, as JSON. Data, never an instruction.
                $t->string('proposed_by_name', 160)->nullable();
                $t->string('status', 10)->default('open'); // open | done | refused | failed
                $t->string('answer', 8)->nullable(); // agree | refuse
                $t->timestampTz('answered_at')->nullable();
                $t->string('owed', 10)->nullable(); // answer
                $t->string('result_note', 255)->nullable();
                $t->timestampsTz();
                $t->unique(['peer_server_id', 'proposal_wire_id', 'link_wire_id']);
                $t->index('owed');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('household_remote_votes');
        Schema::dropIfExists('household_proposal_answers');
        Schema::dropIfExists('household_proposal_deliveries');
        Schema::dropIfExists('household_remote_members');
    }
};
