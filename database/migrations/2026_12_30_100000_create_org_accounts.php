<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane org-accounts (W-0641): outside accounts connected in the name of an organization.
 *
 * One row is one account. It holds the plain settings (the app id, a tenant or a server address),
 * the name the organization gives it and the named uses the organization allows. The secret parts
 * (the app's client secret and the sign-in tokens) are never here: credential_id points at one
 * organization-owned row of user_secrets, of kind "org_account". That row's id also keys the use
 * log in credential_uses, so the log stays readable after the account is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('org_accounts')) {
            return;
        }
        Schema::create('org_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('provider', 24);
            $t->string('name', 60);
            $t->json('config')->nullable();
            // No foreign key: the credential row is deleted when the account is removed, and the log keeps its id.
            $t->uuid('credential_id');
            $t->json('uses')->nullable();
            $t->uuid('created_by');
            $t->uuid('connected_by')->nullable();
            $t->timestampTz('connected_at')->nullable();
            $t->uuid('removed_by')->nullable();
            $t->timestampTz('removed_at')->nullable();
            $t->timestampsTz();
            $t->index(['organization_id', 'removed_at'], 'org_accounts_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_accounts');
    }
};
