<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0631 - conversation upkeep for the drawer conversation.
 *
 * assistant_conversation_summaries holds each summary the model wrote for older turns. A row
 * belongs to one person and one conversation. It names the turns it covers by their place in the
 * conversation and by time. It is deleted with the conversation and with the account.
 *
 * assistant_upkeep_settings holds the person's own choices: the share of the model's context size
 * the conversation may fill before older turns are folded, and the guide note sent first.
 *
 * assistant_conversations gets the place of the last folded turn, the state of a fold that waits
 * or failed, the size of the last request, and the number of tokens that were estimated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assistant_conversation_summaries')) {
            Schema::create('assistant_conversation_summaries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('conversation_id')->constrained('assistant_conversations')->cascadeOnDelete();
                $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
                $t->text('body');
                $t->unsignedBigInteger('first_seq')->nullable();   // the place of the first turn it covers
                $t->unsignedBigInteger('last_seq')->nullable();    // the place of the last turn it covers
                $t->timestampTz('first_at', 6)->nullable();
                $t->timestampTz('through_at', 6)->nullable();
                $t->unsignedInteger('turns_covered')->default(0);  // turns folded in by this summary
                $t->unsignedBigInteger('tokens_in')->default(0);
                $t->unsignedBigInteger('tokens_out')->default(0);
                $t->boolean('usage_estimated')->default(false);    // true when the model gave no count
                $t->timestampsTz();
                $t->index(['conversation_id', 'created_at']);
                $t->index(['user_id', 'created_at']);
            });
        }
        if (! Schema::hasTable('assistant_upkeep_settings')) {
            Schema::create('assistant_upkeep_settings', function (Blueprint $t) {
                $t->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
                $t->unsignedSmallInteger('fold_percent')->nullable();  // empty follows the node's setting
                $t->uuid('always_first_note_id')->nullable();          // a guide note of this person
                $t->timestampsTz();
            });
        }
        if (Schema::hasTable('assistant_conversations') && ! Schema::hasColumn('assistant_conversations', 'summary_seq')) {
            Schema::table('assistant_conversations', function (Blueprint $t) {
                $t->unsignedBigInteger('summary_seq')->nullable();           // turns up to this place are in the summary
                $t->string('fold_state', 12)->nullable();                    // queued|working|failed
                $t->timestampTz('fold_state_at')->nullable();
                $t->unsignedBigInteger('last_in_tokens')->default(0);        // the size of the last request
                $t->unsignedBigInteger('last_out_tokens')->default(0);
                $t->boolean('last_estimated')->default(false);
                $t->unsignedBigInteger('estimated_tokens')->default(0);      // tokens in the totals that were estimated
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('assistant_conversations') && Schema::hasColumn('assistant_conversations', 'summary_seq')) {
            Schema::table('assistant_conversations', function (Blueprint $t) {
                $t->dropColumn(['summary_seq', 'fold_state', 'fold_state_at', 'last_in_tokens', 'last_out_tokens', 'last_estimated', 'estimated_tokens']);
            });
        }
        Schema::dropIfExists('assistant_upkeep_settings');
        Schema::dropIfExists('assistant_conversation_summaries');
    }
};
