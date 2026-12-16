<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V2, lane people (W-0789, design S9.5; household ruling 2026-10-16). A household
 * person record: a person the head adds with a name only, with no email and no sign-in. The
 * record is owned by the household. It carries no voting or candidacy right, because those rights
 * attach to an account with confirmed residency, and a record has no account.
 *
 * The record is claimed later: by the person through a one-time link from the head
 * (claim_invite_id, a row in invites), or by an account the box owner offers it to, once that
 * person accepts the invitation (status 'offered' until then). A claimed
 * record is kept as history: status 'claimed', the account, the time and who claimed it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('households') || Schema::hasTable('household_person_records')) {
            return;
        }
        Schema::create('household_person_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('role', 8)->default('child'); // adult | child | guest
            $t->string('relationship', 60)->nullable();
            $t->boolean('is_minor')->default(true);
            $t->string('status', 10)->default('unclaimed'); // unclaimed | offered | claimed | removed
            $t->uuid('created_by');
            $t->uuid('claim_invite_id')->nullable(); // the open claim link, a row in invites
            $t->uuid('claimed_user_id')->nullable();
            $t->uuid('claimed_by')->nullable(); // the person themself, or the box owner
            $t->timestampTz('claimed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['household_id', 'status']);
            $t->index('claim_invite_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_person_records');
    }
};
