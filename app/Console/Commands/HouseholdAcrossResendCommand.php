<?php

namespace App\Console\Commands;

use App\Services\Household\HouseholdAcross;
use Illuminate\Console\Command;

class HouseholdAcrossResendCommand extends Command
{
    protected $signature = 'household:across-resend';

    protected $description = 'Send again each household proposal, answer and result that another node has not received yet';

    public function handle(HouseholdAcross $across): int
    {
        // A node with no household tables for this has nothing to send. A message held by a missing grant stays held.
        $this->info('Messages delivered: '.$across->resend());

        return self::SUCCESS;
    }
}
