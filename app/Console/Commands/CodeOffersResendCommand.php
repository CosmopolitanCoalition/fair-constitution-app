<?php

namespace App\Console\Commands;

use App\Services\Admin\Code\CodeOffers;
use App\Services\Admin\Code\CodeWork;
use Illuminate\Console\Command;

class CodeOffersResendCommand extends Command
{
    protected $signature = 'code:resend-offers';

    protected $description = 'Send again each offer of a code change, and each answer to one, that a linked node has not received yet, close the steps that were cut off and start the join queue';

    public function handle(CodeOffers $offers, CodeWork $work): int
    {
        // A node with no code change tables or with no linked node has nothing to send.
        $this->info('Steps closed: '.$work->sweep());
        $this->info('Messages delivered: '.$offers->resend());

        return self::SUCCESS;
    }
}
