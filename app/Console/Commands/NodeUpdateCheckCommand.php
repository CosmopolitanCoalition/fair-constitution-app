<?php

namespace App\Console\Commands;

use App\Services\Node\Update\NodeUpdates;
use Illuminate\Console\Command;

/**
 * W-0650, lane node-update - `node:update-check` reads the newest released version once. On the
 * schedule it does nothing unless the owner switched the daily check on. It only reads: it never
 * installs anything.
 */
class NodeUpdateCheckCommand extends Command
{
    protected $signature = 'node:update-check {--now : Check even when the daily check is switched off}';

    protected $description = 'Read the newest released version of the node (never installs)';

    public function handle(NodeUpdates $updates): int
    {
        if (! $updates->ready()) {
            $this->line('The update tables are missing. Run the database update first.');

            return self::SUCCESS;
        }
        if (! $this->option('now') && ! $updates->dailyCheck()) {
            $this->line('The daily check is switched off.');

            return self::SUCCESS;
        }
        $c = $updates->check(null, 'daily');
        $this->line($c['ok'] ? 'Newest release: '.($c['tag'] ?? 'none') : 'The check failed: '.$c['error']);

        return $c['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
