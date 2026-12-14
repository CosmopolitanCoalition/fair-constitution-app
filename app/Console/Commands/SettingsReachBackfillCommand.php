<?php

namespace App\Console\Commands;

use App\Services\Settings\SettingReach;
use App\Support\HostCapacity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane settings-reach (W-0709): fill jurisdiction_own_settings for the past.
 *
 * The amendment path records a jurisdiction's own settings from now on. Before
 * that, the only record of who amended what is the setting_changes ledger. This
 * command reads that ledger in keyset chunks and records each (jurisdiction,
 * setting) pair as the jurisdiction's own, with the act of its latest change.
 *
 * Bounded: one chunk of ledger rows at a time, sized from the host
 * (HostCapacity::sweepChunk, or --chunk). It reads only the setting_changes
 * ledger and the small own-settings table. It never reads the jurisdictions
 * table or the constitutional_settings rows.
 *
 * Resumable: each chunk commits on its own and the cursor is saved after the
 * commit. A run that stops is continued by running the command again. --restart
 * starts from the first ledger row. The writes are idempotent.
 *
 * Visible: one line per chunk with rows done, the total, elapsed time and the
 * estimated time left. At the end it compares the pairs in the ledger with the
 * pairs recorded, and fails when a ledger pair is missing.
 *
 * What it cannot know: a value written to a jurisdiction's row without a
 * setting_changes row (for example a direct database edit, or a row copied from
 * an ancestor) leaves no record. Such a value is not counted as the place's own.
 * The command does not scan every settings row to guess.
 */
class SettingsReachBackfillCommand extends Command
{
    protected $signature = 'settings:reach-backfill
        {--chunk= : Ledger rows per chunk. Default: derived from host memory}
        {--restart : Start from the first ledger row}';

    protected $description = 'Record from the setting_changes ledger which settings each jurisdiction amended itself.';

    private const CURSOR_KEY = 'setting-reach:backfill-cursor';

    public function handle(): int
    {
        SettingReach::forgetActive();
        if (! SettingReach::active()) {
            $this->error('The table '.SettingReach::TABLE.' does not exist. Run the migrations first.');

            return self::FAILURE;
        }

        $chunk = (int) ($this->option('chunk') ?: HostCapacity::sweepChunk());
        $chunk = max(1, $chunk);

        if ($this->option('restart')) {
            Cache::forget(self::CURSOR_KEY);
        }
        $cursor = Cache::get(self::CURSOR_KEY);
        $after = is_array($cursor) ? $cursor : null;

        $total = (int) DB::table('setting_changes')->count();
        $done = $after === null ? 0 : (int) ($after['done'] ?? 0);
        $started = microtime(true);
        $doneAtStart = $done;
        $chunks = 0;

        $this->info("Ledger rows: {$total}. Chunk size: {$chunk}.".($after !== null ? " Continuing after row {$done}." : ''));

        while (true) {
            $query = DB::table('setting_changes')
                ->select(['id', 'jurisdiction_id', 'setting_key', 'law_id', 'applied_at', 'created_at'])
                ->orderBy('id')
                ->limit($chunk);
            if ($after !== null) {
                $query->where('id', '>', $after['id']);
            }
            $rows = $query->get();

            if ($rows->isEmpty()) {
                break;
            }

            DB::transaction(function () use ($rows) {
                $this->writeChunk($rows);
            });

            $done += $rows->count();
            $chunks++;
            $after = ['id' => (string) $rows->last()->id, 'done' => $done];
            Cache::forever(self::CURSOR_KEY, $after);

            $elapsed = microtime(true) - $started;
            $rate = ($done - $doneAtStart) / max($elapsed, 0.001);
            $left = $rate > 0 ? max(0, $total - $done) / $rate : 0;
            $this->line(sprintf(
                'Chunk %d: %d of %d ledger rows. Elapsed %.1f s. About %.1f s left.',
                $chunks, min($done, $total), $total, $elapsed, $left,
            ));
        }

        // The evidence: every ledger pair is recorded.
        $missing = DB::table('setting_changes as c')
            ->leftJoin(SettingReach::TABLE.' as o', function ($join) {
                $join->on('o.jurisdiction_id', '=', 'c.jurisdiction_id')
                    ->on('o.setting_key', '=', 'c.setting_key');
            })
            ->whereNull('o.id')
            ->count();

        if ($missing > 0) {
            $this->error("{$missing} ledger rows have no own-setting record. Run the command again.");

            return self::FAILURE;
        }

        Cache::forget(self::CURSOR_KEY);
        $this->info('Done. Every ledger pair is recorded as the jurisdiction\'s own setting.');
        $this->line('Values written without a ledger row cannot be known and are not counted as own.');

        return self::SUCCESS;
    }

    /**
     * Record the latest change per pair in this chunk. An existing record is
     * replaced only by a later change, so chunk order does not matter.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     */
    private function writeChunk($rows): void
    {
        $latest = [];
        foreach ($rows as $row) {
            $pair = $row->jurisdiction_id.'|'.$row->setting_key;
            $at = $this->moment($row->applied_at ?? $row->created_at);
            if (! isset($latest[$pair]) || $at > $latest[$pair]['at']) {
                $latest[$pair] = ['row' => $row, 'at' => $at];
            }
        }

        $now = now();
        $stamped = [];
        foreach ($latest as $item) {
            $row = $item['row'];
            $existing = DB::table(SettingReach::TABLE)
                ->where('jurisdiction_id', $row->jurisdiction_id)
                ->where('setting_key', $row->setting_key)
                ->first(['id', 'amended_at']);

            $at = $row->applied_at ?? $row->created_at;

            if ($existing === null) {
                DB::table(SettingReach::TABLE)->insert([
                    'id' => (string) Str::uuid(),
                    'jurisdiction_id' => $row->jurisdiction_id,
                    'setting_key' => $row->setting_key,
                    'law_id' => $row->law_id,
                    'setting_change_id' => $row->id,
                    'amended_at' => $at,
                    'source' => 'backfill',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif ($existing->amended_at === null || $item['at'] > $this->moment($existing->amended_at)) {
                DB::table(SettingReach::TABLE)->where('id', $existing->id)->update([
                    'law_id' => $row->law_id,
                    'setting_change_id' => $row->id,
                    'amended_at' => $at,
                    'updated_at' => $now,
                ]);
            } else {
                continue;
            }

            $stamped[(string) $row->jurisdiction_id] = true;
        }

        foreach (array_keys($stamped) as $jurisdictionId) {
            DB::afterCommit(fn () => SettingReach::bump($jurisdictionId));
        }
    }

    /** A timestamp as seconds since the epoch. An unknown time counts as the earliest. */
    private function moment(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        try {
            return \Illuminate\Support\Carbon::parse((string) $value)->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }
}
