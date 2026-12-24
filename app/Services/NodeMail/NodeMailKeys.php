<?php

namespace App\Services\NodeMail;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\DomainAssets;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Message;

/**
 * Lane node-mail (W-0501): the mail signing key (DKIM) of each mail domain, kept as an owned asset
 * on the credential rail.
 *
 * A signing key is a credential of type "dkim" (credential_assets.asset_type = 'dkim'). Its private
 * key is the sealed secret of the credential row. The public key is kept in the open, in
 * certificate_pem, because it is published in the DNS. The owner is the owner of the domain: the
 * holder of an own domain, or the community of this node for the zone origin. The key is used here,
 * to sign mail of this node. No method of this class returns the private key.
 */
class NodeMailKeys
{
    public const ASSET = 'dkim';

    private const BITS = 2048;

    /** A TXT string holds at most 255 characters. The value is cut into pieces of this length. */
    private const TXT_PIECE = 250;

    public function __construct(
        private readonly NodeMailDomains $domains,
        private readonly NodeMailSettings $settings,
        private readonly DomainAssets $assets,
        private readonly AssetOwners $owners,
        private readonly CredentialAccess $access,
    ) {}

    public function ready(): bool
    {
        return $this->assets->ready();
    }

    /** The key row of a domain, without the secret, or null. */
    public function row(string $domain): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('credential_assets as a')->join('user_secrets as s', 's.id', '=', 'a.credential_id')
            ->where('a.asset_type', self::ASSET)->where('a.domain', strtolower($domain))->where('a.state', 'active')
            ->orderByDesc('a.created_at')
            ->first(['a.credential_id', 'a.domain', 'a.domain_credential_id', 'a.certificate_pem', 'a.issuer', 's.owner_type', 's.owner_id']);
    }

    /**
     * The holder of a mail domain: the owner of the own domain, or the community for the zone origin.
     *
     * @return array{type: string, id: string, domain_credential_id: ?string}|null
     */
    public function holder(string $domain): ?array
    {
        $domain = strtolower($domain);
        $own = $this->assets->verified($domain);
        if ($own !== null) {
            return ['type' => (string) $own->owner_type, 'id' => (string) $own->owner_id, 'domain_credential_id' => (string) $own->credential_id];
        }
        if ($domain === $this->domains->origin()) {
            $community = $this->owners->communityId();

            return $community === '' ? null : ['type' => 'community', 'id' => $community, 'domain_credential_id' => null];
        }

        return null;
    }

    /** May this person make the key of this domain? The person who acts for the holder may. */
    public function mayManage(User $by, string $domain): bool
    {
        $holder = $this->holder($domain);

        return $holder !== null && $this->owners->manages($by, $holder['type'], $holder['id']);
    }

    /**
     * Makes the signing key of a domain. An earlier key of the domain is retired. Returns a
     * sentence when refused, else null.
     */
    public function make(User $by, string $domain): ?string
    {
        $domain = strtolower(trim($domain));
        if (! $this->ready() || ! function_exists('openssl_pkey_new')) {
            return __('This box cannot make a signing key.');
        }
        $holder = $this->holder($domain);
        if ($holder === null || ! $this->owners->manages($by, $holder['type'], $holder['id'])) {
            return __('You cannot make the signing key of that domain.');
        }
        $key = @openssl_pkey_new(['private_key_bits' => self::BITS, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $private = '';
        if ($key === false || ! @openssl_pkey_export($key, $private)) {
            return __('The signing key could not be made.');
        }
        $details = openssl_pkey_get_details($key);
        $public = is_array($details) ? (string) ($details['key'] ?? '') : '';
        if ($public === '') {
            return __('The signing key could not be made.');
        }

        $id = (string) Str::uuid();
        $uid = (string) $by->id;
        $selector = $this->settings->selector();
        DB::transaction(function () use ($id, $uid, $holder, $domain, $private, $public, $selector) {
            DB::table('credential_assets')->where('asset_type', self::ASSET)->where('domain', $domain)->where('state', 'active')
                ->update(['state' => 'retired', 'updated_at' => now()]);
            DB::table('user_secrets')->insert(CredentialVault::seal($holder['type'], $holder['id'], $id, $private) + [
                'id' => $id, 'user_id' => $uid, 'name' => mb_substr(__('Mail signing key :domain', ['domain' => $domain]), 0, 70).' '.substr($id, 0, 8), 'provider' => 'dkim',
                'owner_type' => $holder['type'], 'owner_id' => $holder['id'], 'kind' => CredentialAccess::ASSET_KIND,
                'credential_type' => self::ASSET, 'details' => json_encode(['domain' => $domain, 'selector' => $selector]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('credential_assets')->insert([
                'credential_id' => $id, 'asset_type' => self::ASSET, 'domain' => $domain, 'domain_credential_id' => $holder['domain_credential_id'],
                // The selector is kept beside the key, so a later change of the setting does not break this key.
                'state' => 'active', 'certificate_pem' => $public, 'issuer' => $selector, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->access->log((object) ['id' => $id], $uid, 'add', 'ok', null, 'dkim');

        return null;
    }

    /**
     * The DNS record of the key of a domain, or null when the domain has no key.
     *
     * @return array{host: string, selector: string, value: string, pieces: list<string>}|null
     */
    public function record(string $domain): ?array
    {
        $row = $this->row($domain);
        if ($row === null) {
            return null;
        }
        $body = preg_replace('/-----[A-Z ]+-----|\s+/', '', (string) $row->certificate_pem);
        $value = 'v=DKIM1; k=rsa; p='.$body;
        $selector = (string) ($row->issuer ?: $this->settings->selector());

        return ['host' => $selector.'._domainkey', 'selector' => $selector, 'value' => $value, 'pieces' => str_split($value, self::TXT_PIECE)];
    }

    /** The key record as zone file text: the value cut into quoted pieces. */
    public function zoneValue(string $domain): ?string
    {
        $record = $this->record($domain);

        return $record === null ? null : implode(' ', array_map(fn ($p) => '"'.$p.'"', $record['pieces']));
    }

    /**
     * Signs a message with the key of the sender's domain. A domain with no key returns the message
     * as it is. The use is recorded on the credential. A household or organization name under this box
     * has no key of its own: its mail carries the signature of the box name above it.
     */
    public function sign(Message $message, string $domain, ?string $actorId = null): Message
    {
        $origin = $this->domains->origin();
        $row = $this->row($domain) ?? ($origin !== null && str_ends_with(strtolower($domain), '.'.$origin) ? $this->row($origin) : null);
        if ($row === null) {
            return $message;
        }
        $secret = DB::table('user_secrets')->where('id', $row->credential_id)->first();
        $private = $secret ? CredentialVault::open($secret) : null;
        if ($private === null || $private === '') {
            return $message;
        }
        $signer = new DkimSigner($private, (string) $row->domain, (string) ($row->issuer ?: $this->settings->selector()));
        $signed = $signer->sign($message);
        $this->access->log((object) ['id' => $row->credential_id], $actorId, 'sign', 'ok', null, 'dkim');

        return $signed;
    }

    /** Retires the keys of own domains that are gone or no longer proved. Returns how many. */
    public function prune(): int
    {
        if (! $this->ready() || ! Schema::hasTable('credential_assets')) {
            return 0;
        }
        $n = 0;
        $rows = DB::table('credential_assets')->where('asset_type', self::ASSET)->where('state', 'active')->whereNotNull('domain_credential_id')
            ->limit(500)->get(['credential_id', 'domain_credential_id']);
        foreach ($rows as $row) {
            $live = DB::table('credential_assets')->where('credential_id', $row->domain_credential_id)->where('state', 'verified')->exists();
            if (! $live) {
                $n += DB::table('credential_assets')->where('credential_id', $row->credential_id)->update(['state' => 'retired', 'updated_at' => now()]);
            }
        }

        return $n;
    }
}
