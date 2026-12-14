<?php

namespace App\Console\Commands;

use App\Services\Economy\Mesh\SharedLedger;
use Illuminate\Console\Command;

/** Lane shared-economy (W-0704). */
class EconomyLinkedResendCommand extends Command
{
    protected $signature = 'economy:linked-resend {--limit=200 : The most held payments one run sends}';

    protected $description = 'Send again each payment to a linked node that waits for its answer';

    public function handle(SharedLedger $ledger): int
    {
        // A node without the shared economy tables has nothing to send.
        $this->info('Payments answered: '.$ledger->resend(max(1, (int) $this->option('limit'))));

        return self::SUCCESS;
    }
}
