<?php

namespace App\Console\Commands;

use App\Services\Node\BoxFirewall;
use Illuminate\Console\Command;

/**
 * W-1112 - writes the list of open ports for the firewall helper again. The helper on the host
 * (scripts/ops/box_firewall.py) runs it at its start, each hour, and when the settings of the box
 * change, because the ports of some services come from the settings.
 */
class NodeFirewallPlanCommand extends Command
{
    protected $signature = 'node:firewall-plan';

    protected $description = 'Write the list of open ports for the firewall helper';

    public function handle(BoxFirewall $firewall): int
    {
        $firewall->state();
        $problem = $firewall->writePlan();
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $this->line('Written.');

        return self::SUCCESS;
    }
}
