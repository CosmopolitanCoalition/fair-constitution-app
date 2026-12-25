<?php

namespace App\Console\Commands;

use App\Services\Atlas\MapExchange;
use Illuminate\Console\Command;

class MapEntriesCommand extends Command
{
    protected $signature = 'atlas:map-entries';

    protected $description = 'Send map entries to the linked nodes, take back the hidden ones, and drop those past their date';

    public function handle(MapExchange $exchange): int
    {
        // A node with no linked node, or with links switched off, has nothing to send.
        $this->info('Map entries delivered: '.$exchange->deliver());
        $exchange->prune();

        return self::SUCCESS;
    }
}
