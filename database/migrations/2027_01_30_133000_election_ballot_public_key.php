<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0762: the public half of the ballot key of an election. A ballot is closed with this half when
 * it is cast. It closes and never opens. The half that opens stays wrapped in ballot_key_wrapped.
 *
 * An election that is open when this change arrives gets its public half from BallotBox::openVotes
 * (the minute run of ballots:mix). No row is changed here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('elections', 'ballot_public_key')) {
            Schema::table('elections', function (Blueprint $t) {
                $t->string('ballot_public_key', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('elections', 'ballot_public_key')) {
            Schema::table('elections', function (Blueprint $t) {
                $t->dropColumn('ballot_public_key');
            });
        }
    }
};
