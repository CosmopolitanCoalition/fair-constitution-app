<?php

namespace App\Console\Commands;

use App\Services\Messages\MessageCourier;
use Illuminate\Console\Command;

/**
 * Lane messages-across (W-0546): sends again the messages, read marks and reports that another
 * node did not take yet. One bounded batch for a bounded time. Nothing waiting means three small
 * reads, each on an index.
 */
class MessagesDeliverCommand extends Command
{
    protected $signature = 'messages:deliver {--seconds=40 : the most time one run spends on sending}';

    protected $description = 'Send again the messages, read marks and reports that another node has not taken yet';

    public function handle(MessageCourier $courier): int
    {
        $seconds = max(1, min(55, (int) $this->option('seconds')));
        $this->info('Taken by the other nodes: '.$courier->sweep($seconds));

        return self::SUCCESS;
    }
}
