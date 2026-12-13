<?php

namespace App\Console\Commands;

use App\Services\Consent\ConsentLedger;
use Illuminate\Console\Command;

class ConsentResendCommand extends Command
{
    protected $signature = 'consent:resend';

    protected $description = 'Send again each grant, change and withdrawal that another node has not received yet';

    public function handle(ConsentLedger $ledger): int
    {
        // A node with no ledger tables, or with links to other nodes switched off, has nothing to send.
        $this->info('Entries delivered: '.$ledger->deliverOwed());

        return self::SUCCESS;
    }
}
