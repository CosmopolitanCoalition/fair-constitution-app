<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupPlans;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\BackupStore;
use App\Services\Backup\DatabaseBackup;
use Illuminate\Console\Command;

/**
 * Tier 2 backup: the whole app database without the simulated mass. The owner starts it on the
 * Backups page, or it runs on the plan set there (BackupPlans). `--plan` lists what each table would get and writes nothing. A run that
 * stopped continues in the same folder, one table behind.
 */
class BackupDatabaseCommand extends Command
{
    protected $signature = 'backup:database {--plan : List the mode of every table, write nothing}
        {--include= : Large tables to write whole, separated by commas} {--exclude= : Tables to leave out, separated by commas}
        {--method= : pg_dump or php (default from BACKUP_DATABASE_METHOD, else automatic)}
        {--verify= : Check the backup in this folder against its manifest}
        {--keep= : Backups to keep (default from BACKUP_DATABASE_KEEP, else 2)}';

    protected $description = 'Back up the whole app database, table by table, without the simulated mass';

    public function handle(DatabaseBackup $database, BackupStore $store, BackupRequests $requests): int
    {
        if ($folder = $this->option('verify')) {
            return $this->check($store, rtrim((string) $folder, '/'));
        }
        $dir = $store->open('database');
        $plan = $database->plan($dir, $this->names('include'), $this->names('exclude'));
        $count = ['full' => 0, 'people' => 0, 'left_out' => 0];
        $bytes = 0;
        foreach ($plan['tables'] as $name => $t) {
            $count[$t['mode']]++;
            $bytes += $t['mode'] === 'full' ? $t['bytes'] : 0;
            if ($t['mode'] !== 'full' || $this->option('plan')) {
                $this->line(sprintf('  %-44s %-8s about %11d rows %14d bytes  %s', $name, $t['mode'], $t['rows'], $t['bytes'], $t['why']));
            }
        }
        $this->line(sprintf('Size rule: %d rows or %d bytes. Whole: %d tables, %d bytes before compression. Real people only: %d. Left out: %d.',
            $plan['mass_rows'], $plan['mass_bytes'], $count['full'], $bytes, $count['people'], $count['left_out']));
        if ($this->option('plan')) {
            return self::SUCCESS;
        }
        $free = @disk_free_space(dirname($dir));
        if ($free !== false && $free < $bytes) {
            $this->warn(sprintf('The backup disk has %d bytes free. The tables hold %d bytes before compression.', (int) $free, $bytes));
        }
        $this->line("Folder: $dir");
        [$event, $asked] = $requests->starts('database');
        try {
            $m = $database->dump($dir, $plan, fn (string $line) => $this->line('  '.$line), $this->option('method') ?: null);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            $this->line('The folder is kept. The next run continues from it.');
            $requests->finished($event, basename($dir), 0, [mb_substr($e->getMessage(), 0, 300)], $asked, 'database');
            \App\Services\Backup\BackupAlerts::report('make', 'database', basename($dir)); // W-0513

            return self::FAILURE;
        }
        $this->info('Wrote '.count($m['written']).' tables in '.count($m['files']).' files. Left out: '.count($m['left_out']).'.');
        $code = $this->check($store, $dir, function (array $problems) use ($requests, $event, $asked, $store, $dir) {
            $requests->finished($event, basename($dir), $store->bytes($dir), $problems, $asked, 'database');
            $problems && \App\Services\Backup\BackupAlerts::report('check', 'database', basename($dir));
        });
        if ($code === self::SUCCESS) {
            $gone = $store->prune('database', (int) ($this->option('keep') ?: app(BackupPlans::class)->keepHere('database') ?: config('backup.keep.database', 2)));
            $gone && $this->line("Removed $gone old backups.");
        }

        return $code;
    }

    private function check(BackupStore $store, string $dir, ?callable $told = null): int
    {
        $problems = $store->check($dir);
        $told && $told($problems);
        foreach ($problems as $p) {
            $this->error($p);
        }
        $problems || $this->info('Check passed: every file matches its hash.');

        return $problems ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> */
    private function names(string $option): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->option($option)))));
    }
}
