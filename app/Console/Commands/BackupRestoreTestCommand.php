<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupPlans;
use App\Services\Backup\RestoreDrill;
use Illuminate\Console\Command;

/**
 * The restore test of the newest copies, into a scratch place, with every row count and file hash
 * compared (W-0511, W-0513). The scheduler starts it once a month for each kind, and when the owner
 * asks for it on the Backups page. The live tables and files are never written.
 */
class BackupRestoreTestCommand extends Command
{
    protected $signature = 'backup:restore-test {--kind=* : people, matrix, files or database (default: the kinds that are due)} {--all : Every kind that has a backup}';

    protected $description = 'Restore the newest backups into a scratch place and compare every row count';

    public function handle(RestoreDrill $drill): int
    {
        $kinds = array_values(array_intersect(BackupPlans::KINDS, $this->option('kind') ?: ($this->option('all') ? BackupPlans::KINDS : $drill->due())));
        if ($kinds === []) {
            $this->info('No restore test is due.');
        }
        $failed = false;
        foreach ($kinds as $kind) {
            $r = $drill->run($kind, fn (string $line) => $this->line($line));
            $line = "$kind: ".match ($r['status']) {
                'no_backup' => 'no backup yet.',
                'done' => "{$r['backup']} came back whole.",
                'skipped' => 'not tested. '.$r['detail'],
                default => "{$r['backup']} did not pass. ".$r['detail'],
            };
            $r['status'] === 'failed' ? $this->error($line) : $this->line($line);
            $failed = $failed || $r['status'] === 'failed';
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
