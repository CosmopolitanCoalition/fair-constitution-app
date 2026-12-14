<?php

namespace App\Console\Commands;

use App\Services\NodeMail\NodeMailOut;
use Illuminate\Console\Command;

/**
 * Lane node-mail (W-0501): sends the approved drafts of the node's mail account, one bounded batch.
 * The schedule runs it every minute. Nothing approved means one small indexed read.
 */
class NodeMailSendCommand extends Command
{
    protected $signature = 'node:mail-send {--batch= : How many drafts this run takes}';

    protected $description = 'Send the approved mail of this node';

    public function handle(NodeMailOut $out): int
    {
        $batch = $this->option('batch') !== null ? (int) $this->option('batch') : null;
        $sent = $out->sweep($batch);
        $this->info('Sent: '.$sent.'.');

        return self::SUCCESS;
    }
}
