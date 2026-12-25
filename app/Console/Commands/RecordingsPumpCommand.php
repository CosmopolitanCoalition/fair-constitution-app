<?php

namespace App\Console\Commands;

use App\Services\Recordings\MeetingRecordings;
use App\Services\Recordings\RecordingFiles;
use Illuminate\Console\Command;

/**
 * Work row W-1119, lane 3. Each minute: end the recordings whose meeting closed, whose room became encrypted or whose
 * device is silent, and queue again the work on the files of an ended recording whose message was lost. Once a day the
 * folders with no recording are removed. All are bounded batches.
 */
class RecordingsPumpCommand extends Command
{
    protected $signature = 'recordings:pump {--sweep : remove the folders with no recording now}';

    protected $description = 'End the recordings of ended meetings and queue again the work on their files';

    public function handle(MeetingRecordings $recordings, RecordingFiles $files): int
    {
        if (! $recordings->ready()) {
            return self::SUCCESS;
        }
        $this->info('Recordings ended: '.$recordings->closeEnded());
        $this->info('Recordings queued again: '.$recordings->requeue());
        if ($this->option('sweep') || now()->format('H:i') === '04:20') {
            $this->info('Folders removed: '.$files->sweep());
        }

        return self::SUCCESS;
    }
}
