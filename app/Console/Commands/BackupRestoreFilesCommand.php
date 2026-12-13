<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupStore;
use App\Services\Backup\FilesRestoreCheck;
use Illuminate\Console\Command;

/**
 * Restore check of a file backup. Every file is taken out of its archive into a scratch folder
 * and compared with the size and hash the backup recorded for it. The live file folders are not
 * touched. A stopped run continues one part behind.
 */
class BackupRestoreFilesCommand extends Command
{
    protected $signature = 'backup:restore-files {--from= : The backup folder (default: the newest file backup)}
        {--into= : The scratch folder. It must be empty and apart from the live files and the backups}
        {--keep : Leave the restored files in the scratch folder}';

    protected $description = 'Take a file backup out into a scratch folder and compare every file with its recorded hash';

    public function handle(FilesRestoreCheck $check, BackupStore $store): int
    {
        $dir = rtrim((string) ($this->option('from') ?: $store->newest('files') ?: ''), '/');
        if ($dir === '' || ! is_dir($dir)) {
            $this->error('No backup folder. Name one with --from.');

            return self::FAILURE;
        }
        $into = (string) ($this->option('into') ?: '');
        if ($into === '') {
            $this->error('Name a scratch folder with --into.');

            return self::FAILURE;
        }
        $this->line("Backup: $dir. Scratch folder: $into");
        try {
            $out = $check->run($dir, $into, (bool) $this->option('keep'), fn (string $line) => $this->line('  '.$line));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($out['problems'] as $p) {
            $this->error($p);
        }
        if ($out['problems']) {
            return self::FAILURE;
        }
        $this->info("Restore check passed: {$out['files']} files in {$out['parts']} parts, {$out['bytes']} bytes, each equal to its recorded hash."
            .($out['gone'] ? " {$out['gone']} files were gone before the backup read them." : ''));
        $this->option('keep') && $this->line("The files stay in $into.");

        return self::SUCCESS;
    }
}
