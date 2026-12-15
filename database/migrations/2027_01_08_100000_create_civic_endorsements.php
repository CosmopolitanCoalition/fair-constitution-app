<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane civic-endorse (W-0700, ruling policy-endorse = A): a person or an organization publicly
 * endorses a bill, a law, a referendum question, a petition or a chamber vote.
 *
 * civic_endorsements  one row per (subject, endorser). The endorsements table keeps the candidate
 *                     endorsements: its key is an election and a candidacy, both required, so a
 *                     subject that is not a candidate gets this table. The same two forms
 *                     (F-IND-025 and F-IND-026) write both tables.
 *
 * An endorsement is public speech. It is never read by a count, a quorum or a ballot.
 * A withdrawal keeps the row (withdrawn_at set, is_active false). Endorsing again reuses the row.
 *
 * A new table only. No existing table is changed. Every step is guarded, so a second run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('civic_endorsements')) {
            return;
        }

        Schema::create('civic_endorsements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // bill | law | referendum | petition | chamber_vote
            $t->string('subject_type', 16);
            $t->uuid('subject_id');
            // The place of the subject, kept so a list by place needs no join.
            $t->uuid('jurisdiction_id')->nullable();
            // user | organization
            $t->string('endorser_type', 16);
            $t->uuid('endorser_id');
            // The person who acted. For an organization this is the person with the acting right.
            $t->uuid('acted_by_user_id')->nullable();
            $t->text('statement')->nullable();
            $t->timestampTz('endorsed_at');
            $t->timestampTz('withdrawn_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();

            $t->unique(['subject_type', 'subject_id', 'endorser_type', 'endorser_id'], 'civic_endorsements_one_per_endorser');
            // The list of one subject, newest first.
            $t->index(['subject_type', 'subject_id', 'is_active', 'endorsed_at'], 'civic_endorsements_subject_list');
            // What one person or one organization endorses, newest first.
            $t->index(['endorser_type', 'endorser_id', 'is_active', 'endorsed_at'], 'civic_endorsements_endorser_list');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('civic_endorsements');
    }
};
