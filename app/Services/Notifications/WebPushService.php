<?php

namespace App\Services\Notifications;

use App\Support\CredentialVault;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;

class WebPushService
{
    /** Browser push endpoints only: never turn a subscription into an SSRF proxy. */
    public static function validEndpoint(string $endpoint): bool
    {
        $url = parse_url($endpoint);
        if (! $url || ($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass'])
            || isset($url['fragment']) || (isset($url['port']) && $url['port'] !== 443)) {
            return false;
        }
        $host = strtolower($url['host'] ?? '');

        return $host === 'fcm.googleapis.com'
            || $host === 'updates.push.services.mozilla.com'
            || $host === 'updates-autopush.push.services.mozilla.com'
            || $host === 'web.push.apple.com'
            || str_ends_with($host, '.notify.windows.com');
    }

    /** The owner of the push key in the credential vault: this box itself, not a person. */
    private const VAULT_OWNER_TYPE = 'node';

    private const VAULT_OWNER_ID = '00000000-0000-4000-8000-00000000a548';

    /** The id the sealed key is bound to. A sealed value copied to another row does not open. */
    private const VAULT_CREDENTIAL_ID = 'web-push-private-key';

    /**
     * One durable key pair per installation, made on this box. Never regenerate on deploy or restart.
     * The private key is sealed in the credential vault (W-0548): a data key seals it, the key of
     * this box wraps the data key, and the application key wraps the key of this box. It is in no
     * file of the repository and in no environment file. A key stored by the first scheme is moved
     * into the vault the first time it is read.
     */
    public function keys(): array
    {
        $row = DB::table('web_push_keys')->find(1);
        if (! $row) {
            $keys = VAPID::createVapidKeys();
            DB::table('web_push_keys')->insertOrIgnore(['id' => 1, 'public_key' => $keys['publicKey']] + $this->sealed($keys['privateKey']));
            $row = DB::table('web_push_keys')->find(1);
        }

        return ['publicKey' => $row->public_key, 'privateKey' => $this->privateKey($row), 'subject' => config('app.url')];
    }

    /** The public key alone. Pages and answers use this, so the private key is never opened for them. */
    public function publicKey(): string
    {
        return (string) (DB::table('web_push_keys')->where('id', 1)->value('public_key') ?? $this->keys()['publicKey']);
    }

    /** The columns that hold a private key: sealed in the vault when the vault is there. */
    private function sealed(string $privateKey): array
    {
        if (! self::vaultReady()) {
            return ['private_key' => Crypt::encryptString($privateKey)];
        }
        $sealed = CredentialVault::seal(self::VAULT_OWNER_TYPE, self::VAULT_OWNER_ID, self::VAULT_CREDENTIAL_ID, $privateKey);

        return ['private_key' => '', 'sealed_key' => $sealed['ciphertext'], 'wrapped_key' => $sealed['wrapped_key']];
    }

    private function privateKey(object $row): string
    {
        if (! empty($row->sealed_key)) {
            $plain = CredentialVault::open((object) [
                'id' => self::VAULT_CREDENTIAL_ID, 'user_id' => null, 'ciphertext' => $row->sealed_key, 'wrapped_key' => $row->wrapped_key,
                'owner_type' => self::VAULT_OWNER_TYPE, 'owner_id' => self::VAULT_OWNER_ID,
            ]);
            if ($plain === null) {
                throw new \RuntimeException(__('The push key of this box cannot be opened.'));
            }

            return $plain;
        }
        $plain = Crypt::decryptString((string) $row->private_key);
        if (self::vaultReady()) {
            // Move the key into the vault. The update only matches a row that is not moved yet.
            DB::table('web_push_keys')->where('id', 1)->whereNull('sealed_key')->update($this->sealed($plain));
        }

        return $plain;
    }

    /** True when the database has the vault tables and the two sealed columns. A yes is kept for each process and connection; a no is read again. */
    private static function vaultReady(): bool
    {
        return (self::$vault[DB::getDefaultConnection()] ?? false) ?: (self::$vault[DB::getDefaultConnection()] = Schema::hasTable('credential_owner_keys') && Schema::hasColumn('web_push_keys', 'sealed_key'));
    }

    /** @var array<string, bool> */
    private static array $vault = [];

    /** Forgets what was read about the vault tables. Tests that build the tables call this. */
    public static function reset(): void
    {
        self::$vault = [];
    }

    /** Injectable transport for tests; only vendor-acknowledged sends count as accepted. */
    public function send(array $subscription, array $payload): string
    {
        if (! self::validEndpoint($subscription['endpoint'] ?? '')) {
            return 'invalid';
        }
        // A call is sent with high urgency and a short life: a call nobody saw in a minute is over.
        $urgent = ! empty($payload['urgent']);
        $push = new WebPush(['VAPID' => $this->keys()], $urgent ? ['TTL' => 60, 'urgency' => 'high'] : ['TTL' => 300, 'urgency' => 'normal'], 5,
            ['allow_redirects' => false, 'connect_timeout' => 3] + $this->httpOptions());
        // Safari requires the current RFC 8291 encoding; the library's compatibility default is aesgcm.
        $report = $push->sendOneNotification(Subscription::create(array_replace($subscription, ['contentEncoding' => 'aes128gcm'])), json_encode($payload, JSON_THROW_ON_ERROR));
        if ($report->isSubscriptionExpired()) {
            return 'expired';
        }
        $status = $report->getResponse()?->getStatusCode();

        return $report->isSuccess() && $status >= 200 && $status < 300 ? 'accepted' : 'retry';
    }

    /** Test transports may supply an HTTP handler without bypassing encryption or redirect policy. */
    protected function httpOptions(): array
    {
        return [];
    }
}
