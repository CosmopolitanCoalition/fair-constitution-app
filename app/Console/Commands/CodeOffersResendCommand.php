<?php

namespace App\Console\Commands;

use App\Services\Admin\Code\CodeOffers;
use Illuminate\Console\Command;

class CodeOffersResendCommand extends Command
{
    protected $signature = 'code:resend-offers';

    protected $description = 'Send again each offer of a code change, and each answer to one, that a linked node has not received yet';

    public function handle(CodeOffers $offers): int
    {
        // A node with no code change tables or with no linked node has nothing to send.
        $this->info('Messages delivered: '.$offers->resend());

        return self::SUCCESS;
    }
}
