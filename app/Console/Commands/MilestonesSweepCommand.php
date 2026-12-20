<?php

namespace App\Console\Commands;

use App\Domain\Milestones\PlaceMilestoneCatalog;
use App\Services\Milestones\EconomyAchievements;
use App\Services\Milestones\PlaceMilestoneSweep;
use App\Support\HostCapacity;
use Illuminate\Console\Command;

/**
 * Lane milestones (W-0706): award place milestones and personal economy achievements from
 * existing records. This is the backfill for past records and the nightly repair.
 *
 *   php artisan milestones:sweep                      every source of both kinds
 *   php artisan milestones:sweep --source=elections   one source
 *   php artisan milestones:sweep --max-batches=10     stop after 10 batches per source; the next run resumes
 *   php artisan milestones:sweep --fresh              forget saved cursors and read from the start
 *
 * It reads the small institutional tables (elections, legislatures, courts, budgets, stipend
 * runs, the published resident counts) and the economy records of accounts. It never reads a
 * table of people. Every batch is bounded, saves its cursor and prints elapsed time and an
 * estimate from the measured rate. Awards are idempotent, so a re-run writes nothing new.
 */
class MilestonesSweepCommand extends Command
{
    protected $signature = 'milestones:sweep
        {--source= : One source (place: elections, legislatures, judiciaries, judicial_seats, budgets, stipend_runs, resident_counts, revenue_streams, aid_requests; economy: tax_filings, help_answers, listings, trades_bought, trades_sold, joint_ledgers, work_postings, budget_votes)}
        {--batch= : Rows per batch (default: from the host)}
        {--max-batches= : Stop each source after this many batches; the next run resumes}
        {--fresh : Forget the saved cursors first}';

    protected $description = 'Award place milestones and personal economy achievements from existing records (bounded, resumable).';

    public function handle(PlaceMilestoneSweep $places, EconomyAchievements $economy): int
    {
        $batch = $this->batchSize();
        $max = $this->option('max-batches');
        $maxBatches = $max !== null && (int) $max > 0 ? (int) $max : null;

        $placeSources = PlaceMilestoneCatalog::SOURCES;
        $economySources = array_keys(EconomyAchievements::SOURCES);
        $only = (string) ($this->option('source') ?? '');
        if ($only !== '') {
            if (! in_array($only, $placeSources, true) && ! in_array($only, $economySources, true)) {
                $this->error("Unknown source [{$only}]. Place sources: ".implode(', ', $placeSources).'. Economy sources: '.implode(', ', $economySources).'.');

                return self::FAILURE;
            }
            $placeSources = in_array($only, $placeSources, true) ? [$only] : [];
            $economySources = in_array($only, $economySources, true) ? [$only] : [];
        }

        $this->info("milestones:sweep  batch={$batch}".($maxBatches !== null ? "  max-batches={$maxBatches}" : ''));
        $totalAwarded = 0;
        $unfinished = 0;

        foreach ($placeSources as $source) {
            if ($this->option('fresh')) {
                $places->resetCursor($source);
            }
            $r = $this->runOne('place', $source, $places->cursor($source), $places->countFor($source),
                fn (callable $progress) => $places->runSource($source, $batch, $maxBatches, $progress));
            $totalAwarded += $r['awarded'];
            $unfinished += $r['finished'] ? 0 : 1;
        }

        foreach ($economySources as $source) {
            if ($this->option('fresh')) {
                $economy->resetCursor($source);
            }
            $r = $this->runOne('economy', $source, $economy->cursor($source), null,
                fn (callable $progress) => $economy->runSource($source, $batch, $maxBatches, $progress));
            $totalAwarded += $r['awarded'];
            $unfinished += $r['finished'] ? 0 : 1;
        }

        $this->info("milestones:sweep done  awarded={$totalAwarded}".($unfinished > 0 ? "  sources left to resume={$unfinished}" : ''));

        return self::SUCCESS;
    }

    /** @return array{scanned: int, awarded: int, finished: bool} */
    private function runOne(string $kind, string $source, ?string $resume, ?int $total, callable $run): array
    {
        $started = microtime(true);
        $this->line(sprintf('  %s %s  total=%s%s', $kind, $source, $total === null ? 'n/a' : (string) $total, $resume !== null ? '  resume after '.$resume : ''));

        $r = $run(function (array $p) use ($started, $total): void {
            $elapsed = max(0.001, microtime(true) - $started);
            $rate = $p['scanned'] / $elapsed;
            $eta = 'n/a';
            if ($total !== null && $rate > 0) {
                $eta = '~'.$this->hms(max(0, $total - $p['scanned']) / $rate);
            }
            $this->line(sprintf('    +%-5d scanned=%-8d awarded=%-6d %.0f rows/s  elapsed=%s  eta=%s',
                $p['batch'], $p['scanned'], $p['awarded'], $rate, $this->hms($elapsed), $eta));
        });

        $this->line(sprintf('    %s  scanned=%d awarded=%d  elapsed=%s',
            $r['finished'] ? 'done' : 'paused (resume with the same command)', $r['scanned'], $r['awarded'], $this->hms(microtime(true) - $started)));

        return $r;
    }

    /** Rows per batch: --batch, then CGA_MLS_SWEEP_BATCH, then a size from the host lane width. */
    private function batchSize(): int
    {
        $opt = $this->option('batch');
        if ($opt !== null && (int) $opt > 0) {
            return (int) $opt;
        }
        $env = env('CGA_MLS_SWEEP_BATCH');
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
