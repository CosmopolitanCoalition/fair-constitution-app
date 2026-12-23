<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupKey;
use App\Services\Backup\BackupStore;
use App\Services\Backup\FilesRestoreCheck;
use Illuminate\Console\Command;

/**
 * Restore check of a file backup. Every file is taken out of its archive into a scratch folder
 * and compared with the size and hash the backup recorded for it. The live file folders are not
 * touched, unless --live is given: then each compared file goes into the file folder it came from,
 * and a file that is there already stays as it is. A stopped run continues one part behind.
 *
 * A sealed backup opens only with its key: the key of this box when it fits, else from --key-file or
 * from the prompt.
 */
class BackupRestoreFilesCommand extends Command
{
    use ReadsBackupKey;

    protected $signature = 'backup:restore-files {--from= : The backup folder (default: the newest file backup)}
        {--into= : The scratch folder. It must be empty and apart from the live files and the backups}
        {--keep : Leave the restored files in the scratch folder}
        {--live : Put the files that are absent into the file folders of this box}
        {--key-file= : A file that holds the backup key. It must be outside the backup folder}
        {--ask-key : Ask for the backup key at the prompt}
        {--unsealed : Accept an old backup that has no seal}';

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
        if ($this->option('live') && $this->option('keep')) {
            $this->error('Use --live or --keep, not both.');

            return self::FAILURE;
        }
        $key = $this->backupKey($dir, $store);
        if ($key === false) {
            return self::FAILURE;
        }
        $this->line("Backup: $dir. Scratch folder: $into");
        try {
            $out = $check->run($dir, $into, (bool) $this->option('keep'), fn (string $line) => $this->line('  '.$line), $key, (bool) $this->option('unsealed'), (bool) $this->option('live'));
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
        $this->option('live') && $this->line("Into the file folders of this box: {$out['placed']} files written, {$out['same']} were there already, {$out['kept']} left because another file has the name.");
        $this->option('keep') && $this->line("The files stay in $into.");

        return self::SUCCESS;
    }
}
