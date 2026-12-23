<?php

namespace App\Services\Federation;

use App\Services\Node\TlsSites;
use Throwable;

/**
 * W-0824 - one request for the box's own certificate, and the renewal of the certificates the box
 * already holds.
 *
 * request() is the work of `mesh:request-cert`: the key is made on this box, the signed request
 * goes to a broker (this box's own, or a broker box in the mesh), and the answer is installed.
 * The box presents a signed grant that names one name of this box. The broker box alone holds
 * the DNS provider token. No token and no private key is in the request or in the answer.
 *
 * Beside the certificate a small file (<name>.json) keeps how it was asked for: the domain, the
 * label, the broker and the target address. It holds no key. renewDue() reads these files and
 * asks again for each certificate that ends soon, with a new key. A certificate with no such
 * file was put there by hand and is left alone.
 */
class MeshCertRequests
{
    /** A certificate that ends within this many days is renewed. */
    public const RENEW_DAYS = 30;

    /** The most certificates one run renews. */
    private const MAX_PER_RUN = 20;

    public function __construct(
        private readonly CertClientService $client,
        private readonly CertGrantService $grants,
        private readonly InMeshBrokerService $localBroker,
        private readonly CapabilityService $caps,
        private readonly MultiplexClient $mux,
        private readonly InstanceIdentityService $identity,
        private readonly CertGrantStore $grantStore,
        private readonly TlsSites $sites,
    ) {}

    /**
     * Asks for a certificate for <subdomain>.<domain> and installs it.
     *
     * @param  array{target?: ?string, grant_file?: ?string, broker?: ?string, local?: bool}  $o
     * @return array{ok: bool, message: string, fqdn: string, lines: list<string>, key_path?: string, cert_path?: string, dns?: string}
     */
    public function request(string $domain, string $subdomain, array $o = []): array
    {
        $domain = strtolower(trim($domain));
        $subdomain = strtolower(trim($subdomain));
        $fqdn = $subdomain.'.'.$domain;
        $lines = [];
        $fail = fn (string $message) => ['ok' => false, 'message' => $message, 'fqdn' => $fqdn, 'lines' => $lines];
        if (! TlsSites::isName($fqdn)) {
            return $fail(__('The name :fqdn is not a valid name.', ['fqdn' => $fqdn]));
        }

        $kc = $this->client->generateKeyAndCsr($fqdn);

        // The grant, in this order: a file from an authority, a grant delivered to this box over
        // the mesh, or a grant this box signs itself when it is an authority for the domain.
        $file = $o['grant_file'] ?? null;
        if (is_string($file) && $file !== '') {
            $loaded = json_decode((string) @file_get_contents($file), true);
            if (! is_array($loaded) || ! isset($loaded['grant'], $loaded['grant_signature'])) {
                return $fail(__('Grant file :file is missing or malformed (expected {grant, grant_signature}).', ['file' => $file]));
            }
            $grant = (array) $loaded['grant'];
            $grantSig = (string) $loaded['grant_signature'];
        } elseif (($delivered = $this->grantStore->get($fqdn)) !== null && (int) ($delivered['grant']['expires_at'] ?? 0) > now()->getTimestamp()) {
            $grant = $delivered['grant'];
            $grantSig = $delivered['grant_signature'];
            $lines[] = __('Using a cert_grant delivered to this box over the mesh for :fqdn.', ['fqdn' => $fqdn]);
        } else {
            try {
                $minted = $this->grants->mint($domain, $subdomain, $this->identity->serverId(), $this->identity->publicKey());
            } catch (Throwable $e) {
                $lines[] = __('Give a grant file from an authority, or record this box as an authority for the domain.');

                return $fail(($delivered ?? null) !== null
                    ? __('The grant for :fqdn has ended. The authority box must send a new one.', ['fqdn' => $fqdn])
                    : __('This box holds no right to the name :fqdn. The box that keeps the DNS key of the domain gives it, in the guide Certificates of this box.', ['fqdn' => $fqdn]));
            }
            $grant = $minted['grant'];
            $grantSig = $minted['grant_signature'];
        }

        $target = isset($o['target']) && $o['target'] !== '' ? (string) $o['target'] : null;
        $body = $this->client->buildRequest($grant, $grantSig, $kc['csr'], $target);
        $local = (bool) ($o['local'] ?? false);
        $brokerId = '';
        try {
            if ($local) {
                $result = $this->localBroker->issue($body);
            } else {
                $brokerId = (string) (($o['broker'] ?? null) ?: ($this->caps->holdersOf('broker.tls')[0] ?? ''));
                if ($brokerId === '') {
                    return $fail(__('This box knows no box that keeps the DNS key of the domain. Link with that box first.'));
                }
                $resp = $this->mux->reach($brokerId, 'POST', '/api/federation/cert-request', $body);
                if (! $resp->successful()) {
                    return $fail(__('The box that keeps the DNS key refused the request (answer :status).', ['status' => $resp->status()]).' '.mb_substr((string) $resp->body(), 0, 300));
                }
                $result = (array) $resp->json();
            }
        } catch (Throwable $e) {
            return $fail(__('The certificate was not issued.').' '.mb_substr($e->getMessage(), 0, 300));
        }

        $certificate = (string) ($result['certificate'] ?? '');
        $x509 = $certificate === '' ? false : @openssl_x509_read($certificate);
        if ($x509 === false || @openssl_x509_check_private_key($x509, $kc['private_key']) !== true) {
            return $fail(__('The broker answered with a certificate that does not match the key of this box. Nothing was installed.'));
        }
        $paths = $this->client->install($fqdn, $kc['private_key'], $certificate);
        $this->remember($fqdn, ['domain' => $domain, 'subdomain' => $subdomain, 'local' => $local, 'broker' => $local ? null : $brokerId, 'target' => $target]);
        try {
            $this->sites->write();
        } catch (Throwable) {
            $lines[] = __('The list of names for port 443 was not written. The box writes it again within ten minutes.');
        }

        return ['ok' => true, 'message' => __('Cert installed for :fqdn (dns: :dns).', ['fqdn' => $fqdn, 'dns' => (string) ($result['dns'] ?? 'n/a')]), 'fqdn' => $fqdn, 'lines' => $lines,
            'key_path' => $paths['key_path'], 'cert_path' => $paths['cert_path'], 'dns' => (string) ($result['dns'] ?? '')];
    }

    /**
     * Renews each certificate of this box that ends within $days days, at most MAX_PER_RUN in one
     * run. One failure does not stop the others. The old certificate stays in use until the new
     * one is installed.
     *
     * @return array{read: int, due: int, renewed: int, failed: int, lines: list<string>}
     */
    public function renewDue(?int $days = null): array
    {
        $days = max(1, $days ?? self::RENEW_DAYS);
        $out = ['read' => 0, 'due' => 0, 'renewed' => 0, 'failed' => 0, 'lines' => []];
        $limit = now()->addDays($days)->getTimestamp();
        foreach ($this->sites->pairs() as $pair) {
            if ($pair['source'] !== 'mesh' || $pair['pattern'] !== $pair['name']) {
                continue;
            }
            $how = $this->how($pair['name']);
            if ($how === null) {
                continue;
            }
            $out['read']++;
            if ($pair['expires_at'] > $limit && $pair['valid']) {
                continue;
            }
            if ($out['due'] >= self::MAX_PER_RUN) {
                break;
            }
            $out['due']++;
            $result = $this->request($how['domain'], $how['subdomain'], ['target' => $how['target'], 'local' => $how['local'], 'broker' => $how['broker']]);
            $out[$result['ok'] ? 'renewed' : 'failed']++;
            $out['lines'][] = $pair['name'].': '.($result['ok'] ? 'renewed' : $result['message']);
        }

        return $out;
    }

    /** How the certificate of this name was asked for, or null when no record is beside it. */
    public function how(string $fqdn): ?array
    {
        $data = json_decode((string) @file_get_contents($this->sites->dir().'/'.$fqdn.'.json'), true);
        if (! is_array($data) || ! is_string($data['domain'] ?? null) || ! is_string($data['subdomain'] ?? null)
            || $data['subdomain'].'.'.$data['domain'] !== $fqdn) {
            return null;
        }

        return [
            'domain' => $data['domain'], 'subdomain' => $data['subdomain'], 'local' => (bool) ($data['local'] ?? false),
            'broker' => is_string($data['broker'] ?? null) && $data['broker'] !== '' ? $data['broker'] : null,
            'target' => is_string($data['target'] ?? null) && $data['target'] !== '' ? $data['target'] : null,
        ];
    }

    private function remember(string $fqdn, array $how): void
    {
        $path = $this->sites->dir().'/'.$fqdn.'.json';
        @file_put_contents($path, json_encode($how + ['installed_at' => now()->toIso8601String()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX);
        @chmod($path, 0600);
    }
}
