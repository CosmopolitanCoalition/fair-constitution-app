<?php

namespace App\Services\Milestones;

use App\Domain\Milestones\PlaceMilestoneCatalog as Catalog;
use App\Services\LegitimacyService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane milestones (W-0706): the backfill and repair pass for place milestones.
 *
 * Each source is one small institutional table: elections, legislatures, courts, judge seats,
 * budgets, stipend runs, revenue streams, public requests for help, and the published resident counts. No source is a table of people.
 * The resident counts are the daily reach snapshots, which already hold no number below the
 * k-anonymity floor; this pass reads only rows at or above the floor and not suppressed.
 *
 * THE ETL RULES: each source is read by primary key in host-sized batches (id > cursor ORDER BY
 * id LIMIT n). The cursor is saved after every batch in achievement_sweep_cursors under the key
 * "MLS:<source>", so a stopped run resumes at the next batch. A finished source clears its
 * cursor, so the next run reads from the start: ids are random, and a kept high-water id would
 * skip new rows that sort below it. Every award is idempotent, so a re-read writes nothing.
 * Reading by id means rows arrive out of date order; an earlier date found later moves the
 * milestone's date back (PlaceMilestones::award).
 */
class PlaceMilestoneSweep
{
    public function __construct(private readonly PlaceMilestones $milestones)
    {
    }

    /** The cursor key of a source in achievement_sweep_cursors. */
    public static function cursorKey(string $source): string
    {
        return 'MLS:'.$source;
    }

    /**
     * A fresh query for one source. It selects k_id (the keyset id), jur (the place), ts (the
     * date of the event) and n (the resident count, resident_counts only).
     *
     * @return array{0: Builder, 1: string, 2: string}|null [query, keyset column, source table]
     */
    public function queryFor(string $source): ?array
    {
        return match ($source) {
            Catalog::SOURCE_ELECTIONS => Schema::hasTable('elections') ? [
                DB::table('elections')->whereNotNull('certified_at')->whereNull('deleted_at')
                    ->whereIn('kind', Catalog::PUBLIC_ELECTION_KINDS)
                    ->select('id as k_id', 'jurisdiction_id as jur', 'certified_at as ts'),
                'id', 'elections',
            ] : null,
            Catalog::SOURCE_LEGISLATURES => Schema::hasTable('legislatures') ? [
                DB::table('legislatures')->where('status', 'active')->whereNotNull('term_starts_on')->whereNull('deleted_at')
                    ->select('id as k_id', 'jurisdiction_id as jur', 'term_starts_on as ts'),
                'id', 'legislatures',
            ] : null,
            Catalog::SOURCE_JUDICIARIES => Schema::hasTable('judiciaries') ? [
                DB::table('judiciaries')->whereNotNull('created_at')->whereNull('deleted_at')
                    ->select('id as k_id', 'jurisdiction_id as jur', 'created_at as ts'),
                'id', 'judiciaries',
            ] : null,
            Catalog::SOURCE_JUDICIAL_SEATS => Schema::hasTable('judicial_seats') && Schema::hasTable('judiciaries') ? [
                DB::table('judicial_seats as js')->join('judiciaries as j', 'j.id', '=', 'js.judiciary_id')
                    ->where('js.status', 'seated')->whereNotNull('js.term_starts_on')->whereNull('js.deleted_at')
                    ->select('js.id as k_id', 'j.jurisdiction_id as jur', 'js.term_starts_on as ts'),
                'js.id', 'judicial_seats',
            ] : null,
            Catalog::SOURCE_BUDGETS => Schema::hasTable('budgets') ? [
                DB::table('budgets')->where('status', 'enacted')->whereNotNull('enacted_at')->whereNull('deleted_at')
                    ->select('id as k_id', 'jurisdiction_id as jur', 'enacted_at as ts'),
                'id', 'budgets',
            ] : null,
            Catalog::SOURCE_STIPEND_RUNS => Schema::hasTable('ubi_disbursements') ? [
                DB::table('ubi_disbursements')
                    ->select('id as k_id', 'jurisdiction_id as jur', 'ran_at as ts'),
                'id', 'ubi_disbursements',
            ] : null,
            Catalog::SOURCE_RESIDENT_COUNTS => Schema::hasTable('legitimacy_snapshots') ? [
                DB::table('legitimacy_snapshots')->where('suppressed', false)
                    ->whereNotNull('verified_residents')
                    ->where('verified_residents', '>=', LegitimacyService::K_ANON_FLOOR)
                    ->select('id as k_id', 'jurisdiction_id as jur', 'as_of_date as ts', 'verified_residents as n'),
                'id', 'legitimacy_snapshots',
            ] : null,
            // An enacted revenue act writes the stream as active under its act (FinanceActSchedules).
            Catalog::SOURCE_REVENUE_STREAMS => Schema::hasTable('revenue_streams') ? [
                DB::table('revenue_streams')->where('status', 'active')->whereNotNull('enacting_act_id')->whereNull('deleted_at')
                    ->select('id as k_id', 'jurisdiction_id as jur', 'created_at as ts'),
                'id', 'revenue_streams',
            ] : null,
            // Only a request its writer made public counts, so a private request never shows through
            // a milestone. The row names the place and the date. The person is not read.
            Catalog::SOURCE_AID_REQUESTS => Schema::hasTable('assistance_requests') ? [
                DB::table('assistance_requests')->where('status', 'resolved')->where('privacy', 'public')
                    ->whereNotNull('jurisdiction_id')->whereNull('deleted_at')
                    ->select('id as k_id', 'jurisdiction_id as jur', 'updated_at as ts'),
                'id', 'assistance_requests',
            ] : null,
            default => null,
        };
    }

    /**
     * Read one source in batches from its saved cursor and award what the rows prove.
     *
     * @param  int|null  $maxBatches  stop after this many batches (the cursor stays, so the next run resumes)
     * @param  callable(array{source:string,scanned:int,awarded:int,batch:int,cursor:?string}):void  $progress
     * @return array{scanned: int, awarded: int, finished: bool}
     */
    public function runSource(string $source, int $batch, ?int $maxBatches, callable $progress): array
    {
        $spec = $this->queryFor($source);
        if ($spec === null || ! PlaceMilestones::ready()) {
            return ['scanned' => 0, 'awarded' => 0, 'finished' => true];
        }
        [, $keyset, $table] = $spec;
        $keys = Catalog::forSource($source);
        $cursor = $this->cursor($source);
        $scanned = 0;
        $awarded = 0;
        $batches = 0;

        while (true) {
            if ($maxBatches !== null && $batches >= $maxBatches) {
                return ['scanned' => $scanned, 'awarded' => $awarded, 'finished' => false];
            }
            [$q] = $this->queryFor($source);
            $q->orderBy($keyset);
            if ($cursor !== null) {
                $q->where($keyset, '>', $cursor);
            }
            $rows = $q->limit($batch)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $batches++;

            $places = $rows->pluck('jur')->filter()->map(fn ($j) => (string) $j)->unique()->values()->all();
            $held = $this->milestones->held($places, $keys);

            foreach ($rows as $row) {
                $scanned++;
                $cursor = (string) $row->k_id;
                if ($row->jur === null || $row->ts === null) {
                    continue;
                }
                $jur = (string) $row->jur;
                $earns = $source === Catalog::SOURCE_RESIDENT_COUNTS
                    ? Catalog::forResidentCount((int) $row->n, LegitimacyService::K_ANON_FLOOR)
                    : $keys;
                foreach ($earns as $key) {
                    $slot = $jur.'|'.$key;
                    if (isset($held[$slot]) && ! Carbon::parse($row->ts)->lt(Carbon::parse($held[$slot]))) {
                        continue;
                    }
                    if ($this->milestones->award($jur, $key, (string) $row->ts, $table, (string) $row->k_id)) {
                        $awarded++;
                    }
                    if (! isset($held[$slot]) || Carbon::parse($row->ts)->lt(Carbon::parse($held[$slot]))) {
                        $held[$slot] = (string) $row->ts;
                    }
                }
            }

            // Save the cursor after every batch: a stop costs one batch.
            $this->saveCursor($source, $cursor);
            $progress(['source' => $source, 'scanned' => $scanned, 'awarded' => $awarded, 'batch' => $rows->count(), 'cursor' => $cursor]);

            if ($rows->count() < $batch) {
                break;
            }
        }

        // The source is read to the end: start from the beginning next time.
        $this->saveCursor($source, null);

        return ['scanned' => $scanned, 'awarded' => $awarded, 'finished' => true];
    }

    /** Rows the source matches, for an honest time estimate. Null when it cannot be counted. */
    public function countFor(string $source): ?int
    {
        $spec = $this->queryFor($source);
        if ($spec === null) {
            return null;
        }
        try {
            return (int) $spec[0]->reorder()->count($spec[1]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function cursor(string $source): ?string
    {
        if (! Schema::hasTable('achievement_sweep_cursors')) {
            return null;
        }
        $v = DB::table('achievement_sweep_cursors')->where('key', self::cursorKey($source))->value('cursor');

        return $v === null ? null : (string) $v;
    }

    public function resetCursor(string $source): void
    {
        $this->saveCursor($source, null);
    }

    private function saveCursor(string $source, ?string $cursor): void
    {
        if (! Schema::hasTable('achievement_sweep_cursors')) {
            return;
        }
        DB::table('achievement_sweep_cursors')->updateOrInsert(
            ['key' => self::cursorKey($source)],
            ['cursor' => $cursor, 'updated_at' => now()],
        );
    }
}
