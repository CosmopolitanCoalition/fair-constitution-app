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
 * BILLS IN FLIGHT continue from where they are. A bill introduced before this change has its first
 * reading carried. A bill already on the floor, or closed, has every reading carried. A bill not
 * yet on the floor meets its second and third reading on its way there.
 *
 * Bounded and rerunnable: the bills are read in id order, CHUNK at a time, each chunk one insert
 * that skips a reading already recorded. A stop in the middle costs one chunk.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const CHUNK = 500;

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
        $this->carry();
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

    /** The readings of the bills that were in flight, a chunk of bills at a time. */
    private function carry(): void
    {
        if (! Schema::hasTable('bills')) {
            return;
        }
        $past = ['on_floor', 'passed', 'failed', 'enacted', 'withdrawn'];
        if (DB::getDriverName() === 'pgsql') {
            $this->carryByPages($past);

            return;
        }
        $after = null;
        do {
            $bills = DB::table('bills')->when($after !== null, fn ($q) => $q->where('id', '>', $after))
                ->orderBy('id')->limit(self::CHUNK)->get(['id', 'status', 'introduced_at', 'created_at']);
            $rows = [];
            foreach ($bills as $b) {
                $at = $b->introduced_at ?? $b->created_at ?? now();
                foreach (in_array($b->status, $past, true) ? [1, 2, 3] : [1] as $no) {
                    $rows[] = ['id' => (string) \Illuminate\Support\Str::uuid(), 'bill_id' => $b->id, 'reading_no' => $no, 'status' => 'carried',
                        'recorded_at' => $at, 'created_at' => now(), 'updated_at' => now()];
                }
                $after = $b->id;
            }
            if ($rows !== []) {
                DB::table('bill_readings')->insertOrIgnore($rows);
            }
        } while ($bills->count() === self::CHUNK);
    }

    /**
     * PostgreSQL: the bills are read in the order they lie on the disk, a range of table pages at a
     * time, and each range is one insert that the database does by itself. An id is a random value,
     * so a walk in id order reads one page from the disk for each bill; on a box with 2.7 million
     * bills on a spinning disk that walk ran for hours (Defiant, 2026-12-19). Each range commits by
     * itself and skips a reading already recorded, so a stop costs one range and a second run is safe.
     */
    private function carryByPages(array $past): void
    {
        $pages = (int) DB::selectOne("SELECT pg_relation_size('bills') / current_setting('block_size')::int AS p")->p;
        $step = max(256, (int) env('BILL_READINGS_PAGES', 2048));
        $list = "'".implode("','", $past)."'";
        $started = microtime(true);
        for ($from = 0; $from <= $pages; $from += $step) {
            $to = $from + $step;
            $n = DB::affectingStatement(
                "INSERT INTO bill_readings (id, bill_id, reading_no, status, recorded_at, created_at, updated_at)
                 SELECT gen_random_uuid(), b.id, n.no, 'carried', COALESCE(b.introduced_at, b.created_at, now()), now(), now()
                   FROM bills b CROSS JOIN generate_series(1, 3) AS n(no)
                  WHERE b.ctid >= '({$from},0)'::tid AND b.ctid < '({$to},0)'::tid
                    AND (n.no = 1 OR b.status IN ({$list}))
                 ON CONFLICT (bill_id, reading_no) DO NOTHING"
            );
            echo sprintf("  bill readings: pages %d to %d of %d, %d rows, %d s\n", $from, min($to, $pages), $pages, $n, (int) (microtime(true) - $started));
        }
    }

    public function down(): void
    {
        // The readings are part of the record of each bill. They stay.
    }
};
