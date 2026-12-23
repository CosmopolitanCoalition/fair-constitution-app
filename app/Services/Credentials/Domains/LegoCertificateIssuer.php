<?php

namespace App\Services\Credentials\Domains;

use App\Services\Federation\BrokerCredentialService;

/**
 * W-0498 - gets a certificate for an own domain from a certificate authority, by challenge
 * delegation (AcmeDelegation).
 *
 * The key and the signing request are made on this box. The certificate client program (lego)
 * proves the domain by DNS: it follows the CNAME record the holder published and writes the
 * challenge text in the delegated zone. For that it uses the DNS token this box holds for the
 * zone (BrokerCredentialService). The token is given to the one run of the program in its
 * environment. It is written to no file and to no log. The holder's own DNS key is never used.
 *
 * Settings: cga.own_domains.acme (email, server, dns_provider, dns_resolvers, lego_bin). With no
 * server the staging service of Let's Encrypt is used, so a box that is not set up for real
 * certificates cannot use up the real limit.
 */
class LegoCertificateIssuer implements CertificateIssuer
{
    public const STAGING = 'https://acme-staging-v02.api.letsencrypt.org/directory';

    public function __construct(
        private readonly AcmeProcess $process,
        private readonly AcmeDelegation $delegation,
        private readonly BrokerCredentialService $credentials,
    ) {}

    public function request(string $domain): array
    {
        $wait = fn (string $note) => ['state' => self::NEEDS_ACME, 'note' => $note];
        $acme = (array) config('cga.own_domains.acme', []);
        $email = trim((string) ($acme['email'] ?? ''));
        if ($email === '') {
            return $wait(__('This box has no contact address for the certificate service yet. The request is saved.'));
        }
        $zone = $this->delegation->zone();
        if ($zone === null) {
            return $wait(__('This box has no zone for certificate challenges yet. The request is saved.'));
        }
        $state = $this->delegation->state($domain);
        if ($state !== 'found') {
            return $wait($state === 'unknown'
                ? __('The lookup of the CNAME record got no answer. The request is saved. Try again in a few minutes.')
                : __('Publish the CNAME record first. The request is saved.'));
        }
        $provider = (string) ($acme['dns_provider'] ?? 'cloudflare');
        if (preg_match('/^[a-z0-9]{2,30}$/', $provider) !== 1) {
            return $wait(__('The DNS provider setting of this box is not valid. The request is saved.'));
        }
        $env = [];
        if ($provider === 'cloudflare') {
            $token = $this->tokenForZone($zone);
            if ($token === null) {
                return $wait(__('This box holds no DNS key for the challenge zone. The request is saved.'));
            }
            $env['CLOUDFLARE_DNS_API_TOKEN'] = $token;
        }
        foreach ((array) ($acme['env'] ?? []) as $name => $value) {
            if (is_string($name) && preg_match('/^[A-Z][A-Z0-9_]{1,60}$/', $name) === 1 && is_scalar($value)) {
                $env[$name] = (string) $value;
            }
        }

        $keys = CertificateKeys::make($domain);
        $work = rtrim(sys_get_temp_dir(), '/\\').'/acme-'.bin2hex(random_bytes(6));
        if (! @mkdir($work, 0700, true) && ! is_dir($work)) {
            return $wait(__('This box cannot make a work folder for the certificate request. The request is saved.'));
        }
        try {
            file_put_contents($work.'/req.csr', $keys['csr']);
            $args = [(string) ($acme['lego_bin'] ?? 'lego'), '--accept-tos', '--email', $email, '--dns', $provider, '--csr', $work.'/req.csr', '--path', $work];
            $resolvers = trim((string) ($acme['dns_resolvers'] ?? ''));
            if ($resolvers !== '') {
                array_push($args, '--dns.resolvers', $resolvers);
            }
            $server = trim((string) ($acme['server'] ?? ''));
            array_push($args, '--server', $server !== '' ? $server : self::STAGING, 'run');

            $code = $this->process->run($args, $env, $work);
            $file = $work.'/certificates/'.$domain.'.crt';
            $certificate = $code === 0 && is_file($file) ? (string) file_get_contents($file) : '';
            $read = $certificate === '' ? null : CertificateKeys::read($certificate, $keys['private_key']);
            if ($read === null) {
                return $wait(__('The certificate service gave no certificate. The request is saved and is tried again.'));
            }

            return ['state' => self::ISSUED, 'certificate' => $certificate, 'private_key' => $keys['private_key'], 'expires_at' => $read['expires_at'], 'issuer' => $read['issuer'] ?? 'ACME'];
        } finally {
            $this->cleanup($work);
        }
    }

    /** The DNS token this box holds for the zone: the credential of the zone itself or of a domain above it. */
    private function tokenForZone(string $zone): ?string
    {
        $best = null;
        foreach ($this->credentials->domains() as $domain) {
            $domain = strtolower((string) $domain);
            if (($zone === $domain || str_ends_with($zone, '.'.$domain)) && ($best === null || strlen($domain) > strlen($best))) {
                $best = $domain;
            }
        }
        $token = $best === null ? null : $this->credentials->tokenFor($best);

        return is_string($token) && $token !== '' ? $token : null;
    }

    private function cleanup(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
