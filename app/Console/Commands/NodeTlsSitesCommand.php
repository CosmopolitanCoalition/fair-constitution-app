<?php

namespace App\Console\Commands;

use App\Services\Credentials\DomainHosting;
use App\Services\Node\TlsSites;
use Illuminate\Console\Command;

/**
 * node:tls-sites - writes the list of names this box serves on port 443 (W-0824, W-0673, W-0498).
 * It first puts the certificate files of the own domains this box hosts in step with the stored
 * certificates, then reads the certificate folder and writes the list for the TLS service.
 * The TLS service loads a changed list by itself.
 */
class NodeTlsSitesCommand extends Command
{
    protected $signature = 'node:tls-sites';

    protected $description = 'Write the list of names and certificates for port 443';

    public function handle(TlsSites $sites, DomainHosting $domains): int
    {
        try {
            $domains->syncServed();
        } catch (\Throwable) {
            $this->warn('The certificates of own domains were not read. The list holds the files that are in the folder.');
        }
        $result = $sites->write();
        foreach ($sites->pairs() as $pair) {
            $this->line(sprintf('  %-50s %s', $pair['pattern'], $pair['valid'] ? 'served until '.gmdate('Y-m-d', $pair['expires_at']) : 'not served: '.$pair['reason']));
        }
        $this->info(count($result['sites']).' name(s) on port 443. '.($result['changed'] ? 'The list changed.' : 'No change.'));

        return self::SUCCESS;
    }
}
