<?php

namespace App\Console\Commands;

use App\Services\Federation\MeshCertRequests;
use Illuminate\Console\Command;

/**
 * mesh:request-cert — the peer cert-client (Mesh Roles & Channels of Trust ★10). Generates a TLS keypair
 * + CSR LOCALLY (the private key never leaves), assembles the broker's signed request, sends it to a mesh
 * broker (discovered by capability, or this box's own broker via --local), and installs the returned cert.
 *
 * The cert_grant comes from --grant-file (an authority delivered it) or is minted locally when THIS box is
 * an authorized authority for the domain (the self-cert path). --local issues offline via this box's own
 * in-mesh broker (stub ACME = self-signed, for wiring); a live LE cert is the rig leg.
 */
class MeshRequestCertCommand extends Command
{
    protected $signature = 'mesh:request-cert {domain} {subdomain}
        {--target= : optional bare IP to point the name at}
        {--grant-file= : JSON file with {grant, grant_signature} from an authority}
        {--broker= : broker server_id to POST to (default: discover a broker.tls holder)}
        {--local : issue via THIS box\'s own in-mesh broker (offline-capable)}';

    protected $description = 'Request + install a TLS cert for <subdomain>.<domain> from a mesh broker';

    public function handle(MeshCertRequests $requests): int
    {
        $result = $requests->request((string) $this->argument('domain'), (string) $this->argument('subdomain'), [
            'target' => $this->option('target') ?: null,
            'grant_file' => $this->option('grant-file') ?: null,
            'broker' => $this->option('broker') ?: null,
            'local' => (bool) $this->option('local'),
        ]);
        if (! $result['ok']) {
            $this->error($result['message']);
            foreach ($result['lines'] as $line) {
                $this->line($line);
            }

            return self::FAILURE;
        }
        foreach ($result['lines'] as $line) {
            $this->info($line);
        }
        $this->info($result['message']);
        $this->line('  key:  '.$result['key_path']);
        $this->line('  cert: '.$result['cert_path']);

        return self::SUCCESS;
    }
}
