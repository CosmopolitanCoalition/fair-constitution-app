<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0760: the grouped rankings of a count, published with the result, so that anybody can recount
 * the race from the published record alone (App\Services\Elections\PublishedCount).
 *
 *   tabulations.ballot_record   what a recount needs besides the rankings: the method, the people
 *                               counted, the people passed over, the tie seed, how many ballots and
 *                               groups there are, and the hash of the rankings.
 *   published_rankings          the rankings in parts. One line is "<how many ballots> <id>><id>>...".
 *
 * A count made before this change has neither. No row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tabulations', 'ballot_record')) {
            Schema::table('tabulations', function (Blueprint $t) {
                $t->jsonb('ballot_record')->nullable();
            });
        }
        if (! Schema::hasTable('published_rankings')) {
            Schema::create('published_rankings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('tabulation_id');
                $t->unsignedInteger('part_no');
                $t->text('lines');
                $t->timestampTz('created_at')->useCurrent();
                $t->unique(['tabulation_id', 'part_no']);
                if (DB::getDriverName() === 'pgsql') {
                    $t->foreign('tabulation_id')->references('id')->on('tabulations')->cascadeOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('published_rankings');
        if (Schema::hasColumn('tabulations', 'ballot_record')) {
            Schema::table('tabulations', function (Blueprint $t) {
                $t->dropColumn('ballot_record');
            });
        }
    }
};
