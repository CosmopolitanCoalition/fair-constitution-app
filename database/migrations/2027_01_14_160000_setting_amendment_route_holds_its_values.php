<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lane R2 (schema rules): a setting amendment through the constituent door can be recorded.
 *
 * EnactmentService::applySettingChangeForKey writes the route of an amendment to
 * constitutional_settings.last_amendment_route. The CHECK of the column lists three routes:
 * legislative_supermajority (25 characters), constituent_supermajority (25) and
 * population_supermajority (24). The baseline holds the column as varchar(24), so PostgreSQL
 * refused the two longer routes that its own CHECK lists. SettingAmendmentDoorService writes
 * constituent_supermajority on every amendment that needs constituent consent, so no such amendment
 * could be applied. The tests ran on sqlite tables, which do not hold a length (found by the length
 * class of scripts/audit/schema_audit.py). This makes the column varchar(32). No value changes.
 *
 * Postgres only. The change is to the catalogue only: a longer varchar rewrites no row, and the CHECK
 * is set again NOT VALID, so no row is read (the rows already there passed the same list). One
 * transaction, so the CHECK is never absent. Rerunnable: nothing runs when the column is wide.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $length = DB::selectOne(
            "SELECT character_maximum_length AS length
               FROM information_schema.columns
              WHERE table_schema = current_schema()
                AND table_name = 'constitutional_settings'
                AND column_name = 'last_amendment_route'"
        );

        if ($length === null || $length->length === null || (int) $length->length >= 32) {
            return;
        }

        DB::statement("SET lock_timeout = '5s'");

        try {
            DB::transaction(function () {
                DB::statement('ALTER TABLE constitutional_settings DROP CONSTRAINT IF EXISTS constitutional_settings_amendment_route_check');
                DB::statement('ALTER TABLE constitutional_settings ALTER COLUMN last_amendment_route TYPE varchar(32)');
                DB::statement("ALTER TABLE constitutional_settings ADD CONSTRAINT constitutional_settings_amendment_route_check CHECK (last_amendment_route IS NULL OR last_amendment_route IN ('legislative_supermajority', 'constituent_supermajority', 'population_supermajority')) NOT VALID");
            });
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // A route already written is longer than the old column: the column stays wide.
    }
};
