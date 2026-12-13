<?php

namespace App\Console\Commands;

use App\Services\Links\JoinLinks;
use Illuminate\Console\Command;

class LinksResendCommand extends Command
{
    protected $signature = 'links:resend';

    protected $description = 'Send again each join request, decision and link ending that another node has not received yet';

    public function handle(JoinLinks $links): int
    {
        // A node with no link tables, or with links to other nodes switched off, has nothing to send.
        $this->info('Messages delivered: '.$links->resend());

        return self::SUCCESS;
    }
}
