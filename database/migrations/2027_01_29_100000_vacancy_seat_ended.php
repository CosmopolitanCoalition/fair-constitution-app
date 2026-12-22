<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0712, operator ruling 2026-12-20 (rubric zero-panel-seats-serving-members):
 * a vacancy of a panel seat closes when the panel seats of the chamber end at its general
 * election. The new status says so: 'seat_ended'. No existing row is read or changed
 * (NOT VALID); the rows hold one of the six earlier values already.
 *
 * Each statement is written out in full, so the two readers of the schema rules
 * (scripts/audit/schema_rules.py and tests/Feature/Flows/Concerns/BaselineTables.php) read the list.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE vacancies DROP CONSTRAINT IF EXISTS vacancies_status_check');
        DB::statement("ALTER TABLE vacancies ADD CONSTRAINT vacancies_status_check CHECK (status IN ('detected', 'declared', 'countback_running', 'filled', 'countback_failed', 'special_election_scheduled', 'seat_ended')) NOT VALID");
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE vacancies DROP CONSTRAINT IF EXISTS vacancies_status_check');
        DB::statement("ALTER TABLE vacancies ADD CONSTRAINT vacancies_status_check CHECK (status IN ('detected', 'declared', 'countback_running', 'filled', 'countback_failed', 'special_election_scheduled')) NOT VALID");
    }
};
