<?php

use App\Support\HostCapacity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling floor-vote-closing (2026-12-19): a floor vote closes at a set time.
 *
 *   1. constitutional_settings.floor_vote_hours: the amendable setting, the hours a floor vote
 *      stays open. Empty by design: a place that never amended it reads its parent, and with no
 *      value in the chain the code default applies (ChamberVoteService::CLOSING_DEFAULT_HOURS, 24).
 *      The range 1 to 168 is ConstitutionalValidator::SETTING_BOUNDS.
 *   2. clocks: the registry row CLK-23 (Floor Vote Closing). Definition data, the same on every
 *      box, so a migration seeds it, as 2026_09_14_120000 seeds CLK-22.
 *   3. An index on the open votes by closing time. The clock reads the due votes through it
 *      (CloseDueChamberVotesJob). Partial: it holds only the open votes, so it stays small.
 *   4. The open floor votes that have no closing time get the default from their opening time.
 *      A vote whose time is then already past closes at the next sweep of the clock, by the
 *      rule of all serving members.
 *
 * THE ETL PARADIGM. Step 4 is bounded and resumable: a roster of ids is read in chunks through
 * the new index, each chunk is one committed update, and each chunk logs its count. The file
 * runs outside one wrapping transaction so that a stop costs one chunk. Every step may run
 * again: the column and the index are made only when missing, the registry row is an upsert,
 * and step 4 touches only the votes that still have no closing time.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const DEFAULT_HOURS = 24;

    public function up(): void
    {
        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'floor_vote_hours')) {
            Schema::table('constitutional_settings', function (Blueprint $table) {
                $table->smallInteger('floor_vote_hours')->nullable();
            });
        }

        if (Schema::hasTable('clocks')) {
            DB::table('clocks')->upsert(
                [[
                    'id'             => 'CLK-23',
                    'name'           => 'Floor Vote Closing',
                    'type'           => 'countdown',
                    'default_value'  => json_encode([
                        'value'       => self::DEFAULT_HOURS,
                        'unit'        => 'hours',
                        'setting_key' => 'floor_vote_hours',
                        'mode'        => 'amendable',
                    ]),
                    'amendable'      => true,
                    'fires_workflow' => 'WF-LEG-06 vote close',
                    'basis'          => 'Art. II §2 · as implemented',
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]],
                ['id'],
                ['name', 'type', 'default_value', 'amendable', 'fires_workflow', 'basis', 'updated_at']
            );
        }

        if (! Schema::hasTable('chamber_votes')) {
            return;
        }

        $pgsql = DB::connection()->getDriverName() === 'pgsql';

        // CONCURRENTLY: the index is built with no lock against writes to the votes table.
        DB::statement('CREATE INDEX '.($pgsql ? 'CONCURRENTLY ' : '').'IF NOT EXISTS chamber_votes_open_closes_at_idx '
            ."ON chamber_votes (closes_at, id) WHERE status = 'open'");

        $chunk = HostCapacity::sweepChunk();
        $set = $pgsql
            ? "opened_at + interval '".self::DEFAULT_HOURS." hours'"
            : "datetime(opened_at, '+".self::DEFAULT_HOURS." hours')";
        $done = 0;
        $started = microtime(true);

        while (true) {
            $ids = DB::table('chamber_votes')
                ->where('status', 'open')
                ->whereNull('closes_at')
                ->where('body_type', 'legislature')
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $done += DB::table('chamber_votes')->whereIn('id', $ids)->whereNull('closes_at')
                ->update(['closes_at' => DB::raw($set)]);

            Log::info('floor_vote_closing_time: open floor votes given the default closing time', [
                'done'    => $done,
                'chunk'   => count($ids),
                'seconds' => round(microtime(true) - $started, 1),
            ]);
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS chamber_votes_open_closes_at_idx');

        if (Schema::hasTable('clocks')) {
            DB::table('clocks')->where('id', 'CLK-23')->delete();
        }

        if (Schema::hasColumn('constitutional_settings', 'floor_vote_hours')) {
            Schema::table('constitutional_settings', function (Blueprint $table) {
                $table->dropColumn('floor_vote_hours');
            });
        }
    }
};
