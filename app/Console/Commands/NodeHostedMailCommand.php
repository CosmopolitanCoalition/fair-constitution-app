<?php

namespace App\Console\Commands;

use App\Services\NodeMail\Hosted\HostedInboxes;
use App\Services\NodeMail\Hosted\HostedInboxHost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * W-0508: the upkeep of hosted inboxes. It reads the offers of the boxes above once an hour,
 * collects the mail of the hosted inboxes of this box's people, and removes mail that nobody
 * collected in time. Each step is one bounded batch.
 */
class NodeHostedMailCommand extends Command
{
    protected $signature = 'node:hosted-mail {--look : Read the offers of the boxes above now}';

    protected $description = 'Collect the mail of hosted inboxes and read the offers of the places above';

    public function handle(HostedInboxes $inboxes, HostedInboxHost $host): int
    {
        if (! $inboxes->ready()) {
            $this->info('This box has no hosted inbox tables yet.');

            return self::SUCCESS;
        }
        if ($this->option('look') || Cache::add('hosted-inbox-offers-read', 1, now()->addHour())) {
            $this->info('Boxes above that answered: '.$inboxes->refresh().'.');
        }
        $this->info('Messages collected: '.$inboxes->run().'.');
        $this->info('Old messages removed: '.$host->sweep().'.');

        return self::SUCCESS;
    }
}
