<?php

namespace App\Console\Commands;

use App\Services\Assistant\Voice\SpeechAccuracy;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\WyomingSpeech;
use Illuminate\Console\Command;

/**
 * W-0551 - `voice:measure-accuracy` measures how well speech to text hears the test phrases and
 * stores the result for the system page. With --make it first makes the missing test audio with
 * the node's own speech output. It shows each phrase as it ends, with the time so far.
 * Both services run on the CPU, so this runs on a small box too. It only takes longer there.
 */
class VoiceMeasureAccuracyCommand extends Command
{
    protected $signature = 'voice:measure-accuracy {--make : Make the missing test audio with the speech output first} {--dir= : The folder of phrases.json, if not the one in the repository}';

    protected $description = 'Measure the share of words speech to text hears right, from synthetic test phrases';

    public function handle(SpeechAccuracy $accuracy): int
    {
        if (! $accuracy->ready()) {
            $this->error('The table for the measurements is missing. Run the database update first: php artisan migrate');

            return self::FAILURE;
        }
        $dir = rtrim((string) ($this->option('dir') ?: $accuracy->dir()), '/\\');
        $start = microtime(true);
        try {
            if ($this->option('make')) {
                $tts = $this->laravel->bound(Synthesizer::class) ? $this->laravel->make(Synthesizer::class) : new WyomingSpeech;
                $made = $accuracy->make($tts, $dir);
                $this->line(sprintf('Made %d test %s with the speech output (%.1f s).', count($made), count($made) === 1 ? 'phrase' : 'phrases', microtime(true) - $start));
            }
            $stt = $this->laravel->bound(Transcriber::class) ? $this->laravel->make(Transcriber::class) : new WyomingSpeech;
            $total = count($accuracy->phrases($dir));
            $n = 0;
            $m = $accuracy->measure($stt, $dir, function (array $row) use (&$n, $total, $start) {
                $n++;
                $this->line(sprintf('[%d/%d] %s: %s (%.1f s so far)', $n, $total, $row['id'],
                    $row['failed'] ? 'could not be read. '.($row['why'] ?? '') : $row['errors'].' of '.$row['words'].' words wrong', microtime(true) - $start));
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($m['phrases'] === 0) {
            $this->error('No test audio was found. Run this again with --make to make it with the speech output.');

            return self::FAILURE;
        }
        if ($m['failed'] === $m['phrases']) {
            $this->error('Speech to text could not read any test phrase. Nothing was stored. Check that the speech to text service is running.');

            return self::FAILURE;
        }
        $accuracy->store($m, $stt->name());
        $this->info(sprintf('Speech accuracy: %.2f%% of %d words heard right in %d phrases.', $m['accuracy'], $m['words'], $m['phrases']));
        if ($m['skipped'] > 0) {
            $this->warn($m['skipped'].' phrases have no test audio yet. Run with --make to make it.');
        }
        if ($m['failed'] > 0) {
            $this->warn($m['failed'].' phrases could not be read. Their words count as wrong.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
