<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupKey;
use App\Services\Backup\BackupStore;
use App\Services\Backup\DatabasePlan;
use App\Services\Backup\DatabaseRestore;
use Illuminate\Console\Command;

/**
 * Restore of a whole-database backup into a new scratch database, with a row count of every table
 * (W-0513). The live database is not written. `--test` is the monthly test: it restores the newest
 * backup, records the result for the Backups page, and removes the scratch database.
 */
class BackupRestoreDatabaseCommand extends Command
{
    use ReadsBackupKey;

    protected $signature = 'backup:restore-database {--from= : The backup folder (default: the newest database backup)}
        {--into=database_restore : The name of the scratch database}
        {--fresh : Empty the scratch database of an earlier restore first} {--drop : Remove the scratch database after the count}
        {--test : The monthly test: a fresh restore, a recorded result, and nothing left behind}
        {--key-file= : A file that holds the backup key. It must be outside the backup folder}
        {--ask-key : Ask for the backup key at the prompt}
        {--unsealed : Accept an old backup that has no seal}';

    protected $description = 'Restore a whole-database backup into a scratch database and compare every row count';

    public function handle(DatabaseRestore $restore, BackupStore $store, DatabasePlan $plan): int
    {
        $test = (bool) $this->option('test');
        $dir = rtrim((string) ($this->option('from') ?: $store->newest('database') ?: ''), '/');
        if ($dir === '' || ! is_dir($dir)) {
            $this->error('No backup folder. Name one with --from.');
            $test && $plan->record('', ['There is no database backup to test.'], 0);

            return self::FAILURE;
        }
        $key = $this->backupKey($dir, $store);
        if ($key === false) {
            return self::FAILURE;
        }
        $into = (string) $this->option('into');
        $this->line("Backup: $dir. Scratch database: $into");
        try {
            $out = $restore->run($dir, $into, $key, $test || $this->option('fresh'), (bool) $this->option('unsealed'), fn (string $line) => $this->line('  '.$line));
            if ($out['made'] && ($test || $this->option('drop'))) {
                $restore->drop($into);
                $this->line("Removed the scratch database $into.");
            }
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $out = ['problems' => [mb_substr($e->getMessage(), 0, 500)], 'notes' => [], 'tables' => []];
        }
        foreach ($out['notes'] as $note) {
            $this->warn('Not made: '.$note);
        }
        foreach ($out['problems'] as $p) {
            $this->error($p);
        }
        $test && $plan->record(basename($dir), $out['problems'], count($out['tables']));
        if ($out['problems']) {
            return self::FAILURE;
        }
        $this->info(sprintf('Restore check passed: %d tables, %d rows, every table has the row count the backup names.', count($out['tables']), array_sum(array_column($out['tables'], 'loaded'))));

        return self::SUCCESS;
    }
}
