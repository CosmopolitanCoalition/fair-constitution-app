<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling 2026-12-19 (rubric bill-readings): "add that ... the speakers or the powers that
 * be running a meeting ... can move past steps or skip steps, or people could move to have their
 * readings waived". A bill gets readings.
 *
 *   bill_readings            one row for each reading of a bill that was settled: read, waived by
 *                            a motion of the body, moved past by the one who runs the sitting, or
 *                            carried (a bill that was in flight before readings existed).
 *   bill_reading_objections  a member's objection to moving past the next reading of a bill.
 *   constitutional_settings.bill_readings   the number of readings (1 to 3). Null: the place
 *                            inherits; the default in code is three.
 *   motions.kind             takes 'waive_reading': a member's motion to waive the next reading,
 *                            decided by the ordinary majority like every motion.
 *
 * BILLS IN FLIGHT continue from where they are, and they need no rows (operator's word 2026-12-19:
 * the faster way). This update records the moment readings began on the box: the key
 * bill_readings_began_at of instance_settings.setup_completion_notes, kept when already there.
 * BillReadings reads a bill from before that moment, with no row for a reading, as carried: the
 * first reading always, every reading when the bill is on the floor or closed. A bill not yet on
 * the floor meets its second and third reading on its way there. A real row always wins.
 *
 * The cost does not grow with the bills: no row of bills is read. Rerunnable. A box that ran the
 * first form of this update (one carried row for each reading of each bill) keeps those rows; the
 * update 2027_01_15_130000 gives that box its mark.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('bill_readings')) {
            Schema::create('bill_readings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('bill_id');
                $t->unsignedSmallInteger('reading_no');
                $t->string('status', 16);
                $t->uuid('by_member_id')->nullable();
                $t->uuid('motion_id')->nullable();
                $t->uuid('session_id')->nullable();
                $t->uuid('public_record_id')->nullable();
                $t->timestampTz('recorded_at');
                $t->timestampsTz();
                $t->unique(['bill_id', 'reading_no'], 'bill_readings_one_per_reading');
            });
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE bill_readings ADD CONSTRAINT bill_readings_status_check CHECK (status IN ('read', 'waived', 'passed_over', 'carried'))");
                DB::statement('ALTER TABLE bill_readings ADD CONSTRAINT bill_readings_reading_no_check CHECK (reading_no >= 1 AND reading_no <= 3)');
            }
        }
        if (! Schema::hasTable('bill_reading_objections')) {
            Schema::create('bill_reading_objections', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('bill_id');
                $t->unsignedSmallInteger('reading_no');
                $t->uuid('member_id');
                $t->timestampsTz();
                $t->unique(['bill_id', 'reading_no', 'member_id'], 'bill_reading_objections_one_per_member');
            });
        }
        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'bill_readings')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->unsignedSmallInteger('bill_readings')->nullable();
            });
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE constitutional_settings ADD CONSTRAINT constitutional_settings_bill_readings_range CHECK (bill_readings IS NULL OR (bill_readings >= 1 AND bill_readings <= 3))');
            }
        }
        $this->motionKind();
        // The moment readings began on this box. One read and one write of the one instance row.
        \App\Services\Legislature\BillReadings::reset();
        \App\Services\Legislature\BillReadings::markBegan();
    }

    /** The motion kind check takes 'waive_reading'. Postgres only; replaced once. */
    private function motionKind(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('motions')) {
            return;
        }
        DB::statement("SET lock_timeout = '5s'");
        try {
            $old = DB::selectOne("SELECT pg_get_expr(conbin, conrelid) AS expression FROM pg_constraint
                WHERE conrelid = 'motions'::regclass AND conname = 'motions_kind_check'");
            if ($old === null || ! str_contains((string) $old->expression, 'waive_reading')) {
                DB::statement('ALTER TABLE motions DROP CONSTRAINT IF EXISTS motions_kind_check');
                DB::statement("ALTER TABLE motions ADD CONSTRAINT motions_kind_check CHECK (kind IN ('procedural', 'referral', 'direct_to_floor', 'amendment', 'table', 'adjourn', 'replace_speaker', 'other', 'waive_reading')) NOT VALID");
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // The readings are part of the record of each bill. They stay.
    }
};
