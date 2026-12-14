<?php

namespace App\Console\Commands;

use App\Services\NodeCare\NodeWatches;
use Illuminate\Console\Command;

/**
 * Lane node-watch-copies (W-0742) - before an update or a shutdown on purpose, tell every node that
 * watches this node to raise no alarm for a while. An update script calls it first.
 */
class NodeWatchQuietCommand extends Command
{
    protected $signature = 'node:watch-quiet {minutes=30 : How long the watchers stay quiet} {--reason= : A short reason the watchers show}';

    protected $description = 'Tell the nodes that watch this node that it goes quiet for a while, so they raise no alarm';

    public function handle(NodeWatches $watches): int
    {
        $out = $watches->announceQuiet(max(1, (int) $this->argument('minutes')), $this->option('reason') ? (string) $this->option('reason') : null);
        $this->info("Watchers told: {$out['told']}. Not reached: {$out['failed']}. Quiet until {$out['until']}.");
        if ($out['failed'] > 0) {
            // An update goes on. A watcher that was not reached may raise an alarm.
            $this->warn('Some watchers were not reached. They may raise an alarm while this node is down.');
        }

        return self::SUCCESS;
    }
}
