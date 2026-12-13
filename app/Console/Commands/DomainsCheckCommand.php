<?php

namespace App\Console\Commands;

use App\Services\Credentials\DomainAssets;
use Illuminate\Console\Command;

/**
 * domains:check - marks the domains and certificates that end soon or have ended, and looks up
 * the record of the verified domains that were checked longest ago. The work is done in small
 * batches. A node with no domains reads one empty batch.
 */
class DomainsCheckCommand extends Command
{
    protected $signature = 'domains:check {--recheck=25 : The most verified domains to look up again in this run}';

    protected $description = 'Mark domains and certificates that end soon, and check verified domains again';

    public function handle(DomainAssets $domains): int
    {
        $result = $domains->sweep(max(0, (int) $this->option('recheck')));
        $this->info("Read {$result['read']}. Ending soon: {$result['soon']}. Ended: {$result['expired']}. Looked up again: {$result['rechecked']}. No longer verified: {$result['lapsed']}.");

        return self::SUCCESS;
    }
}
