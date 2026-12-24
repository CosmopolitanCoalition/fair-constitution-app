<?php

namespace App\Services\NodeMail;

use App\Models\FederationPeer;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\DomainAssets;
use App\Services\NodeMail\Dns\MailDnsLookup;
use App\Services\NodeMail\Dns\SystemMailDnsLookup;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * W-0501: which linked box holds the mail of an own domain (for example example.org), so an address
 * of that domain goes over the mesh with the same text it has for mail.
 *
 * An own domain is not a place in the community tree, so its box says so itself: its signed reach
 * document lists each own domain that has a mail signing key. A box could list a domain that is not
 * its own and take the mail of other people. So each entry carries a proof: the domain name and the box
 * id, signed with the mail signing key of the domain. The public half of that key stands in the public DNS
 * of the domain, where only the holder of the domain can write. A reader checks the proof with it.
 *
 * An entry with no proof, a wrong proof, or a DNS that does not answer is not used. The mail then goes
 * out as plain mail, as before. Only a box this node trusts is read.
 */
class MailDomainClaims
{
    /** The most domains one document lists, and the most this node reads from one. */
    private const MAX = 16;

    /** The most trusted boxes whose entries for one domain are checked. */
    private const MAX_BOXES = 5;

    private const GOOD_SECONDS = 3600;

    private const BAD_SECONDS = 600;

    public function __construct(
        private readonly NodeMailSettings $settings,
        private readonly NodeMailKeys $keys,
        private readonly DomainAssets $assets,
        private readonly CredentialAccess $access,
    ) {}

    /** @return list<array{domain: string, selector: string, proof: string}> the entries of this box */
    public function mine(string $serverId): array
    {
        if ($serverId === '' || ! $this->settings->enabled() || ! $this->keys->ready()) {
            return [];
        }
        $rows = DB::table('credential_assets')->where('asset_type', NodeMailKeys::ASSET)->where('state', 'active')->whereNotNull('domain_credential_id')
            ->orderBy('domain')->limit(self::MAX)->get(['credential_id', 'domain', 'issuer']);
        $out = [];
        foreach ($rows as $row) {
            $domain = strtolower((string) $row->domain);
            if ($this->assets->verified($domain) === null) {
                continue;
            }
            $proof = Cache::remember('mail-claim:'.$row->credential_id.':'.$serverId, now()->addDays(7), fn () => $this->sign((string) $row->credential_id, $domain, $serverId));
            if (is_string($proof) && $proof !== '') {
                $out[] = ['domain' => $domain, 'selector' => (string) ($row->issuer ?: $this->settings->selector()), 'proof' => $proof];
            }
        }

        return $out;
    }

    /**
     * Keeps the entries of another box that have the right form. The proof is checked when one is used.
     *
     * @return list<array{domain: string, selector: string, proof: string}>
     */
    public static function clean(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? array_slice(array_values($list), 0, self::MAX) : [] as $e) {
            $text = fn (string $k) => is_array($e) && is_string($e[$k] ?? null) ? $e[$k] : '';
            $domain = strtolower($text('domain'));
            if (self::isDomain($domain) && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $text('selector')) === 1
                && strlen($text('proof')) <= 1400 && preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $text('proof')) === 1) {
                $out[] = ['domain' => $domain, 'selector' => $text('selector'), 'proof' => $text('proof')];
            }
        }

        return $out;
    }

    /** @return list<string> the ids of the trusted boxes that proved they hold this domain */
    public function boxes(string $domain): array
    {
        $domain = strtolower(trim($domain, '. '));
        if (! self::isDomain($domain)) {
            return [];
        }
        try {
            $peers = FederationPeer::query()->orderBy('created_at')->limit(500)->get();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        $checked = 0;
        foreach ($peers as $peer) {
            $entry = collect(self::clean(((array) (((array) ($peer->metadata ?? []))['reach'] ?? []))['mail_domains'] ?? []))->firstWhere('domain', $domain);
            if ($entry === null || ! $peer->isTrusted() || (string) $peer->public_key === '' || $checked >= self::MAX_BOXES) {
                continue;
            }
            $checked++;
            if ($this->proved($entry, (string) $peer->server_id)) {
                $out[] = (string) $peer->server_id;
            }
        }

        return $out;
    }

    /** @param array{domain: string, selector: string, proof: string} $entry */
    private function proved(array $entry, string $serverId): bool
    {
        $key = 'mail-claim-ok:'.sha1(implode('|', $entry).'|'.$serverId);
        $kept = Cache::get($key);
        if ($kept !== null) {
            return $kept === 'yes';
        }
        $ok = $this->verdict($entry, $serverId) === true;
        Cache::put($key, $ok ? 'yes' : 'no', $ok ? self::GOOD_SECONDS : self::BAD_SECONDS);

        return $ok;
    }

    /**
     * W-0501: the entry of one domain of this box, also for the name of the box itself, which stands in no
     * reach document. MailPath sends it to the box that carries the mail. Null when the domain has no key.
     *
     * @return array{domain: string, selector: string, proof: string}|null
     */
    public function entryFor(string $domain, string $serverId): ?array
    {
        $domain = strtolower(trim($domain, '. '));
        $row = $serverId === '' ? null : $this->keys->row($domain);
        $proof = $row === null ? null : $this->sign((string) $row->credential_id, $domain, $serverId);

        return $proof === null ? null : ['domain' => $domain, 'selector' => (string) ($row->issuer ?: $this->settings->selector()), 'proof' => $proof];
    }

    /**
     * Reads the DNS of the domain now, with no kept answer. Null when the DNS does not answer.
     *
     * @param  array{domain: string, selector: string, proof: string}  $entry
     */
    public function verdict(array $entry, string $serverId): ?bool
    {
        $dns = app()->bound(MailDnsLookup::class) ? app(MailDnsLookup::class) : new SystemMailDnsLookup;
        $texts = $dns->records($entry['selector'].'._domainkey.'.$entry['domain'], 'TXT');
        foreach ($texts ?? [] as $text) {
            // A key with an empty "p=" is a key its holder took back.
            if (preg_match('/(?:^|;)\s*p\s*=\s*([A-Za-z0-9+\/=\s]+)/', $text, $m) !== 1) {
                continue;
            }
            $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split((string) preg_replace('/\s+/', '', $m[1]), 64, "\n").'-----END PUBLIC KEY-----';
            $public = @openssl_pkey_get_public($pem);
            if ($public !== false && openssl_verify(self::text($entry['domain'], $serverId), (string) base64_decode($entry['proof'], true), $public, OPENSSL_ALGO_SHA256) === 1) {
                return true;
            }
        }

        return $texts === null ? null : false;
    }

    /** The proof, or null when the key cannot be opened now. A null is not kept, so the next document tries again. */
    private function sign(string $credentialId, string $domain, string $serverId): ?string
    {
        $secret = DB::table('user_secrets')->where('id', $credentialId)->first();
        $private = $secret ? CredentialVault::open($secret) : null;
        $signature = '';
        if ($private === null || $private === '' || ! @openssl_sign(self::text($domain, $serverId), $signature, $private, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $this->access->log((object) ['id' => $credentialId], null, 'sign', 'ok', null, 'mail domain proof');

        return base64_encode($signature);
    }

    /** The signed text. The first line keeps it apart from every mail this key signs. */
    private static function text(string $domain, string $serverId): string
    {
        return "cga-mail-domain-v1\n".$domain."\n".strtolower($serverId);
    }

    private static function isDomain(string $domain): bool
    {
        return strlen($domain) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domain) === 1;
    }
}
