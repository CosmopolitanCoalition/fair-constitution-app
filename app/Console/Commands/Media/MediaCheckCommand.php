<?php

namespace App\Console\Commands\Media;

use App\Services\Media\MediaLibraryCheck;
use Illuminate\Console\Command;

/**
 * media:check (W-0448): reports which films and tracks are on the box.
 *
 *   media:check                         the quick check: one line per film that
 *                                       is not complete, then the totals
 *   media:check --all                   one line per film, complete or not
 *   media:check --json                  the same report as JSON
 *   media:check --deep                  read every file and compare its SHA-256
 *                                       with the record; a damaged file is
 *                                       marked and the next download fetches it
 *   media:check --deep --force          check files again that were checked
 *   media:check --write-manifest=FILE   write the file list (sizes and SHA-256)
 *                                       a download source can publish
 *
 * The full check works one file at a time and commits each result. A stop
 * costs one file; a later run skips the files already checked. It prints the
 * elapsed time and a time left that comes from the bytes read so far.
 *
 * The exit code is 1 when a file is missing or damaged, else 0.
 */
class MediaCheckCommand extends Command
{
    protected $signature = 'media:check
        {--subjects= : comma-separated subject folders (default: all)}
        {--all : list every film, not only the films with a problem}
        {--json : print the report as JSON}
        {--deep : read every file and compare its SHA-256 with the record}
        {--force : with --deep, check files again that were already checked}
        {--write-manifest= : write the file list a download source can publish to this file}';

    protected $description = 'Report which films and tracks of the video library are present, missing or damaged.';

    public function handle(MediaLibraryCheck $check): int
    {
        $subjects = array_values(array_filter(
            array_map('trim', explode(',', (string) ($this->option('subjects') ?? ''))),
            static fn (string $s): bool => $s !== ''
        ));
        $subjects = $subjects !== [] ? $subjects : null;

        if ($this->option('deep')) {
            $this->deep($check, $subjects);
        }

        $manifestFile = (string) ($this->option('write-manifest') ?? '');
        if ($manifestFile !== '') {
            $manifest = $check->manifest();
            if (@file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
                $this->error('Could not write '.$manifestFile);

                return self::FAILURE;
            }
            $this->info(sprintf('Wrote %d file(s) to %s.', count($manifest['files']), $manifestFile));
        }

        $report = $check->report($subjects);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->printReport($report);
        }

        $totals = $report['totals'];

        return ($totals['files_missing'] + $totals['files_damaged']) > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string>|null  $subjects
     */
    private function deep(MediaLibraryCheck $check, ?array $subjects): void
    {
        $todo = $check->deepPlan($subjects, (bool) $this->option('force'));
        $count = count($todo);
        $totalBytes = array_sum(array_column($todo, 'bytes'));

        if ($count === 0) {
            $this->info('Full check: every present file is already checked.');

            return;
        }

        $this->info(sprintf('Full check: %d file(s), %s to read.', $count, $this->humanBytes($totalBytes)));

        $started = microtime(true);
        $readBytes = 0;
        $bad = 0;

        foreach ($todo as $i => $file) {
            $result = $check->deepOne($file['dest']);
            $readBytes += $file['bytes'];
            $bad += $result === 'bad' ? 1 : 0;

            $elapsed = microtime(true) - $started;
            $rate = $elapsed > 0 ? $readBytes / $elapsed : 0;
            $left = $rate > 0 ? ($totalBytes - $readBytes) / $rate : null;

            $this->line(sprintf(
                '[%d/%d] %-8s %s  %s of %s  elapsed %s  left %s',
                $i + 1, $count, $result, $file['dest'],
                $this->humanBytes($readBytes), $this->humanBytes($totalBytes),
                $this->humanTime($elapsed),
                $left === null ? 'not known yet' : $this->humanTime($left)
            ));
        }

        $this->info(sprintf('Full check done: %d file(s) read, %d damaged.', $count, $bad));
    }

    /**
     * @param  array{recorded: bool, films: list<array<string, mixed>>, totals: array<string, int>}  $report
     */
    private function printReport(array $report): void
    {
        foreach ($report['films'] as $film) {
            if ($film['complete'] && ! $this->option('all')) {
                continue;
            }

            $this->line(sprintf(
                '%-9s %s  master %s  audio %d/%d  captions %d/%d',
                $film['complete'] ? 'complete' : 'NOT WHOLE',
                $film['subject'],
                $film['master'],
                $film['audio']['present'], $film['audio']['expected'],
                $film['captions']['present'], $film['captions']['expected']
            ));

            foreach (['audio', 'captions'] as $kind) {
                if ($film[$kind]['missing'] !== []) {
                    $this->line('            '.$kind.' missing: '.implode(', ', $film[$kind]['missing']));
                }
                if ($film[$kind]['damaged'] !== []) {
                    $this->line('            '.$kind.' damaged: '.implode(', ', $film[$kind]['damaged']));
                }
            }
        }

        $t = $report['totals'];
        $this->info(sprintf(
            'Films complete: %d of %d. Files present: %d of %d. Missing: %d. Damaged: %d.',
            $t['films_complete'], $t['films'], $t['files_present'], $t['files_expected'],
            $t['files_missing'], $t['files_damaged']
        ));

        if (! $report['recorded']) {
            $this->line('The integrity record does not exist yet (run the migrations). Sizes were not compared.');
        }
    }

    private function humanBytes(int|float $b): string
    {
        $b = (float) $b;
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($b >= 1024 && $i < count($units) - 1) {
            $b /= 1024;
            $i++;
        }

        return sprintf('%.1f %s', $b, $units[$i]);
    }

    private function humanTime(float $seconds): string
    {
        $s = (int) round($seconds);
        if ($s < 90) {
            return $s.' s';
        }
        $m = intdiv($s, 60);
        if ($m < 90) {
            return $m.' min';
        }

        return sprintf('%d h %d min', intdiv($m, 60), $m % 60);
    }
}
