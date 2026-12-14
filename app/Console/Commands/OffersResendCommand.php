<?php

namespace App\Console\Commands;

use App\Services\Node\ResourceOfferWire;
use Illuminate\Console\Command;

class OffersResendCommand extends Command
{
    protected $signature = 'offers:resend';

    protected $description = 'Send again each resource offer, answer, withdrawal and end that a linked node has not received yet';

    public function handle(ResourceOfferWire $wire): int
    {
        // A node with no offer tables, or with links to other nodes switched off, has nothing to send.
        $this->info('Messages delivered: '.$wire->resend());

        return self::SUCCESS;
    }
}
