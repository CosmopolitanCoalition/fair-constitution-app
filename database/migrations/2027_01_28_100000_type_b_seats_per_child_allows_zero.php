<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0712 (operator ruling C5): a place may hold no Type B seats. The value 0 of
 * type_b_seats_per_child is written only by the two-door amendment
 * (ConstitutionalValidator::checkSettingChange refuses it without the consent of the
 * constituent places). The check of 2026-07-29 allowed 2 to 5 only; this one allows 0 too.
 *
 * NOT VALID: every existing row passed the narrower check, so no row is read here. The
 * check binds every later write.
 */
return new class extends Migration
{
    private const CONSTRAINT = 'constitutional_settings_type_b_seats_per_child_range';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE constitutional_settings DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::statement(
            'ALTER TABLE constitutional_settings ADD CONSTRAINT '.self::CONSTRAINT.' CHECK ('
            .'type_b_seats_per_child IS NULL OR type_b_seats_per_child = 0 '
            .'OR (type_b_seats_per_child >= 2 AND type_b_seats_per_child <= 5)) NOT VALID'
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE constitutional_settings DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::statement(
            'ALTER TABLE constitutional_settings ADD CONSTRAINT '.self::CONSTRAINT.' CHECK ('
            .'type_b_seats_per_child IS NULL '
            .'OR (type_b_seats_per_child >= 2 AND type_b_seats_per_child <= 5)) NOT VALID'
        );
    }
};
