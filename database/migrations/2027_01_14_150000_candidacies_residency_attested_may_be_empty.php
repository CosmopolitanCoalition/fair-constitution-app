<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A candidacy in an organization's board race can be written.
 *
 * CandidacyRegistration writes residency_attested_at = null for an organization race: the person
 * stands as a member or worker of the organization, and attests no residency. The baseline holds
 * the column NOT NULL, so PostgreSQL refused every such candidacy and no board race could have a
 * candidate. The tests ran on sqlite tables without the rule (found while the board election guide
 * was built, 2026-12-19). This lets the column be empty. A public race still writes the time.
 *
 * Postgres only. The change is to the catalogue only: no row is read or rewritten. Rerunnable.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET lock_timeout = '5s'");

        try {
            DB::statement('ALTER TABLE candidacies ALTER COLUMN residency_attested_at DROP NOT NULL');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // A board candidacy already written keeps its empty value; the column stays open.
    }
};
