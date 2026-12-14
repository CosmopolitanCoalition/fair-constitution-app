<?php

namespace App\Console\Commands;

use App\Services\Account\AccountPurge;
use App\Services\Account\DataExport;
use Illuminate\Console\Command;

/**
 * Lane account-close-export (W-0651): the upkeep of exports and closed accounts.
 *
 *   php artisan account:upkeep
 *
 * Deletes export archives past their time, queues an export again that stopped moving, and removes
 * the private rows of closed accounts whose waiting period ended. The removal works in committed
 * batches for a set number of seconds; the next run continues where this one stopped.
 */
class AccountUpkeepCommand extends Command
{
    protected $signature = 'account:upkeep {--seconds=60 : How long the removal of private rows works in this run}';

    protected $description = 'Delete old data exports, restart stopped exports, and remove private rows of closed accounts after the waiting period.';

    public function handle(DataExport $exports, AccountPurge $purge): int
    {
        $e = $exports->upkeep();
        $this->line("Exports: {$e['deleted']} archive(s) deleted, {$e['resumed']} export(s) started again.");
        $started = microtime(true);
        $p = $purge->work((float) max(1, (int) $this->option('seconds')), fn (string $line) => $this->line('  '.$line));
        $this->line(sprintf('Closed accounts: %d looked at, %d finished, %d private rows removed, %.1f s.', $p['accounts'], $p['finished'], $p['rows'], microtime(true) - $started));

        return self::SUCCESS;
    }
}
