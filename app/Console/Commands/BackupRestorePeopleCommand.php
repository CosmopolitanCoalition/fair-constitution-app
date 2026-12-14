<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;
use App\Services\Backup\PeopleRestore;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Restore of a people backup. Without `--live` the rows go into a scratch place and each table is
 * counted there. The live tables are not written. With `--live` the rows go into the live tables:
 * the command refuses when a row of the backup is there already, unless `--missing-only` or
 * `--overwrite` says what to do with such rows. Every run checks the file hashes first.
 * A stopped run continues where it ended.
 *
 * A sealed backup opens only with its backup key. The key is the backup key of this box when it
 * fits, else it comes from `--key-file` (a file outside the backup folder) or from the prompt.
 * The restore never looks for a key inside the backup folder. An old backup without a seal is
 * restored only with `--unsealed`.
 */
class BackupRestorePeopleCommand extends Command
{
    protected $signature = 'backup:restore-people {--from= : The backup folder (default: the newest people backup)}
        {--into=backup_restore : The scratch place: a schema on Postgres, a table prefix elsewhere}
        {--fresh : Empty the scratch place first} {--drop : Remove the scratch place after the count}
        {--live : Write into the live tables in place of a scratch place}
        {--missing-only : With --live, add only the rows that are absent} {--overwrite : With --live, replace the rows that are there}
        {--key-file= : A file that holds the backup key. It must be outside the backup folder}
        {--ask-key : Ask for the backup key at the prompt}
        {--unsealed : Accept an old backup that has no seal}';

    protected $description = 'Restore a people backup into a scratch place, or into the live tables on an explicit flag';

    public function handle(PeopleRestore $restore, BackupStore $store): int
    {
        $dir = rtrim((string) ($this->option('from') ?: $store->newest('people') ?: ''), '/');
        if ($dir === '' || ! is_dir($dir)) {
            $this->error('No backup folder. Name one with --from.');

            return self::FAILURE;
        }
        if ($this->option('missing-only') && $this->option('overwrite')) {
            $this->error('Use --missing-only or --overwrite, not both.');

            return self::FAILURE;
        }
        if (! $this->option('live') && ($this->option('missing-only') || $this->option('overwrite'))) {
            $this->error('--missing-only and --overwrite work with --live only.');

            return self::FAILURE;
        }
        $key = $this->backupKey($dir, $store);
        if ($key === false) {
            return self::FAILURE;
        }
        $restore->useKey($key, (bool) $this->option('unsealed'));
        $this->line("Backup: $dir");
        $tell = fn (string $line) => $this->line('  '.$line);
        try {
            if ($this->option('live')) {
                return $this->live($restore->toLive($dir, $this->option('overwrite') ? 'overwrite' : ($this->option('missing-only') ? 'missing' : 'new'), $tell));
            }
            $scratch = (string) $this->option('into');
            $out = $restore->toScratch($dir, $scratch, (bool) $this->option('fresh'), $tell);
            foreach ($out['tables'] as $table => $t) {
                $this->line(sprintf('  %-44s %8d rows in the backup, %8d in the scratch place', $table, $t['want'], $t['loaded']));
            }
            $code = $this->report($out, 'Restore check passed: every table in the scratch place has the row count the backup names.');
            if ($this->option('drop')) {
                $restore->dropScratch($scratch);
                $this->line("Removed the scratch place $scratch.");
            } elseif ($out['tables']) {
                $this->line("The rows stay in the scratch place $scratch. Run again with --drop to remove them.");
            }

            return $code;
        } catch (QueryException $e) {
            // The full text of a database error holds the rows of the failed batch. Only the database's own message is shown.
            $this->error('The database refused a batch: '.mb_substr((string) ($e->getPrevious()?->getMessage() ?? $e->getMessage()), 0, 300));

            return self::FAILURE;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The backup key for this restore: null for the key of this box, a key from --key-file or the
     * prompt, or false after an error was shown.
     */
    private function backupKey(string $dir, BackupStore $store): string|false|null
    {
        if ($file = (string) $this->option('key-file')) {
            $real = realpath($file);
            if ($real === false || ! is_file($real)) {
                $this->error('The key file cannot be read.');

                return false;
            }
            $folder = realpath($dir);
            $norm = fn (string $p) => rtrim(str_replace('\\', '/', $p), '/');
            if ($folder !== false && str_starts_with($norm($real).'/', $norm($folder).'/')) {
                $this->error('The key file is inside the backup folder. Keep the key apart from the backup.');

                return false;
            }
            $key = BackupSeal::keyFromText((string) file_get_contents($real));
            if ($key === null) {
                $this->error('The key file holds no usable key.');

                return false;
            }

            return $key;
        }
        $manifest = $store->manifest($dir);
        if (! BackupSeal::isSealed($manifest)) {
            return null;
        }
        $own = BackupSeal::configuredKey();
        $fits = $own !== null && hash_equals((string) ($manifest['seal']['key_id'] ?? ''), BackupSeal::keyId($own));
        if (! $this->option('ask-key') && ($fits || ! $this->input->isInteractive())) {
            return null;
        }
        $this->line('This backup is sealed. Its key is BACKUP_SEAL_KEY of the box that made it, or its APP_KEY when that was not set.');
        $key = BackupSeal::keyFromText((string) $this->secret('The backup key'));
        if ($key === null) {
            $this->error('That is not a usable key.');

            return false;
        }

        return $key;
    }

    private function live(array $out): int
    {
        if ($out['refused']) {
            foreach ($out['present'] as $table => $n) {
                $this->line(sprintf('  %-44s %8d rows are in the live table already', $table, $n));
            }
            $this->error('Nothing was written. Rows of this backup are in the live tables already.');
            $this->line('Run again with --missing-only to add only the absent rows, or with --overwrite to replace the rows that are there.');

            return self::FAILURE;
        }
        foreach ($out['tables'] as $table => $t) {
            $this->line(sprintf('  %-44s %8d rows in the backup, %8d written, %8d left as they were', $table, $t['want'], $t['written'], $t['kept']));
        }

        return $this->report($out, 'Restore done: every table was read to its last row.');
    }

    private function report(array $out, string $good): int
    {
        foreach ($out['skipped'] as $table) {
            $this->warn("$table: this database has no such table. Its rows were not loaded.");
        }
        foreach ($out['problems'] as $p) {
            $this->error($p);
        }
        $out['problems'] || $this->info($good);

        return $out['problems'] ? self::FAILURE : self::SUCCESS;
    }
}
