<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0712, operator ruling 2026-12-20 (rubric zero-panel-seats-serving-members):
 * a vacancy of a panel seat closes when the panel seats of the chamber end at its general
 * election. The new status says so: 'seat_ended'. No existing row is read or changed
 * (NOT VALID); the rows hold one of the six earlier values already.
 */
return new class extends Migration
{
    private const BEFORE = ['detected', 'declared', 'countback_running', 'filled', 'countback_failed', 'special_election_scheduled'];

    public function up(): void
    {
        $this->allow([...self::BEFORE, 'seat_ended']);
    }

    public function down(): void
    {
        $this->allow(self::BEFORE);
    }

    private function allow(array $values): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        $list = implode(', ', array_map(fn (string $v) => "'{$v}'", $values));
        DB::statement('ALTER TABLE vacancies DROP CONSTRAINT IF EXISTS vacancies_status_check');
        DB::statement("ALTER TABLE vacancies ADD CONSTRAINT vacancies_status_check CHECK (status IN ({$list})) NOT VALID");
    }
};
