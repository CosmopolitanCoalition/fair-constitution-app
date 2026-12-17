<?php

namespace App\Services\Assistant\Brain;

/**
 * Lane wb-agent - the runner of the coding agent on a box where the app runs in a container.
 *
 * The program runs on the host through the box service (HostBridge), in the host account that holds
 * the owner's sign-in to it. The command line and the folder given here are not sent: the box uses the
 * command and the folder the owner set at the box (box_admin.py assistant agent-set). The time limit
 * and the output limit are sent and the box applies them.
 */
class BridgeAgentProcess implements AgentProcess
{
    public function __construct(private readonly HostBridge $bridge) {}

    public function run(array $argv, string $folder, string $input, int $seconds, int $maxBytes): array
    {
        $r = $this->bridge->agent(HostBridge::CODE, $input, $seconds, $maxBytes);
        if ($r['reason'] !== null) {
            $r['errors'] = 'box: '.$r['reason'];
        }
        unset($r['reason']);

        return $r;
    }
}
