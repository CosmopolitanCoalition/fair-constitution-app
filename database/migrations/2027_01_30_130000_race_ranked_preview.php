<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0759: the last daily preview that was shown for a race (date, ballots, quota, first choices).
 *
 * The next preview is held back until enough new ballots are in since this one. The value is on
 * the race and not only in the cache, because a cleared cache must not let a preview through that
 * differs from the last one by a few ballots. A new empty column does no work on existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('election_races', 'ranked_preview')) {
            Schema::table('election_races', function (Blueprint $t) {
                $t->jsonb('ranked_preview')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('election_races', 'ranked_preview')) {
            Schema::table('election_races', function (Blueprint $t) {
                $t->dropColumn('ranked_preview');
            });
        }
    }
};
