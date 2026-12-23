<?php

namespace App\Console\Commands;

use App\Services\Credentials\DomainAssets;
use App\Services\Credentials\DomainHosting;
use Illuminate\Console\Command;

/**
 * domains:check - marks the domains and certificates that end soon or have ended, and looks up
 * the record of the verified domains that were checked longest ago. The work is done in small
 * batches. A node with no domains reads one empty batch.
 *
 * W-0498: then it asks again for each certificate that ends soon (a box with no certificate
 * service asks for nothing), asks the linked boxes which domains they granted to this box, and
 * puts the certificate files for port 443 in step. A domain whose record was removed is no
 * longer served.
 */
class DomainsCheckCommand extends Command
{
    protected $signature = 'domains:check {--recheck=25 : The most verified domains to look up again in this run}';

    protected $description = 'Mark domains and certificates that end soon, check verified domains again, renew certificates';

    public function handle(DomainAssets $domains, DomainHosting $hosting): int
    {
        $result = $domains->sweep(max(0, (int) $this->option('recheck')));
        $this->info("Read {$result['read']}. Ending soon: {$result['soon']}. Ended: {$result['expired']}. Looked up again: {$result['rechecked']}. No longer verified: {$result['lapsed']}.");
        $renew = $domains->renewDue();
        $this->info("Certificates due: {$renew['due']}. Renewed: {$renew['renewed']}. Not renewed: {$renew['failed']}.");
        try {
            $hosted = $hosting->pullHosted();
            $served = $hosting->syncServed();
            $this->info("Boxes asked: {$hosted['asked']}. Domains granted to this box: {$hosted['listed']}. New certificates: {$hosted['issued']}. Waiting: {$hosted['waiting']}. Ended: {$hosted['removed']}. Names on port 443: {$served['sites']}.");
        } catch (\Throwable $e) {
            $this->warn('The certificate files for port 443 were not written: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
