<?php

namespace App\Console\Commands;

use App\Models\Judiciary;
use App\Services\Judiciary\CourtChain;
use App\Support\HostCapacity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Court chain lane (W-0707). Set judiciaries.parent_judiciary_id on every
 * court: the court of the nearest ancestor jurisdiction with a seated court.
 *
 * Bounded, resumable and visible (the ETL paradigm):
 *   - courts are read in id order, one chunk at a time;
 *   - each court's walk is a few single-row reads (CourtChain, bounded steps);
 *   - after each chunk the last id is saved in court_chain_cursors, so a
 *     stopped run resumes after the last finished chunk;
 *   - each chunk prints the count, the changes, the rate, elapsed and ETA.
 *
 *   php artisan courts:link-parents                 resume, or start
 *   php artisan courts:link-parents --fresh         start again from the first court
 *   php artisan courts:link-parents --chunk=500     override the host-derived chunk
 *   php artisan courts:link-parents --max-chunks=3  stop after three chunks
 *
 * The chunk size derives from the host (HostCapacity), overridable with
 * CGA_COURT_CHAIN_CHUNK or --chunk.
 */
class CourtsLinkParentsCommand extends Command
{
    public const CURSOR_KEY = 'link_parents';

    protected $signature = 'courts:link-parents
        {--fresh : Start again from the first court}
        {--chunk= : Courts per chunk (default: host-derived)}
        {--max-chunks= : Stop after this many chunks (the run resumes next time)}';

    protected $description = 'Link each court to the court of its nearest ancestor jurisdiction with a seated court (bounded, resumable).';

    public function handle(): int
    {
        $chain = new CourtChain;

        if (! $chain->available() || ! Schema::hasTable('court_chain_cursors')) {
            $this->error('The court tables or the court_chain_cursors table are missing. Run the migrations first.');

            return self::FAILURE;
        }

        $chunk = $this->chunkSize();
        $maxChunks = $this->option('max-chunks') !== null ? max(1, (int) $this->option('max-chunks')) : null;

        if ($this->option('fresh')) {
            $this->saveCursor(null, 0, 0);
        }

        $state = DB::table('court_chain_cursors')->where('key', self::CURSOR_KEY)->first();
        $cursor = $state?->cursor !== null ? (string) $state->cursor : null;
        $scanned = (int) ($state->scanned ?? 0);
        $changed = (int) ($state->changed ?? 0);

        // One count of the remaining courts for the ETA. Never a fabricated bar.
        $remaining = Judiciary::query()
            ->when($cursor !== null, fn ($q) => $q->where('id', '>', $cursor))
            ->count();

        $this->info(sprintf('courts:link-parents  chunk=%d  remaining=%d%s', $chunk, $remaining, $cursor !== null ? '  resume after '.$cursor : ''));

        $started = microtime(true);
        $runScanned = 0;
        $chunks = 0;

        while (true) {
            $courts = Judiciary::query()
                ->when($cursor !== null, fn ($q) => $q->where('id', '>', $cursor))
                ->orderBy('id')
                ->limit($chunk)
                ->get(['id', 'jurisdiction_id', 'parent_judiciary_id', 'status']);

            if ($courts->isEmpty()) {
                $this->info(sprintf('done  scanned=%d changed=%d  elapsed=%s', $scanned, $changed, $this->hms(microtime(true) - $started)));
                // The pass is complete: the next run starts a new full pass.
                $this->saveCursor(null, 0, 0);

                return self::SUCCESS;
            }

            $chunkChanged = 0;

            foreach ($courts as $court) {
                $chunkChanged += $chain->link($court) ? 1 : 0;
            }

            $cursor = (string) $courts->last()->id;
            $scanned += $courts->count();
            $changed += $chunkChanged;
            $runScanned += $courts->count();
            $chunks++;

            // The chunk is done: save the place so a stop here costs nothing.
            $this->saveCursor($cursor, $scanned, $changed);

            $elapsed = max(0.001, microtime(true) - $started);
            $rate = $runScanned / $elapsed;
            $left = max(0, $remaining - $runScanned);
            $this->line(sprintf(
                '  +%-5d changed=%-5d scanned=%-8d %.0f courts/s  elapsed=%s  eta=%s',
                $courts->count(),
                $chunkChanged,
                $scanned,
                $rate,
                $this->hms($elapsed),
                $rate > 0 ? '~'.$this->hms($left / $rate) : 'n/a',
            ));

            if ($maxChunks !== null && $chunks >= $maxChunks) {
                $this->info(sprintf('stopped after %d chunk(s). Run again to continue after %s.', $chunks, $cursor));

                return self::SUCCESS;
            }
        }
    }

    private function saveCursor(?string $cursor, int $scanned, int $changed): void
    {
        DB::table('court_chain_cursors')->updateOrInsert(
            ['key' => self::CURSOR_KEY],
            ['cursor' => $cursor, 'scanned' => $scanned, 'changed' => $changed, 'updated_at' => now()],
        );
    }

    /**
     * Courts per chunk: --chunk, else CGA_COURT_CHAIN_CHUNK, else derived from
     * the host lane width, with a floor for a small box and a ceiling that
     * keeps one chunk short.
     */
    private function chunkSize(): int
    {
        $opt = $this->option('chunk');
        if ($opt !== null && (int) $opt > 0) {
            return (int) $opt;
        }

        $env = env('CGA_COURT_CHAIN_CHUNK');
        if ($env !== null && (int) $env > 0) {
            return (int) $env;
        }

        return (int) max(200, min(5000, HostCapacity::autoscaleWorkers() * 250));
    }

    private function hms(float $seconds): string
    {
        $s = (int) round($seconds);

        return sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
    }
}
