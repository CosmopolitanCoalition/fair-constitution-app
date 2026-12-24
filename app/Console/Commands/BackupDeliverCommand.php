<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupDelivery;
use App\Services\Backup\BackupStatus;
use App\Services\Backup\BackupStore;
use App\Services\Backup\DatabasePlan;
use Illuminate\Console\Command;

/**
 * `backup:deliver` sends the newest backup of each kind to the backup target the operator set.
 * A backup is checked first and is not sent when the check fails. A delivery that stopped continues.
 * `backup:deliver --check` only checks the newest backups and records the result.
 */
class BackupDeliverCommand extends Command
{
    protected $signature = 'backup:deliver {--kind=* : people, matrix, files or database (default: all; the database only when its weekly dump was chosen)} {--check : Check the newest backups and send nothing}';

    protected $aliases = ['backup:check'];

    protected $description = 'Send the newest checked backups to the backup target';

    public function handle(BackupDelivery $delivery, BackupStatus $status): int
    {
        $all = [...BackupStore::KINDS, 'database'];
        $kinds = array_values(array_intersect($all, $this->option('kind') ?: (app(DatabasePlan::class)->weekly() ? $all : BackupStore::KINDS)));
        $checkOnly = $this->option('check') || $this->input->getFirstArgument() === 'backup:check';
        if (! $checkOnly && ! $delivery->target()) {
            $this->info('No backup target is set. Nothing was sent.');

            return self::SUCCESS;
        }
        $failed = false;
        foreach ($kinds as $kind) {
            $r = $checkOnly ? $status->check($kind) : $delivery->deliver($kind, fn (string $line) => $this->line('  '.$line));
            $line = match ($r['status']) {
                'no_backup' => "$kind: no backup yet.",
                'current' => "$kind: {$r['backup']} is already at the target.",
                'done' => $checkOnly ? "$kind: {$r['backup']} passed its check." : "$kind: {$r['backup']} sent.",
                'absent' => "$kind: not sent. ".$r['detail'],
                'failed' => "$kind: {$r['backup']} failed. ".($r['detail'] ?? implode(' ', $r['problems'] ?? [])),
                default => "$kind: {$r['status']}.",
            };
            in_array($r['status'], ['failed', 'absent'], true) ? $this->error($line) : $this->line($line);
            $failed = $failed || in_array($r['status'], ['failed', 'absent'], true);
        }

        // The record of the backups stays for a year. The deliveries stay: the names of the copies on another computer come from them.
        rescue(fn () => \Illuminate\Support\Facades\DB::table('backup_events')->where('action', '!=', 'deliver')->where('started_at', '<', now()->subDays(400))->delete(), null, false);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
