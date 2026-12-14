<?php

namespace App\Services\Publishing;

use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\OAuthAccounts;

/**
 * Lane post-queue (W-0642). The opened credential of one outside account, for one send.
 *
 * PostAccounts makes it at the moment of sending, through the credential rail (Integrations::load
 * for a person's connection, CredentialAccess::open for an organization's credential). It lives
 * only inside one send. It is never stored, logged or sent to a browser.
 *
 *   accountKind   "connection": a connection of the person ($accountRef is its key, for example "mastodon.2")
 *                 "credential": an owned credential of the organization ($accountRef is its id)
 *                 "org_account": an organization account of OrgAccounts ($accountRef is its id; no secret here, only $key)
 *   secret        the opened secret: for a connection the secret saved with it, for a credential its value
 *   config        the saved settings of the connection (for example a server address). Empty for a credential.
 */
final class PostCredential
{
    /** @param  array<string, mixed>  $config */
    public function __construct(
        public readonly string $platform,
        public readonly string $ownerType,
        public readonly string $ownerId,
        public readonly string $actorId,
        public readonly string $accountKind,
        public readonly string $accountRef,
        public readonly ?string $secret,
        public readonly array $config = [],
        public readonly ?string $credentialKind = null,
        // Lane post-org-join: an organization account ("org_account") reaches its token and settings only through this key.
        public readonly ?AccountKey $key = null,
    ) {}

    /**
     * The token to call the platform with. For an account signed in at the provider (OAuth) this is
     * the access token, renewed when it is close to running out. Otherwise it is the stored secret.
     * An organization account gives its token through its key.
     */
    public function accessToken(): ?string
    {
        if ($this->key !== null) { // lane post-org-join
            return $this->key->token();
        }
        if ($this->accountKind === 'connection' && OAuthAccounts::spec($this->accountRef, $this->config) !== null) {
            return app(OAuthAccounts::class)->accessToken($this->ownerId, $this->accountRef, $this->config, $this->secret, ServiceUses::CONNECT);
        }
        if ($this->credentialKind === 'oauth') {
            $tokens = json_decode((string) $this->secret, true);

            return is_array($tokens) && is_string($tokens['access_token'] ?? null) ? $tokens['access_token'] : null;
        }

        return $this->secret;
    }

    /** Hides the secret when this object is dumped. */
    public function __debugInfo(): array
    {
        return ['platform' => $this->platform, 'ownerType' => $this->ownerType, 'accountKind' => $this->accountKind, 'secret' => $this->secret === null ? null : '(hidden)'];
    }
}
