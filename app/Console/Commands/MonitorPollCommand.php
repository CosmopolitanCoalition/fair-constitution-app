<?php

namespace App\Console\Commands;

use App\Services\Monitoring\MonitorPoller;
use Illuminate\Console\Command;

/**
 * Lane monitoring (W-0724, W-0739): the scheduled read of the owners' Zabbix and UniFi connections.
 *
 * The scheduler starts it once a minute. One bounded pass reads each connection whose last read is
 * older than the poll_seconds setting, at most the batch setting of connections.
 */
class MonitorPollCommand extends Command
{
    protected $signature = 'monitor:poll';

    protected $description = 'Read open Zabbix problems and UniFi device state from the connections people made';

    public function handle(MonitorPoller $poller): int
    {
        $this->info('Monitoring sources read: '.$poller->pass());

        return self::SUCCESS;
    }
}
