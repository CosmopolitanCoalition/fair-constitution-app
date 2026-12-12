<?php

use App\Support\CredentialVault;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owned credentials (operator ruling 2026-12-12). A stored secret gets an owner (a person or an
 * organization), grants that let others use it without seeing it, and a log of every use.
 * The table keeps its first name, user_secrets. user_id is the account that holds the row.
 * owner_type and owner_id name who controls it. Secrets move from the per-user derived key (v1)
 * to envelope encryption (v2): one data key per credential, wrapped by its owner's key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_secrets', function (Blueprint $t) {
            $t->string('owner_type', 16)->default('user');
            $t->uuid('owner_id')->nullable();
            $t->string('kind', 16)->default('api_key'); // api_key|oauth|session
            $t->text('wrapped_key')->nullable();
            $t->timestampTz('expires_at')->nullable();
            $t->string('pending_owner_type', 16)->nullable();
            $t->uuid('pending_owner_id')->nullable();
            $t->index(['owner_type', 'owner_id'], 'user_secrets_owner_idx');
            $t->index(['pending_owner_type', 'pending_owner_id'], 'user_secrets_pending_owner_idx');
        });

        Schema::create('credential_owner_keys', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('owner_type', 16);
            $t->uuid('owner_id');
            $t->text('wrapped_key');
            $t->timestampsTz();
            $t->unique(['owner_type', 'owner_id']);
        });

        Schema::create('credential_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('credential_id')->constrained('user_secrets')->cascadeOnDelete();
            $t->string('grantee_type', 16); // user|organization
            $t->uuid('grantee_id');
            $t->jsonb('uses');
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->uuid('granted_by');
            $t->timestampsTz();
            $t->index(['grantee_type', 'grantee_id'], 'credential_grants_grantee_idx');
        });

        // No foreign key: the log outlives the credential it describes.
        Schema::create('credential_uses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('credential_id');
            $t->uuid('grant_id')->nullable();
            $t->uuid('actor_id')->nullable();
            $t->string('use', 40);
            $t->string('outcome', 12); // ok|refused
            $t->string('detail', 160)->nullable();
            $t->timestampTz('created_at');
            $t->index(['credential_id', 'created_at'], 'credential_uses_credential_idx');
        });

        // Existing rows: the owner is the person who stored them. Re-seal each one under the envelope.
        // The table is small (at most 100 rows a person) and each row commits on its own.
        DB::table('user_secrets')->whereNull('owner_id')->update(['owner_id' => DB::raw('user_id')]);
        foreach (DB::table('user_secrets')->where('ciphertext', 'like', 'v1.%')->orderBy('id')->get() as $row) {
            $sealed = CredentialVault::rewrap($row, 'user', (string) $row->user_id);
            if ($sealed !== null) {
                DB::table('user_secrets')->where('id', $row->id)->update($sealed);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credential_uses');
        Schema::dropIfExists('credential_grants');
        Schema::dropIfExists('credential_owner_keys');
        Schema::table('user_secrets', function (Blueprint $t) {
            $t->dropIndex('user_secrets_owner_idx');
            $t->dropIndex('user_secrets_pending_owner_idx');
            $t->dropColumn(['owner_type', 'owner_id', 'kind', 'wrapped_key', 'expires_at', 'pending_owner_type', 'pending_owner_id']);
        });
    }
};
