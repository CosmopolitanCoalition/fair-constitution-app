<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling 2026-12-19 (rubric panel-votes-per-judge): each judge of a panel records a vote
 * on the judgment, and the app counts the votes.
 *
 * One row per judge and case. `outcome` is the outcome the judge votes for (a Verdict outcome).
 * A judge votes once: the unique rule on (case_id, judicial_seat_id) holds it.
 *
 * Cost: a new, empty table. No existing row of any table is read or written. A verdict recorded
 * before this day keeps its two typed counts on `verdicts`; it has no rows here, and the case page
 * shows the counts alone for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('judgment_votes')) {
            return;
        }
        Schema::create('judgment_votes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('case_id');
            $t->uuid('panel_id');
            $t->uuid('judicial_seat_id');
            $t->uuid('user_id')->nullable();
            $t->string('outcome', 20);
            $t->text('reason')->nullable();
            $t->timestampTz('voted_at');
            $t->timestampsTz();
            $t->unique(['case_id', 'judicial_seat_id'], 'judgment_votes_case_seat_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('judgment_votes');
    }
};
