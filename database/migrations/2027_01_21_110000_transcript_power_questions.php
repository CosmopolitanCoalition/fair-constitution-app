<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1076: a committee, a court and a public board decide on the power of their
 * presiding person to stop the transcript.
 *
 * transcript_power_questions: one row for each question a body decides: give the power, or take
 * it back. A committee and a public board decide by a vote of the body (vote_id names the vote).
 * A court decides by an order of the presiding judge of a seated panel (no vote; the judge is
 * named). The adopted row is the act that App\Services\Transcripts\TranscriptPower names in
 * transcript_off_powers.
 *
 * COST ON A LARGE BOX: one new, empty table. No existing row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('transcript_power_questions')) {
            return;
        }
        Schema::create('transcript_power_questions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('body_kind', 20);
            $t->uuid('body_id');
            $t->boolean('give');
            $t->uuid('vote_id')->nullable();
            $t->uuid('case_id')->nullable();
            $t->uuid('opened_by_user_id')->nullable();
            $t->string('status', 12)->default('open');
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->index(['body_kind', 'body_id', 'status'], 'transcript_power_questions_body_index');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE transcript_power_questions ADD CONSTRAINT transcript_power_questions_status_check CHECK (status IN ('open', 'adopted', 'failed'))");
            DB::statement("ALTER TABLE transcript_power_questions ADD CONSTRAINT transcript_power_questions_body_check CHECK (body_kind IN ('committee', 'court', 'board'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('transcript_power_questions');
    }
};
