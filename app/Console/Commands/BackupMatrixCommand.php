<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupPlans;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\BackupStore;
use App\Services\Backup\MatrixBackup;
use Illuminate\Console\Command;

/**
 * Backup of the chat server's databases. `backup:matrix` writes one backup and checks it. It uses
 * pg_dump when the program is in the container, else it streams each table through PHP in bounded
 * batches. A run that stopped continues in the same folder.
 */
class BackupMatrixCommand extends Command
{
    protected $signature = 'backup:matrix {--method= : pg_dump or php (default from BACKUP_MATRIX_METHOD, else automatic)} {--keep= : Backups to keep (default from BACKUP_MATRIX_KEEP, else as many hours as the disk holds well, at most 48)}';

    protected $description = 'Back up the chat server databases with a checked manifest';

    public function handle(MatrixBackup $matrix, BackupStore $store, BackupRequests $requests): int
    {
        $sources = $matrix->sources();
        if ($sources['present'] === []) {
            $this->info('No chat database on this node. Nothing to back up.');
            $requests->nothing('matrix');

            return self::SUCCESS;
        }
        $dir = $store->open('matrix');
        [$event, $asked] = $requests->starts('matrix');
        $this->line('Method: '.($this->option('method') ?: config('backup.matrix.method')).', pg_dump '.($matrix->pgDump() ? 'found' : 'not found').'. Folder: '.$dir);
        try {
            $m = $matrix->dump($dir, $sources['present'], fn (string $line) => $this->line('  '.$line), $this->option('method') ?: null, $sources['absent']);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            $this->line('The folder is kept. The next run continues from it.');
            $requests->finished($event, basename($dir), 0, [mb_substr($e->getMessage(), 0, 300)], $asked, 'matrix');
            \App\Services\Backup\BackupAlerts::report('make', 'matrix', basename($dir)); // Work row W-0920

            return self::FAILURE;
        }
        $this->info('Wrote '.count($m['databases']).' databases, '.count($m['files']).' files.'.($m['absent'] ? ' Not on this server: '.implode(', ', $m['absent']).'.' : ''));
        $problems = $store->check($dir);
        $requests->finished($event, basename($dir), $store->bytes($dir), $problems, $asked, 'matrix');
        foreach ($problems as $p) {
            $this->error($p);
        }
        if ($problems) {
            \App\Services\Backup\BackupAlerts::report('check', 'matrix', basename($dir)); // Work row W-0920

            return self::FAILURE;
        }
        $this->info('Check passed: every file matches its hash.');
        $gone = $store->prune('matrix', (int) ($this->option('keep') ?: app(BackupPlans::class)->keepHere('matrix') ?: config('backup.keep.matrix') ?: $store->keepHourly($dir)));
        $gone && $this->line("Removed $gone old backups.");

        return self::SUCCESS;
    }
}
