<?php

namespace App\Services\Credentials;

use App\Services\Credentials\Domains\AcmeDelegation;
use App\Services\Credentials\Domains\CertificateIssuer;
use App\Services\Credentials\Domains\CertificateKeys;
use App\Services\Federation\MultiplexClient;
use App\Services\Node\ReachDocument;
use App\Services\Node\TlsSites;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;

/**
 * W-0498 - the own domains this box serves on port 443.
 *
 * Two kinds of domain are served, each with its own certificate file in the folder domains/ of
 * the certificate folder (TlsSites):
 *
 *   held    a verified domain that is listed on this box. Its newest issued certificate is
 *           written to the folder. The key is opened from the vault for that one write.
 *   hosted  a verified domain that another box holds and granted to this box. This box asks the
 *           holding box for its list (hostedFor on that side), makes its own key, and gets its own
 *           certificate by the same challenge delegation. A small file beside the certificate
 *           names the holding box. No private key passes between boxes.
 *
 * syncServed() puts the folder in step: a domain that is no longer verified, whose certificate is
 * revoked or removed, or whose grant ended has its files removed. Then the list for the TLS
 * service is written again, so the box stops serving the name.
 */
class DomainHosting
{
    /** The most domains of one kind this box serves. */
    private const MAX_DOMAINS = 200;

    /** The most linked boxes one run asks for their list. */
    private const MAX_HOLDERS = 20;

    public function __construct(
        private readonly DomainAssets $assets,
        private readonly TlsSites $sites,
        private readonly ReachDocument $reach,
    ) {}

    /**
     * Puts the certificate files of held domains in step with the stored certificates, and writes
     * the list for the TLS service.
     *
     * @return array{held: int, written: int, removed: int, sites: int}
     */
    public function syncServed(): array
    {
        $out = ['held' => 0, 'written' => 0, 'removed' => 0, 'sites' => 0];
        $dir = $this->sites->domainsDir();
        $keep = [];
        if ($this->assets->ready()) {
            $domains = DB::table('credential_assets')->where('asset_type', 'domain')->where('state', 'verified')
                ->orderBy('domain')->limit(self::MAX_DOMAINS)->get(['credential_id', 'domain']);
            foreach ($domains as $domain) {
                $name = (string) $domain->domain;
                if (! TlsSites::isName($name)) {
                    continue;
                }
                $cert = DB::table('credential_assets as a')->join('user_secrets as s', 's.id', '=', 'a.credential_id')
                    ->where('a.asset_type', 'certificate')->where('a.domain_credential_id', $domain->credential_id)
                    ->where('a.state', CertificateIssuer::ISSUED)->where('a.expires_at', '>', now())
                    ->orderByDesc('a.expires_at')->first(['a.certificate_pem', 's.id', 's.user_id', 's.ciphertext', 's.wrapped_key', 's.owner_type', 's.owner_id']);
                if ($cert === null || ! is_string($cert->certificate_pem)) {
                    continue;
                }
                $key = CredentialVault::open($cert);
                if (! is_string($key) || CertificateKeys::read($cert->certificate_pem, $key) === null) {
                    continue;
                }
                $out['held']++;
                $keep[$name] = true;
                if ($this->writePair($dir, $name, $cert->certificate_pem, $key)) {
                    $out['written']++;
                }
                // A held domain is not also a hosted one.
                @unlink($dir.'/'.$name.'.json');
            }
        }
        // Files of a domain that is no longer held are removed. A hosted domain keeps its files: pullHosted() decides on those.
        foreach (glob($dir.'/*.crt') ?: [] as $crt) {
            $name = basename($crt, '.crt');
            if (! isset($keep[$name]) && ! is_file($dir.'/'.$name.'.json')) {
                $this->removePair($dir, $name);
                $out['removed']++;
            }
        }
        $out['sites'] = count($this->sites->write()['sites']);

        return $out;
    }

    /** The same, for a caller that must not fail when the folder cannot be written (a page request). */
    public function syncServedQuietly(): void
    {
        try {
            $this->syncServed();
        } catch (\Throwable) {
            // The scheduled run of node:tls-sites writes the files and the list.
        }
    }

    /**
     * The holding side. The verified domains of this box that are granted to the asking box, with
     * the CNAME record of each.
     *
     * @return list<array{domain: string, delegation: ?array{type: string, host: string, value: string}}>
     */
    public function hostedFor(string $serverId): array
    {
        if (! $this->assets->ready()) {
            return [];
        }
        $rows = DB::table('credential_grants as g')->join('credential_assets as a', 'a.credential_id', '=', 'g.credential_id')
            ->where('g.grantee_type', DomainAssets::BOX_GRANTEE)->where('g.grantee_id', strtolower($serverId))->whereNull('g.revoked_at')
            ->where(fn ($q) => $q->whereNull('g.expires_at')->orWhere('g.expires_at', '>', now()))
            ->where('a.asset_type', 'domain')->where('a.state', 'verified')
            ->orderBy('a.domain')->limit(self::MAX_DOMAINS)->pluck('a.domain')->all();
        $delegation = app(AcmeDelegation::class);

        return array_map(fn ($domain) => ['domain' => (string) $domain, 'delegation' => $delegation->record((string) $domain)], array_values(array_unique($rows)));
    }

    /**
     * The hosting side. Asks each trusted linked box for the domains it granted to this box. For a
     * listed domain with no certificate here, or one that ends soon, this box asks its own issuer
     * for a certificate with a key made here. A domain that its holding box no longer lists has
     * its files removed. A box that gives no answer changes nothing.
     *
     * @return array{asked: int, answered: int, listed: int, issued: int, waiting: int, removed: int}
     */
    public function pullHosted(): array
    {
        $out = ['asked' => 0, 'answered' => 0, 'listed' => 0, 'issued' => 0, 'waiting' => 0, 'removed' => 0];
        $dir = $this->sites->domainsDir();
        $renewBefore = now()->addDays(max(1, (int) config('cga.own_domains.acme.renew_days', DomainAssets::SOON_DAYS)))->getTimestamp();
        $pairs = [];
        foreach ($this->sites->pairs() as $pair) {
            if ($pair['source'] === 'domain') {
                $pairs[$pair['name']] = $pair;
            }
        }
        $mux = app(MultiplexClient::class);
        foreach ($this->reach->pinnedPeers() as $id => $peer) {
            if (! $peer['trusted']) {
                continue;
            }
            if ($out['asked'] >= self::MAX_HOLDERS) {
                break;
            }
            $out['asked']++;
            try {
                $resp = $mux->reach((string) $id, 'POST', '/api/federation/hosted-domains', []);
                $listed = $resp->successful() ? $resp->json('domains') : null;
            } catch (\Throwable) {
                $listed = null;
            }
            if (! is_array($listed)) {
                continue;
            }
            $out['answered']++;
            $names = [];
            foreach (array_slice($listed, 0, self::MAX_DOMAINS) as $entry) {
                $name = strtolower((string) ($entry['domain'] ?? ''));
                // A name inside the mesh tree, or a domain this box holds itself, is not taken from another box.
                if (! TlsSites::isName($name) || $this->assets->cleanDomain($name) !== $name || $this->assets->verified($name) !== null) {
                    continue;
                }
                $names[$name] = true;
                $out['listed']++;
                $holder = $this->holderOf($dir, $name);
                if ($holder !== null && $holder !== (string) $id) {
                    continue;
                }
                $have = $pairs[$name] ?? null;
                if ($have !== null && $have['valid'] && $have['expires_at'] > $renewBefore) {
                    continue;
                }
                $answer = $this->assets->ask($name);
                if ($answer['state'] !== CertificateIssuer::ISSUED) {
                    $out['waiting']++;

                    continue;
                }
                $this->writePair($dir, $name, (string) $answer['certificate'], (string) $answer['private_key']);
                @file_put_contents($dir.'/'.$name.'.json', json_encode(['holder' => (string) $id, 'issued_at' => now()->toIso8601String()])."\n", LOCK_EX);
                $out['issued']++;
            }
            // The holding box answered. A domain it no longer lists is no longer hosted here.
            foreach (glob($dir.'/*.json') ?: [] as $file) {
                $name = basename($file, '.json');
                if ($this->holderOf($dir, $name) === (string) $id && ! isset($names[$name])) {
                    $this->removePair($dir, $name);
                    $out['removed']++;
                }
            }
        }
        if ($out['issued'] > 0 || $out['removed'] > 0) {
            $this->sites->write();
        }

        return $out;
    }

    private function holderOf(string $dir, string $name): ?string
    {
        $data = json_decode((string) @file_get_contents($dir.'/'.$name.'.json'), true);

        return is_array($data) && is_string($data['holder'] ?? null) ? $data['holder'] : null;
    }

    /** Writes the two files of a domain when they differ from what is there. The key file is for the owner of the folder only. */
    private function writePair(string $dir, string $name, string $certificate, string $key): bool
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('The folder for the certificates of own domains cannot be made.'));
        }
        $crt = $dir.'/'.$name.'.crt';
        $keyFile = $dir.'/'.$name.'.key';
        if (is_file($crt) && is_file($keyFile) && hash_equals((string) @file_get_contents($crt), $certificate) && hash_equals((string) @file_get_contents($keyFile), $key)) {
            return false;
        }
        // The key is written first, so the TLS service never sees a new certificate with an old key.
        file_put_contents($keyFile, $key, LOCK_EX);
        @chmod($keyFile, 0600);
        file_put_contents($crt, $certificate, LOCK_EX);

        return true;
    }

    private function removePair(string $dir, string $name): void
    {
        foreach (['.crt', '.key', '.json'] as $end) {
            @unlink($dir.'/'.$name.$end);
        }
    }
}
