<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave V, W-0720: the audit record of one organization.
 *
 * org_audit_entries names the entries of the audit chain (audit_log) that belong to one
 * organization, so the organization's record is read by its own index and never by a scan of the
 * chain. A row is written in the same transaction as the chain entry it names. The chain stays the
 * authority; this table is the list of where to look.
 *
 * The table is new and empty. The migration does no work on existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('org_audit_entries')) {
            return;
        }
        Schema::create('org_audit_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('audit_id')->nullable(); // the id of the audit_log entry
            $t->unsignedBigInteger('audit_seq')->nullable(); // its place in the chain
            $t->string('event', 64); // task_granted, task_revoked, credential_use_granted, credential_use_withdrawn
            $t->string('form', 24)->nullable(); // the form that filed it, when a form did
            $t->uuid('actor_user_id')->nullable();
            $t->uuid('subject_user_id')->nullable();
            $t->text('detail')->nullable(); // plain facts as JSON: the task, the credential's name. Never a secret.
            $t->timestampTz('occurred_at');
            $t->index(['organization_id', 'occurred_at'], 'org_audit_entries_org_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_audit_entries');
    }
};
