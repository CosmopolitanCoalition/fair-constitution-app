<?php

namespace App\Console\Commands;

use App\Models\FederationPeer;
use App\Services\Federation\CertGrantLedger;
use Illuminate\Console\Command;

/**
 * mesh:cert-grant — the AUTHORITY side of cert-grant delivery (Mesh Roles — auto-delivery). An authority.
 * grant-holding box mints a cert_grant for a peer's name and PUSHES it to that peer over the mesh
 * (/api/federation/cert-grant), where the peer verifies it against our pinned key and stores it. The peer
 * then runs `mesh:request-cert <domain> <subdomain> --broker=<us>` with NO --grant-file — it picks up the
 * delivered grant automatically. This is what removes the operator copy-paste: the GRANT (data) rides the
 * mesh; only the "now run it" coordination is relayed.
 *
 * The grant carries only public keys + names + a signature — never a private key or the Cloudflare token.
 *
 * W-0824: each delivered grant is recorded (CertGrantLedger). `mesh:cert-grant refresh` sends a new grant
 * for each recorded name whose grant ends soon, so a box renews its own certificate with no operator step.
 * `mesh:cert-grant end <name>` stops that for one name. `mesh:cert-grant list` shows the record.
 */
class MeshCertGrantCommand extends Command
{
    protected $signature = 'mesh:cert-grant {domain : a domain, or one of: refresh, list, end} {subdomain? : the label, or with "end" the full name} {peer? : grantee peer server_id or URL}
        {--days= : with refresh, send again a grant that ends within this many days (default 45)}';

    protected $description = 'Mint + deliver a cert_grant for a peer\'s name over the mesh (no copy-paste); refresh, list or end the recorded grants';

    public function handle(CertGrantLedger $ledger): int
    {
        $domain = strtolower((string) $this->argument('domain'));
        $subdomain = strtolower((string) $this->argument('subdomain'));

        // W-0824: the recorded grants. A box renews its own certificate, so its grant is sent again before it ends.
        if ($domain === 'refresh') {
            $days = $this->option('days');
            $result = $ledger->refresh($days === null ? null : (int) $days);
            foreach ($result['lines'] as $line) {
                $this->line($line);
            }
            $this->info("Read {$result['read']}. Due: {$result['due']}. Sent: {$result['sent']}. Failed: {$result['failed']}.");

            return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
        }
        if ($domain === 'list') {
            foreach ($ledger->all() as $fqdn => $row) {
                $this->line(sprintf('  %-50s box %s  ends %s', $fqdn, substr($row['peer_server_id'], 0, 8), gmdate('Y-m-d', $row['expires_at'])));
            }
            $this->info(count($ledger->all()).' recorded grant(s).');

            return self::SUCCESS;
        }
        if ($domain === 'end') {
            if (! $ledger->end($subdomain)) {
                $this->error("No recorded grant for [{$subdomain}].");

                return self::FAILURE;
            }
            $this->info("No new grant is sent for {$subdomain}. The last grant ends by its date.");

            return self::SUCCESS;
        }

        $needle = (string) $this->argument('peer');
        if ($subdomain === '' || $needle === '') {
            $this->error('Give the domain, the label and the box.');

            return self::FAILURE;
        }
        $peer = FederationPeer::query()->matchingNeedle($needle)->whereNull('deleted_at')->first();
        if ($peer === null || $peer->public_key === null) {
            $this->error("No trust-established peer matches [{$needle}] (discover + handshake it first).");

            return self::FAILURE;
        }

        $said = $ledger->deliver($domain, $subdomain, (string) $peer->server_id);
        if ($said !== null) {
            $this->error($said);

            return self::FAILURE;
        }

        $fqdn = $subdomain.'.'.$domain;
        $this->info("[DELIVERED] cert_grant for {$fqdn} → ".substr((string) $peer->server_id, 0, 8).' (stored on the peer).');
        $this->line("That box can now run:  php artisan mesh:request-cert {$domain} {$subdomain} --broker=".\App\Models\InstanceSettings::current()->server_id);

        return self::SUCCESS;
    }
}
