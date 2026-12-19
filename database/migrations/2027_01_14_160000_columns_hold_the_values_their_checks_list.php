<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lane R2 (schema rules): three columns hold every value their own CHECK lists.
 *
 * The baseline holds three varchar columns that are shorter than a value of their own value list,
 * so PostgreSQL refused a value its CHECK allows:
 *
 *   constitutional_settings.last_amendment_route  varchar(24); legislative_supermajority and
 *       constituent_supermajority are 25 characters. SettingAmendmentDoorService writes
 *       constituent_supermajority on every amendment that needs constituent consent
 *       (EnactmentService::applySettingChangeForKey), so no such amendment could be applied.
 *   opinion_law_links.relation                    varchar(12); distinguishes is 13 characters. The
 *       opinion form (OpinionRulingFiling) writes the relation the judge gives.
 *   judicial_seats.status                         varchar(16); removal_requested is 17 characters
 *       (JudicialSeat::STATUS_REMOVAL_REQUESTED; no code writes it today).
 *
 * The tests ran on sqlite tables, which held no length (found by the length class of
 * scripts/audit/schema_audit.py and by SchemaRulesValuesTest). Each column becomes varchar(32). No
 * value changes.
 *
 * Postgres only. The change is to the catalogue only: a longer varchar rewrites no row, and the CHECK
 * is dropped before and set again NOT VALID after, so no row is read (the rows already there passed
 * the same list). One transaction per column, so a CHECK is never absent for another session.
 * Rerunnable: a column that is wide already is left alone.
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
            if ($this->narrow('constitutional_settings', 'last_amendment_route')) {
                DB::transaction(function () {
                    DB::statement('ALTER TABLE constitutional_settings DROP CONSTRAINT IF EXISTS constitutional_settings_amendment_route_check');
                    DB::statement('ALTER TABLE constitutional_settings ALTER COLUMN last_amendment_route TYPE varchar(32)');
                    DB::statement("ALTER TABLE constitutional_settings ADD CONSTRAINT constitutional_settings_amendment_route_check CHECK (last_amendment_route IS NULL OR last_amendment_route IN ('legislative_supermajority', 'constituent_supermajority', 'population_supermajority')) NOT VALID");
                });
            }

            if ($this->narrow('opinion_law_links', 'relation')) {
                DB::transaction(function () {
                    DB::statement('ALTER TABLE opinion_law_links DROP CONSTRAINT IF EXISTS opinion_law_links_relation_check');
                    DB::statement('ALTER TABLE opinion_law_links ALTER COLUMN relation TYPE varchar(32)');
                    DB::statement("ALTER TABLE opinion_law_links ADD CONSTRAINT opinion_law_links_relation_check CHECK (relation IN ('cites', 'interprets', 'distinguishes', 'applies')) NOT VALID");
                });
            }

            if ($this->narrow('judicial_seats', 'status')) {
                DB::transaction(function () {
                    DB::statement('ALTER TABLE judicial_seats DROP CONSTRAINT IF EXISTS judicial_seats_status_check');
                    DB::statement('ALTER TABLE judicial_seats ALTER COLUMN status TYPE varchar(32)');
                    DB::statement("ALTER TABLE judicial_seats ADD CONSTRAINT judicial_seats_status_check CHECK (status IN ('vacant', 'nominated', 'seated', 'removal_requested', 'removed', 'term_ended', 'retired')) NOT VALID");
                });
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    /** True when the column is a varchar of fewer than 32 characters. */
    private function narrow(string $table, string $column): bool
    {
        $found = DB::selectOne(
            'SELECT character_maximum_length AS length
               FROM information_schema.columns
              WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );

        return $found !== null && $found->length !== null && (int) $found->length < 32;
    }

    public function down(): void
    {
        // A value already written can be longer than the old column: the columns stay wide.
    }
};
