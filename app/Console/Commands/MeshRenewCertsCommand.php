<?php

namespace App\Console\Commands;

use App\Services\Federation\MeshCertRequests;
use App\Services\Node\TlsSites;
use Illuminate\Console\Command;

/**
 * mesh:renew-certs - W-0824. Each box renews its own certificate. The command reads the
 * certificates this box asked for with mesh:request-cert and asks again for each one that ends
 * soon. The key is made new on this box. Then it writes the list of names for port 443, so the
 * TLS service loads the new certificate. A box with no certificate reads an empty folder.
 */
class MeshRenewCertsCommand extends Command
{
    protected $signature = 'mesh:renew-certs {--days= : Renew a certificate that ends within this many days (default 30)}';

    protected $description = 'Renew the certificates of this box that end soon';

    public function handle(MeshCertRequests $requests, TlsSites $sites): int
    {
        $days = $this->option('days');
        $result = $requests->renewDue($days === null ? null : (int) $days);
        foreach ($result['lines'] as $line) {
            $this->line($line);
        }
        $written = $sites->write();
        $this->info("Read {$result['read']}. Due: {$result['due']}. Renewed: {$result['renewed']}. Failed: {$result['failed']}. Names on port 443: ".count($written['sites']).'.');

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
