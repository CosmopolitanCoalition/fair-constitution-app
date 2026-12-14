<?php

namespace App\Console\Commands;

use App\Services\ProfileCard\ContactExchange;
use App\Services\ProfileCard\LinkProofs;
use Illuminate\Console\Command;

/**
 * Lane profile-card (W-0679): the slow upkeep of profile cards.
 *
 * Sends the proven links that are due to be checked again (a bounded batch, each read by a queued
 * job), and sends the contact exchange messages another node has not received yet.
 */
class ProfileCardUpkeepCommand extends Command
{
    protected $signature = 'profile-card:upkeep {--limit=200 : The most exchange messages to send in one run}';

    protected $description = 'Check proven profile links again on the slow schedule, and send owed contact exchange messages.';

    public function handle(LinkProofs $proofs, ContactExchange $exchange): int
    {
        $checks = $proofs->recheckDue();
        $sent = $exchange->resend(max(1, (int) $this->option('limit')));
        $this->info("Links sent to be checked: $checks. Exchange messages delivered: $sent.");

        return self::SUCCESS;
    }
}
