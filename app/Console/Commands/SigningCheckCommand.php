<?php

namespace App\Console\Commands;

use App\Services\Signing\SignatureRequests;
use Illuminate\Console\Command;

/**
 * Row W-1115. Every five minutes: asks the signing program about the documents that are out for signature and
 * are due. A bounded batch. No document out means one small query on an index.
 */
class SigningCheckCommand extends Command
{
    protected $signature = 'signing:check {--limit=25 : The most requests of one run}';

    protected $description = 'Ask the signing program about the documents that are out for signature';

    public function handle(SignatureRequests $requests): int
    {
        $this->info('Requests looked at: '.$requests->checkDue((int) $this->option('limit')).'.');

        return self::SUCCESS;
    }
}
