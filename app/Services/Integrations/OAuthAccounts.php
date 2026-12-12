<?php

namespace App\Services\Integrations;

use App\Services\Auth\OidcClient;
use App\Services\Credentials\CredentialAccess;
use App\Support\CredentialVault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * An outside account connected by OAuth 2 (authorization code with PKCE).
 *
 * The person signs in at the provider and approves the listed permissions. The provider returns an
 * access token and a refresh token. Both are kept as one owned credential of kind "oauth", sealed
 * like every other stored secret. The node renews the access token before it runs out, for as long
 * as the provider honours the refresh token. Which services exist is the catalogue in Integrations.
 */
class OAuthAccounts
{
    private const RENEW_BEFORE_SECONDS = 120;

    public function __construct(private readonly CredentialAccess $access) {}

    /** The provider's addresses with the saved settings filled in, or null when it is not an OAuth service. */
    public static function spec(string $provider, array $config): ?array
    {
        $o = Integrations::provider($provider)['oauth'] ?? null;
        if (! $o) {
            return null;
        }
        $tenant = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($config['tenant'] ?? '')) ?: 'common';

        return ['authorize' => str_replace('{tenant}', $tenant, $o['authorize']), 'token' => str_replace('{tenant}', $tenant, $o['token'])] + $o;
    }

    public static function redirectUri(string $provider): string
    {
        return url("/connections/services/$provider/oauth/callback");
    }

    public function connected(array $config): bool
    {
        return ! empty($config['_token_id']) && DB::table('user_secrets')->where('id', $config['_token_id'])->exists();
    }

    /** The provider address to send the person to, or null when the service is not saved yet. */
    public function begin(Request $request, string $userId, string $provider): ?string
    {
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->first();
        $config = $row ? (json_decode((string) $row->config, true) ?: []) : [];
        $spec = self::spec($provider, $config);
        if (! $spec || empty($config['client_id'])) {
            return null;
        }
        $state = Str::random(40);
        $verifier = Str::random(64);
        $request->session()->put('oauth.connect', ['provider' => $provider, 'state' => $state, 'verifier' => $verifier, 'at' => time()]);

        return $spec['authorize'].'?'.http_build_query(($spec['extra'] ?? []) + [
            'response_type' => 'code', 'client_id' => $config['client_id'], 'redirect_uri' => self::redirectUri($provider),
            'scope' => $spec['scopes'], 'state' => $state,
            'code_challenge' => OidcClient::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        ]);
    }

    /** Exchange the returned code and store the tokens. Returns a message when it fails, null when done. */
    public function finish(Request $request, string $userId, string $provider, string $code, string $state): ?string
    {
        $flow = $request->session()->pull('oauth.connect');
        if (! is_array($flow) || ($flow['provider'] ?? null) !== $provider || ! hash_equals((string) ($flow['state'] ?? ''), $state) || time() - (int) ($flow['at'] ?? 0) > 600) {
            return 'The sign-in at the provider did not match this request. Start again.';
        }
        $c = app(Integrations::class)->load($userId, $provider);
        $spec = $c ? self::spec($provider, $c['config']) : null;
        if (! $spec) {
            return 'Save the service settings first.';
        }
        try {
            $r = Http::asForm()->timeout(15)->acceptJson()->post($spec['token'], array_filter([
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri($provider),
                'client_id' => $c['config']['client_id'] ?? '', 'client_secret' => $c['secret'], 'code_verifier' => $flow['verifier'],
            ], fn ($v) => $v !== null && $v !== ''));
        } catch (\Throwable) {
            return 'The provider did not answer.';
        }
        if (! $r->successful() || ! is_string($r->json('access_token'))) {
            return 'The provider refused the request.';
        }
        $tokenId = $this->store($userId, $provider, $this->payload($r->json(), null));
        $config = $c['config'];
        $config['_token_id'] = $tokenId;
        DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->update(['config' => json_encode($config), 'last_status' => null, 'last_message' => null, 'updated_at' => now()]);

        return null;
    }

    /** A valid access token for this person's connected account, renewed when it is close to running out. */
    public function accessToken(string $userId, string $provider, array $config, ?string $clientSecret): ?string
    {
        $row = empty($config['_token_id']) ? null : DB::table('user_secrets')->where('id', $config['_token_id'])->first();
        $tokens = $row ? json_decode((string) $this->access->open($userId, $row, 'connect'), true) : null;
        if (! is_array($tokens) || empty($tokens['access_token'])) {
            return null;
        }
        if ((int) ($tokens['expires_at'] ?? 0) - self::RENEW_BEFORE_SECONDS > time()) {
            return (string) $tokens['access_token'];
        }
        $spec = self::spec($provider, $config);
        if (! $spec || empty($tokens['refresh_token'])) {
            return null;
        }
        // One renewal at a time for a credential. A second caller waits and reads the renewed token.
        return Cache::lock('oauth-renew:'.$row->id, 20)->block(15, function () use ($row, $tokens, $spec, $config, $clientSecret, $userId) {
            $fresh = DB::table('user_secrets')->where('id', $row->id)->first();
            $now = $fresh ? json_decode((string) CredentialVault::open($fresh), true) : null;
            if (is_array($now) && (int) ($now['expires_at'] ?? 0) - self::RENEW_BEFORE_SECONDS > time()) {
                return (string) $now['access_token'];
            }
            $r = Http::asForm()->timeout(15)->acceptJson()->post($spec['token'], array_filter([
                'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'],
                'client_id' => $config['client_id'] ?? '', 'client_secret' => $clientSecret,
            ], fn ($v) => $v !== null && $v !== ''));
            if (! $r->successful() || ! is_string($r->json('access_token'))) {
                $this->access->log($row, $userId, 'renew', 'refused');

                return null;
            }
            $payload = $this->payload($r->json(), (string) $tokens['refresh_token']);
            DB::table('user_secrets')->where('id', $row->id)->update(
                CredentialVault::seal((string) $row->owner_type, (string) $row->owner_id, (string) $row->id, json_encode($payload))
                + ['expires_at' => date('c', $payload['expires_at']), 'updated_at' => now()]
            );
            $this->access->log($row, $userId, 'renew', 'ok');

            return (string) $payload['access_token'];
        });
    }

    /** Remove the stored tokens of a connection. */
    public function forget(string $userId, array $config): void
    {
        if (! empty($config['_token_id'])) {
            DB::table('user_secrets')->where('id', $config['_token_id'])->where('user_id', $userId)->where('kind', 'oauth')->delete();
        }
    }

    private function payload(array $answer, ?string $oldRefresh): array
    {
        return [
            'access_token' => (string) $answer['access_token'],
            // Some providers send a new refresh token on each renewal and some send none. Keep the newest.
            'refresh_token' => is_string($answer['refresh_token'] ?? null) ? $answer['refresh_token'] : $oldRefresh,
            'expires_at' => time() + max(60, (int) ($answer['expires_in'] ?? 3600)),
            'scope' => (string) ($answer['scope'] ?? ''),
        ];
    }

    private function store(string $userId, string $provider, array $payload): string
    {
        $name = 'oauth:'.$provider;
        $existing = DB::table('user_secrets')->where('user_id', $userId)->where('name', $name)->where('kind', 'oauth')->first();
        $id = $existing ? (string) $existing->id : (string) Str::uuid();
        $ownerType = $existing ? (string) $existing->owner_type : 'user';
        $ownerId = $existing ? (string) $existing->owner_id : $userId;
        $sealed = CredentialVault::seal($ownerType, $ownerId, $id, json_encode($payload)) + ['expires_at' => date('c', $payload['expires_at']), 'updated_at' => now()];
        $existing
            ? DB::table('user_secrets')->where('id', $id)->update($sealed)
            : DB::table('user_secrets')->insert($sealed + [
                'id' => $id, 'user_id' => $userId, 'name' => $name, 'provider' => $provider, 'kind' => 'oauth', 'hint' => null,
                'owner_type' => $ownerType, 'owner_id' => $ownerId, 'created_at' => now(),
            ]);

        return $id;
    }
}
