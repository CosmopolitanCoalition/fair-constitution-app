<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane exec-articles (W-0686): one row per proposed alteration of an elected
 * executive office.
 *
 * The constituent vote (multi_jurisdiction_votes, kind exec_office_alter) has
 * no payload column, so the change the constituents vote on lives here. When
 * the vote passes, the change is applied through the same path a conversion
 * uses: an executive election for the new shape. The office takes the new
 * type and seat count when that election is certified. A failed vote changes
 * nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('executive_alterations')) {
            return;
        }

        Schema::create('executive_alterations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('executive_id');
            $t->uuid('legislature_id');
            // The constituent vote. One alteration per vote.
            $t->uuid('process_id')->nullable()->unique();
            $t->uuid('proposed_by_member_id')->nullable();
            // The shape the office takes: committee or individual, and its seat count.
            $t->string('target_type', 16);
            $t->unsignedSmallInteger('member_count');
            // The shape the office had when the alteration was proposed.
            $t->string('prior_type', 16)->nullable();
            // open, scheduled (vote passed, election scheduled), waiting (vote passed,
            // an office election with another shape is already pending), failed.
            $t->string('status', 12)->default('open');
            $t->uuid('election_id')->nullable();
            $t->text('note')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->index(['executive_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('executive_alterations');
    }
};
