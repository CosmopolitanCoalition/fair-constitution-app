<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupKey;
use App\Services\Backup\BackupStore;
use App\Services\Backup\MatrixRestore;
use Illuminate\Console\Command;

/**
 * Restore check of a chat backup (W-0511). Each chat database goes into a new scratch database, and
 * the rows of every table are counted and compared with the counts of the backup. The live chat
 * databases are not written.
 */
class BackupRestoreMatrixCommand extends Command
{
    use ReadsBackupKey;

    protected $signature = 'backup:restore-matrix {--from= : The backup folder (default: the newest chat backup)}
        {--into=chat_restore : The start of the name of each scratch database}
        {--fresh : Empty the scratch databases of an earlier restore first} {--drop : Remove the scratch databases after the count}
        {--key-file= : A file that holds the backup key. It must be outside the backup folder}
        {--ask-key : Ask for the backup key at the prompt}
        {--unsealed : Accept an old backup that has no seal}';

    protected $description = 'Restore a chat backup into scratch databases and compare every row count';

    public function handle(MatrixRestore $restore, BackupStore $store): int
    {
        $dir = rtrim((string) ($this->option('from') ?: $store->newest('matrix') ?: ''), '/');
        if ($dir === '' || ! is_dir($dir)) {
            $this->error('No backup folder. Name one with --from.');

            return self::FAILURE;
        }
        $key = $this->backupKey($dir, $store);
        if ($key === false) {
            return self::FAILURE;
        }
        $this->line("Backup: $dir");
        try {
            $out = $restore->run($dir, (string) $this->option('into'), $key, (bool) $this->option('fresh'), (bool) $this->option('unsealed'), fn (string $line) => $this->line('  '.$line));
            foreach ($out['databases'] as $db => $info) {
                $this->line(sprintf('  %s in %s: %d tables, %d rows in the backup, %d in the scratch database', $db, $info['into'], count($info['tables']),
                    array_sum(array_column($info['tables'], 'want')), array_sum(array_column($info['tables'], 'loaded'))));
            }
            if ($this->option('drop')) {
                $restore->drop($out);
                $this->line('Removed the scratch databases.');
            }
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($out['problems'] as $p) {
            $this->error($p);
        }
        $out['problems'] || $this->info('Restore check passed: every table has the row count the backup names.');

        return $out['problems'] ? self::FAILURE : self::SUCCESS;
    }
}
