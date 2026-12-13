<?php

namespace App\Console\Commands;

use App\Services\Backup\PeopleBackup;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * Tier 1 backup of real people's rows. `backup:people` writes one backup and checks it.
 * `--manifest` only lists what a backup would hold. `--verify=<folder>` checks an old one.
 * `backup:deliver` sends the newest checked backup to the backup target the operator set.
 */
class BackupPeopleCommand extends Command
{
    protected $signature = 'backup:people {--manifest : List the people rule and the tables, write nothing} {--verify= : Check the backup in this folder}
        {--restore : With a check, also load every table into a scratch schema and count it} {--keep= : Backups to keep (default from BACKUP_PEOPLE_KEEP, else 48)}';

    protected $aliases = ['backup:manifest'];

    protected $description = 'Back up the rows that belong to real people, in chunks, with a checked manifest';

    public function handle(PeopleBackup $backup): int
    {
        // Read from config, so a cached config and `backup:deliver` name the same folder.
        $root = rtrim((string) (config('backup.people_dir') ?: storage_path('app/backups/people')), '/');
        if ($this->option('manifest') || $this->getName() === 'backup:manifest' || $this->input->getFirstArgument() === 'backup:manifest') {
            $t = $backup->tables();
            $this->line(json_encode(['rule' => RealPeople::PREDICATE, 'real_people' => RealPeople::query()->count(), 'tables' => $t['included'], 'left_out_no_user_index' => $t['left_out'], 'folder' => $root], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        if ($dir = $this->option('verify')) {
            return $this->report($backup->verify((string) $dir, (bool) $this->option('restore')));
        }
        $dir = $root.'/'.now()->utc()->format('Ymd\THis\Z');
        $started = microtime(true);
        $m = $backup->dump($dir, fn (string $table, int $rows) => $this->line(sprintf('  %-44s %8d rows  %5.1fs', $table, $rows, microtime(true) - $started)));
        $this->info("Wrote $dir: {$m['people']} people, ".count($m['tables']).' tables, '.count($m['left_out']).' left out.');
        $code = $this->report($backup->verify($dir, (bool) $this->option('restore')));
        if ($code === self::SUCCESS) {
            $gone = $backup->prune($root, (int) ($this->option('keep') ?: env('BACKUP_PEOPLE_KEEP', 48)));
            $gone && $this->line("Removed $gone old backups.");
        }

        return $code;
    }

    /** @param list<string> $problems */
    private function report(array $problems): int
    {
        foreach ($problems as $p) {
            $this->error($p);
        }
        $problems || $this->info('Check passed: every file matches its hash and row count.');

        return $problems ? self::FAILURE : self::SUCCESS;
    }
}
