<?php

namespace App\Console\Commands;

use App\Services\OutsideArchive\ArchiveFiles;
use App\Services\OutsideArchive\ArchiveReader;
use App\Services\OutsideArchive\OutsideArchive;
use Illuminate\Console\Command;

/**
 * W-1114. archive:read reads the export files that people sent, for a bounded time. The scheduler
 * runs it each minute while a file waits. With --sweep it removes the files nobody went on with.
 */
class ReadOutsideArchiveCommand extends Command
{
    protected $signature = 'archive:read {--sweep : Remove the export files nobody went on with}';

    protected $description = 'Read the export files of other platforms that wait, into the archive of their owner.';

    public function handle(ArchiveReader $reader, ArchiveFiles $files, OutsideArchive $archive): int
    {
        if (! $archive->ready()) {
            return self::SUCCESS;
        }
        if ($this->option('sweep')) {
            $this->info('Removed: '.$files->sweep());

            return self::SUCCESS;
        }
        $this->info('Runs: '.$reader->due(max(1, (int) config('outside_archive.run_seconds', 50))));

        return self::SUCCESS;
    }
}
