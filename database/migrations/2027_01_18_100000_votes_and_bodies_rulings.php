<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator rulings of 2026-12-19, night, on votes and bodies (rubric vote-closing-committee-board,
 * speaker-early-close, committee-no-chair, waiting-question-timer).
 *
 *   constitutional_settings   four amendable settings, empty by design (a place inherits; the
 *                             defaults are in code): body_vote_hours, speaker_open_vote_power,
 *                             waiting_question_days, waiting_question_minority_pct.
 *   motions                   expires_at (the day a waiting question expires), put_demands (the
 *                             members who require that it be put), priority (its place in the
 *                             waiting pile), consolidated_into_id (the joined question), and
 *                             target_vote_id + target_closes_at (a motion that ends or moves an
 *                             open floor vote). The kind check takes 'end_vote' and 'move_vote';
 *                             the status check takes 'expired' and 'consolidated'.
 *   committee_meetings        chair_for_day_member_id: the member who presides for the day when
 *                             the chair and the alternate are absent.
 *   committee_attendance      a member of a committee marks presence for a day (new table).
 *   body_motions              closes_at: the closing time of a motion of an organization or a
 *                             household.
 *
 * THE COST, stated for a table of 3 million rows. No row of an existing table is read or written
 * by a column: each ADD COLUMN is nullable with no default, a change of the catalogue only. The two
 * checks are set NOT VALID, so no row is read; new and changed rows are checked. Each of the two
 * indexes is partial (waiting questions; open body motions) and is built CONCURRENTLY: one read
 * pass of its table (seconds on 3 million rows), no lock against writes, a small index.
 * Votes and questions already open get their closing time and their expiry day from the clock
 * (CloseDueChamberVotesJob, ExpireWaitingQuestionsJob), a bounded chunk at each sweep, not here.
 * Every step may run again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'body_vote_hours')) {
            Schema::table('constitutional_settings', function (Blueprint $table) {
                $table->smallInteger('body_vote_hours')->nullable();
                $table->smallInteger('speaker_open_vote_power')->nullable();
                $table->smallInteger('waiting_question_days')->nullable();
                $table->smallInteger('waiting_question_minority_pct')->nullable();
            });
        }

        if (Schema::hasTable('motions') && ! Schema::hasColumn('motions', 'expires_at')) {
            Schema::table('motions', function (Blueprint $table) {
                $table->timestampTz('expires_at')->nullable();
                $table->text('put_demands')->nullable();
                $table->integer('priority')->nullable();
                $table->uuid('consolidated_into_id')->nullable();
                $table->uuid('target_vote_id')->nullable();
                $table->timestampTz('target_closes_at')->nullable();
            });
        }

        if (Schema::hasTable('committee_meetings') && ! Schema::hasColumn('committee_meetings', 'chair_for_day_member_id')) {
            Schema::table('committee_meetings', function (Blueprint $table) {
                $table->uuid('chair_for_day_member_id')->nullable();
            });
        }

        if (Schema::hasTable('body_motions') && ! Schema::hasColumn('body_motions', 'closes_at')) {
            Schema::table('body_motions', function (Blueprint $table) {
                $table->timestampTz('closes_at')->nullable();
            });
        }

        if (! Schema::hasTable('committee_attendance')) {
            Schema::create('committee_attendance', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('committee_id');
                $table->uuid('member_id');
                $table->date('present_on');
                $table->timestampTz('created_at')->nullable();
                $table->unique(['committee_id', 'member_id', 'present_on'], 'committee_attendance_one_a_day');
            });
        }

        $pgsql = DB::getDriverName() === 'pgsql';
        $concurrently = $pgsql ? 'CONCURRENTLY ' : '';

        if (Schema::hasTable('motions')) {
            DB::statement("CREATE INDEX {$concurrently}IF NOT EXISTS motions_waiting_idx ON motions (expires_at, id) "
                ."WHERE status = 'submitted' AND vote_id IS NULL");
        }
        if (Schema::hasTable('body_motions')) {
            DB::statement("CREATE INDEX {$concurrently}IF NOT EXISTS body_motions_open_closes_at_idx ON body_motions (closes_at, id) "
                ."WHERE status = 'open'");
        }

        $this->motionChecks($pgsql);
    }

    /** The two closed lists of motions take the new values. Postgres only; replaced once. */
    private function motionChecks(bool $pgsql): void
    {
        if (! $pgsql || ! Schema::hasTable('motions')) {
            return;
        }
        DB::statement("SET lock_timeout = '5s'");
        try {
            $kind = DB::selectOne("SELECT pg_get_expr(conbin, conrelid) AS expression FROM pg_constraint
                WHERE conrelid = 'motions'::regclass AND conname = 'motions_kind_check'");
            if ($kind === null || ! str_contains((string) $kind->expression, 'move_vote')) {
                DB::statement('ALTER TABLE motions DROP CONSTRAINT IF EXISTS motions_kind_check');
                DB::statement("ALTER TABLE motions ADD CONSTRAINT motions_kind_check CHECK (kind IN ('procedural', 'referral', 'direct_to_floor', 'amendment', 'table', 'adjourn', 'replace_speaker', 'other', 'waive_reading', 'end_vote', 'move_vote')) NOT VALID");
            }
            $status = DB::selectOne("SELECT pg_get_expr(conbin, conrelid) AS expression FROM pg_constraint
                WHERE conrelid = 'motions'::regclass AND conname = 'motions_status_check'");
            if ($status === null || ! str_contains((string) $status->expression, 'consolidated')) {
                DB::statement('ALTER TABLE motions DROP CONSTRAINT IF EXISTS motions_status_check');
                DB::statement("ALTER TABLE motions ADD CONSTRAINT motions_status_check CHECK (status IN ('submitted', 'recognized', 'debated', 'voted', 'adopted', 'failed', 'withdrawn', 'expired', 'consolidated')) NOT VALID");
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // The closing times, the expiry days and the joined questions are part of the record. They stay.
    }
};
