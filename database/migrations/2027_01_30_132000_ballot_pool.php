<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0757: the waiting room of the ballots. A ballot that is cast waits here, closed. BallotBox::mix
 * moves the waiting ballots into `ballots` in groups of at least BallotBox::SMALLEST_CROWD, in the
 * order of their fingerprints and with new ids. The order of writing in `ballots` then says nothing
 * about who voted when.
 *
 *   sealed       the whole ballot row under the election key, all of one size.
 *   seek         a keyed value of the fingerprint, so that a receipt is found while the ballot waits.
 *                It does not show the fingerprint. Null on a row that came from another box.
 *   cast_bucket  the hour, as on a ballot.
 *
 * No column names a voter or an envelope. Ballots cast before this change stay where they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ballot_pool')) {
            return;
        }
        Schema::create('ballot_pool', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id')->nullable()->index();
            $t->uuid('referendum_question_id')->nullable()->index();
            $t->text('sealed');
            $t->string('seek', 64)->nullable()->index();
            $t->timestampTz('cast_bucket');
            if (DB::getDriverName() === 'pgsql') {
                $t->foreign('race_id')->references('id')->on('election_races')->cascadeOnDelete();
                $t->foreign('referendum_question_id')->references('id')->on('referendum_questions')->restrictOnDelete();
            }
        });
    }

    public function down(): void
    {
        // The waiting ballots are votes. The table is not dropped while it holds one.
        if (Schema::hasTable('ballot_pool') && DB::table('ballot_pool')->exists()) {
            throw new RuntimeException('Ballots are waiting in ballot_pool. Close the open elections first.');
        }
        Schema::dropIfExists('ballot_pool');
    }
};
