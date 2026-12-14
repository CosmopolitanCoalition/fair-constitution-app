<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane authority-handover (W-0690): the handover of one place's write authority to another node.
 *
 * authority_handovers holds one row per handover on each node. The two rows share a wire_id.
 *   side = holder   this node holds the place. Its legislature, or its operator board when no
 *                   legislature is seated, decides the request.
 *   side = seeker   this node asked another node for the place.
 * The row is the state of one resumable sequence: the request, the decision, the transfer of the
 * signed place manifest and the sealed election keys, and the confirmation. `owed` names the
 * message this node still has to deliver. `sealed` holds the election keys sealed to the other
 * node (only that node can open it) until the handover ends.
 *
 * authority_handover_board_votes holds the yes or no of each operator of the board, for a place
 * with no seated legislature. Both tables are small: one row per request and per operator.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('authority_handovers')) {
            Schema::create('authority_handovers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id'); // the same value on both nodes
                $t->string('side', 8); // holder | seeker
                $t->uuid('jurisdiction_id');
                $t->string('place_name', 160);
                $t->uuid('peer_server_id'); // the other node
                $t->string('peer_name', 160)->nullable();
                $t->uuid('link_id')->nullable(); // the community link the request came under
                $t->string('reasons', 1000);
                // holder: deciding | refused | sending | confirmed | failed | undone
                // seeker: asked | deciding | refused | held | failed | undone
                $t->string('status', 12);
                $t->string('decided_by', 12)->nullable(); // legislature | board
                $t->uuid('legislature_id')->nullable();
                $t->uuid('proposal_id')->nullable();
                $t->uuid('vote_id')->nullable();
                $t->string('reason', 500)->nullable(); // why it was refused, failed or undone, in plain words
                $t->string('owed', 10)->nullable(); // request | answer | transfer | cancel
                $t->text('manifest')->nullable(); // the signed place manifest, JSON
                $t->text('manifest_signature')->nullable();
                $t->text('sealed')->nullable(); // the election keys sealed to the other node
                $t->unsignedInteger('election_count')->default(0);
                $t->uuid('requested_by_user_id')->nullable();
                $t->string('requested_by_name', 160)->nullable();
                $t->uuid('ended_by_user_id')->nullable();
                $t->uuid('partition_export_id')->nullable();
                $t->uuid('operational_export_id')->nullable();
                $t->unsignedInteger('attempts')->default(0);
                $t->timestampTz('decided_at')->nullable();
                $t->timestampTz('sent_at')->nullable();
                $t->timestampTz('confirmed_at')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->unique(['wire_id', 'side']);
                $t->index(['jurisdiction_id', 'status']);
                $t->index(['side', 'status']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('authority_handover_board_votes')) {
            Schema::create('authority_handover_board_votes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('handover_id');
                $t->uuid('user_id');
                $t->string('user_name', 160);
                $t->string('value', 4); // yes | no
                $t->timestampTz('decided_at');
                $t->unique(['handover_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('authority_handover_board_votes');
        Schema::dropIfExists('authority_handovers');
    }
};
