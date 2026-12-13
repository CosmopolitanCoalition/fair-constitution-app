<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assistant keyset (W-0518, W-0530).
 *
 * assistant_keysets holds the order in which one person's assistant tries its model sources.
 * assistant_subkeys holds a share of a stored model key: who issued it, who receives it, the model
 * it reaches, its limits and its end date. The key itself stays in user_secrets. The subkey points
 * at a credential_grants row, so the existing grant rail decides every use.
 * assistant_subkey_uses holds one line per model call: the time, the outcome and the token counts.
 * It holds no words of any conversation.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assistant_keysets')) {
            Schema::create('assistant_keysets', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
                $t->json('sources'); // ordered list of: self_hosted | own_key | subkey
                $t->timestampsTz();
                $t->unique('user_id');
            });
        }

        if (! Schema::hasTable('assistant_subkeys')) {
            Schema::create('assistant_subkeys', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('credential_id')->constrained('user_secrets')->cascadeOnDelete();
                $t->uuid('grant_id');
                $t->string('issuer_type', 16); // operator | household | organization
                $t->uuid('issuer_id')->nullable(); // the household or the organization; empty for the node operator
                $t->uuid('issued_by');
                $t->uuid('receiver_id');
                $t->string('label', 80);
                $t->string('endpoint', 255);
                $t->string('model', 120);
                $t->unsignedInteger('requests_per_day')->nullable();
                $t->unsignedInteger('requests_per_month')->nullable();
                $t->unsignedBigInteger('tokens_per_day')->nullable();
                $t->unsignedBigInteger('tokens_per_month')->nullable();
                $t->timestampTz('expires_at')->nullable();
                $t->timestampTz('revoked_at')->nullable();
                $t->timestampsTz();
                $t->index(['receiver_id', 'revoked_at'], 'assistant_subkeys_receiver_idx');
                $t->index('issued_by', 'assistant_subkeys_issued_by_idx');
            });
        }

        // No foreign key: the log outlives the subkey it describes.
        if (! Schema::hasTable('assistant_subkey_uses')) {
            Schema::create('assistant_subkey_uses', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('subkey_id');
                $t->string('outcome', 12); // ok | error | limit
                $t->unsignedInteger('tokens_in')->default(0);
                $t->unsignedInteger('tokens_out')->default(0);
                $t->timestampTz('created_at');
                $t->index(['subkey_id', 'created_at'], 'assistant_subkey_uses_subkey_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_subkey_uses');
        Schema::dropIfExists('assistant_subkeys');
        Schema::dropIfExists('assistant_keysets');
    }
};
