<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator answers of 2026-12-19, night (rubric juror-no-vote and barred-appeal-record; rows
 * W-1007 and W-1009).
 *
 *   1. juries.vote_due_at: the time the judge sets for the jury to vote. Empty until a judge sets
 *      one. After that time a seated juror with no vote makes the jury count as not in agreement
 *      (App\Services\Judiciary\JuryVotes).
 *   2. cases.status takes one more value, verdict_stands: the first case when its appeal ended
 *      with the verdict in force (the appeal was barred, or it affirmed the verdict).
 *
 * COST ON A LARGE BOX (3 million rows in a table): no existing row of any table is read or
 * written. Step 1 adds a nullable column with no default: PostgreSQL changes the catalogue only,
 * in milliseconds, at any table size. Step 2 replaces one check NOT VALID: the catalogue changes
 * and no row is scanned (every existing value is still in the list). A case whose appeal ended
 * before this change keeps the status appealed; no row is rewritten. Each step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('juries') && ! Schema::hasColumn('juries', 'vote_due_at')) {
            Schema::table('juries', function (Blueprint $t) {
                $t->timestampTz('vote_due_at')->nullable();
            });
        }

        if (Schema::hasTable('cases') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cases DROP CONSTRAINT IF EXISTS cases_status_check');
            DB::statement("ALTER TABLE cases ADD CONSTRAINT cases_status_check CHECK (status IN ('filed', 'accepted', 'paneled', 'jury_empaneled', 'heard', 'deliberation', 'decided', 'sentenced', 'closed', 'dismissed', 'appealed', 'verdict_stands')) NOT VALID");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cases') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cases DROP CONSTRAINT IF EXISTS cases_status_check');
            DB::statement("ALTER TABLE cases ADD CONSTRAINT cases_status_check CHECK (status IN ('filed', 'accepted', 'paneled', 'jury_empaneled', 'heard', 'deliberation', 'decided', 'sentenced', 'closed', 'dismissed', 'appealed')) NOT VALID");
        }

        if (Schema::hasColumn('juries', 'vote_due_at')) {
            Schema::table('juries', function (Blueprint $t) {
                $t->dropColumn('vote_due_at');
            });
        }
    }
};
