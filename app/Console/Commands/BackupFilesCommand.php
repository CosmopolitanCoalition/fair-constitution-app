<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupPlans;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\BackupStore;
use App\Services\Backup\FilesBackup;
use Illuminate\Console\Command;

/**
 * Backup of the folders that hold people's files. `backup:files` lists the files, archives them in
 * parts, and checks the result. A run that stopped continues in the same folder, one part behind.
 */
class BackupFilesCommand extends Command
{
    protected $signature = 'backup:files {--keep= : Backups to keep (default from BACKUP_FILES_KEEP, else 7)}';

    protected $description = 'Archive the file folders of real people with a checked manifest';

    public function handle(FilesBackup $files, BackupStore $store, BackupRequests $requests): int
    {
        $stores = $files->stores();
        if ($stores === []) {
            $this->info('No file folder on this node. Nothing to back up.');
            $requests->nothing('files');

            return self::SUCCESS;
        }
        $dir = $store->open('files');
        $store->ensure($dir);
        [$event, $asked] = $requests->starts('files');
        $this->line('Folders: '.implode(', ', array_keys($stores)).'. Part size: '.$store->partBytes($dir).' bytes. Folder: '.$dir);
        try {
            $m = $files->dump($dir, fn (string $line) => $this->line('  '.$line), $stores);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            $this->line('The folder is kept. The next run continues from it.');
            $requests->finished($event, basename($dir), 0, [mb_substr($e->getMessage(), 0, 300)], $asked, 'files');
            \App\Services\Backup\BackupAlerts::report('make', 'files', basename($dir)); // Work row W-0920

            return self::FAILURE;
        }
        $this->info("Wrote {$m['totals']['files']} files in {$m['totals']['parts']} parts, {$m['totals']['bytes']} bytes.".($m['totals']['gone'] ? " {$m['totals']['gone']} files were gone before they were read." : ''));
        $problems = $store->check($dir);
        $requests->finished($event, basename($dir), $store->bytes($dir), $problems, $asked, 'files');
        foreach ($problems as $p) {
            $this->error($p);
        }
        if ($problems) {
            \App\Services\Backup\BackupAlerts::report('check', 'files', basename($dir)); // Work row W-0920

            return self::FAILURE;
        }
        $this->info('Check passed: every file matches its hash.');
        $gone = $store->prune('files', (int) ($this->option('keep') ?: app(BackupPlans::class)->keepHere('files') ?: config('backup.keep.files', 7)));
        $gone && $this->line("Removed $gone old backups.");

        return self::SUCCESS;
    }
}
