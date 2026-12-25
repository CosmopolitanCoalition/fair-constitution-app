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

    /** The end time written for a token whose provider names none. ServiceScopes shows no end date for it. */
    public const NO_END_SECONDS = 20 * 365 * 86400;

    public function __construct(private readonly CredentialAccess $access) {}

    /** The provider's addresses with the saved settings filled in, or null when it is not an OAuth service. */
    public static function spec(string $provider, array $config): ?array
    {
        $o = Integrations::provider($provider)['oauth'] ?? null;
        if (! $o) {
            return null;
        }
        // One service can sign in for two things that need different apps (LinkedIn: the own profile, or a Page).
        $o = ($o['modes'][self::mode($provider, $config) ?? ''] ?? []) + $o;
        $config['tenant'] = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($config['tenant'] ?? '')) ?: 'common';
        $out = $o;
        foreach (['authorize', 'token', 'api'] as $k) {
            $out[$k] = rtrim(ConnectorTemplates::fill((string) $o[$k], $config), $k === 'api' ? '/' : '');
            // A template may take the server address from the person (Mastodon). It must be a safe https address.
            if (! str_starts_with($out[$k], 'https://') || ! Integrations::safeUrl($out[$k])) {
                return null;
            }
        }

        // LinkedIn reads its version from a header, and the version follows the calendar.
        $out['headers'] = array_map(fn ($v) => str_replace('{linkedin_version}', \App\Services\Publishing\Platforms\LinkedInAdapter::version(), (string) $v), $out['headers'] ?? []);

        return $out;
    }

    /**
     * The way an account of a service is used, when the service has more than one ("modes" of its connector
     * file), or null for the first way. A chosen thing (the Page) with no written way means its way.
     */
    public static function mode(string $provider, array $config): ?string
    {
        $modes = Integrations::provider($provider)['oauth']['modes'] ?? null;
        if (! is_array($modes)) {
            return null;
        }
        $set = strtolower(trim((string) ($config[$modes['field']] ?? '')));
        if ($set === '' && trim((string) ($config[$modes['implied_by']] ?? '')) !== '') {
            $set = (string) $modes['implies'];
        }

        return is_array($modes[$set] ?? null) ? $set : null;
    }

    /**
     * The settings of a service with more than one way, made fit for the way they name. A thing that belongs to
     * the other way (the Page of an account that posts on a profile) goes. A way that does not exist is refused in
     * one sentence, so it never means a profile without a word.
     *
     * @return array<string, mixed>|string
     */
    public static function fitMode(string $provider, array $config): array|string
    {
        $p = Integrations::provider($provider);
        $modes = $p['oauth']['modes'] ?? null;
        if (! is_array($modes) || self::mode($provider, $config) !== null) {
            return $config;
        }
        if (! in_array(strtolower(trim((string) ($config[$modes['field']] ?? ''))), ['', $modes['first']], true)) {
            return __(':label is not one of the ways of this service.', ['label' => collect($p['fields'])->firstWhere('key', $modes['field'])['label'] ?? $modes['field']]);
        }
        unset($config[$modes['implied_by']]);

        return $config;
    }

    public static function redirectUri(string $provider): string
    {
        return url('/connections/services/'.Integrations::base($provider).'/oauth/callback');
    }

    public function connected(array $config): bool
    {
        // Lane credential-homes (W-0681): a stored account may be a copy held for its owner on this node.
        return ! empty($config['_token_id']) && (DB::table('user_secrets')->where('id', $config['_token_id'])->exists()
            || app(\App\Services\Credentials\Homes\HeldCredentials::class)->holds((string) $config['_token_id']));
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

        return $spec['authorize'].(str_contains($spec['authorize'], '?') ? '&' : '?').http_build_query(($spec['extra'] ?? []) + [
            'response_type' => 'code', ($spec['client_id_param'] ?? 'client_id') => $config['client_id'], 'redirect_uri' => self::redirectUri($provider),
            'scope' => \App\Services\Ads\AdAccounts::scopes($provider, \App\Services\OutsideArchive\Connected\ConnectedPosts::scopes($provider,
                \App\Services\Followers\FollowerCounts::scopes($provider, (string) $spec['scopes'], $request->query('more') === 'followers', 'connection_id', (string) $row->id),
                $request->query('more') === 'posts', 'connection_id', (string) $row->id), $request->query('more') === 'ads', 'connection_id', (string) $row->id), 'state' => $state, // W-1114
        ] + (($spec['pkce'] ?? true) ? ['code_challenge' => OidcClient::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256'] : []));
    }

    /** Exchange the returned code and store the tokens. Returns a message when it fails, null when done. */
    public function finish(Request $request, string $userId, string $provider, string $code, string $state): ?string
    {
        $flow = $request->session()->pull('oauth.connect');
        // The provider returns to the service's one address. Which of the person's accounts it is for is in the session.
        if (is_array($flow) && Integrations::base((string) ($flow['provider'] ?? '')) === Integrations::base($provider)) {
            $provider = (string) $flow['provider'];
        }
        if (! is_array($flow) || ($flow['provider'] ?? null) !== $provider || ! hash_equals((string) ($flow['state'] ?? ''), $state) || time() - (int) ($flow['at'] ?? 0) > 600) {
            return __('The sign-in at the provider did not match this request. Start again.');
        }
        $c = app(Integrations::class)->load($userId, $provider);
        $spec = $c ? self::spec($provider, $c['config']) : null;
        if (! $spec) {
            return __('Save the service settings first.');
        }
        try {
            $r = $this->tokenCall($spec, $c['config'], $c['secret'], [
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri($provider),
            ] + (($spec['pkce'] ?? true) ? ['code_verifier' => $flow['verifier']] : []));
        } catch (\Throwable) {
            return __('The provider did not answer.');
        }
        if (! $r->successful() || ! is_string($r->json('access_token'))) {
            return ProviderWords::after(__('The provider refused the request.'), ProviderWords::of($r, [$c['secret'], $code]));
        }
        // Lane platform-posts (W-0643): a provider with a short first token (Meta) swaps it for a long one here.
        $answer = \App\Services\Publishing\Platforms\LongLivedTokens::exchange($spec, $c['config'], $c['secret'], (array) $r->json());
        // Work row W-0606: the provider says which account signed in. The same account is not stored a second time.
        $who = self::whoIs($spec, (string) ($answer['access_token'] ?? ''), $c['config']);
        $twin = $who === null || ($spec['who']['twin'] ?? true) === false ? null : $this->twinOf($userId, $provider, $who['id']);
        if ($twin !== null) {
            return __(':account is stored on this box already, under the name :name. Sign in again and pick a different account at the provider.', ['account' => $who['name'] ?? __('This account'), 'name' => $twin]);
        }
        $tokenId = $this->store($userId, $provider, $this->payload($answer, null));
        $config = $c['config'];
        unset($config['_account_id'], $config['_account']);
        if ($who !== null) {
            $config['_account_id'] = $who['id'];
            $config['_account'] = $who['name'];
            $config = array_filter($config, fn ($v) => $v !== null);
        }
        $config['_token_id'] = $tokenId;
        DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->update(['config' => json_encode($config), 'last_status' => null, 'last_message' => null, 'updated_at' => now()]);
        $connectionId = (string) DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->value('id');
        \App\Services\Followers\FollowerCounts::signedIn('connection_id', $connectionId);
        \App\Services\OutsideArchive\Connected\ConnectedPosts::signedIn('connection_id', $connectionId); // W-1114

        return null;
    }

    /** The most accounts of one service that are compared at a sign-in. */
    private const COMPARED = 20;

    /**
     * The account behind an access token: its number at the provider, and its address for the person to read.
     * Null when the service names no such call or gave no answer. A sign-in never fails because of that.
     *
     * @return array{id: string, name: ?string}|null
     */
    public static function whoIs(array $spec, string $token, array $config = []): ?array
    {
        if (empty($spec['who']) || $token === '') {
            return null;
        }
        try {
            $r = Http::timeout(10)->acceptJson()->withToken($token)->withUserAgent((string) config('app.name', 'Statecraft').' node')
                ->withHeaders(array_map(fn ($v) => ConnectorTemplates::fill((string) $v, $config), $spec['headers'] ?? []))->get($spec['api'].$spec['who']['path']);
        } catch (\Throwable) {
            return null;
        }
        $id = $r->successful() ? $r->json($spec['who']['id']) : null;
        if (! is_scalar($id) || (string) $id === '') {
            return null;
        }

        return ['id' => mb_substr((string) $id, 0, 200), 'name' => self::nameIn($spec, $r)];
    }

    /** The name of the account in an answer of the "who" call, or null. The test of an account reads the same answer. */
    public static function nameIn(?array $spec, \Illuminate\Http\Client\Response $r): ?string
    {
        $name = collect((array) ($spec['who']['name'] ?? []))->map(fn ($k) => $r->json($k))->first(fn ($v) => is_string($v) && $v !== '');

        return $name === null ? null : mb_substr($name, 0, 200);
    }

    /** The name of the person's other connection of this service that holds the same account, or null. */
    private function twinOf(string $userId, string $provider, string $accountId): ?string
    {
        $base = Integrations::base($provider);
        $rows = DB::table('user_integrations')->where('user_id', $userId)->where('provider', '!=', $provider)
            ->where(fn ($q) => $q->where('provider', $base)->orWhere('provider', 'like', $base.'.%'))->orderBy('created_at')->limit(self::COMPARED)->get();
        foreach ($rows as $row) {
            $config = json_decode((string) $row->config, true) ?: [];
            if (! $this->connected($config)) {
                continue; // a card with no signed-in account holds no account
            }
            $known = $config['_account_id'] ?? null;
            if ($known === null) {
                // Stored before the box kept the number of the account: it is asked for one time.
                $c = app(Integrations::class)->load($userId, (string) $row->provider);
                $spec = $c ? self::spec((string) $row->provider, $c['config']) : null;
                $who = $spec ? self::whoIs($spec, (string) $this->accessToken($userId, (string) $row->provider, $c['config'], $c['secret']), $c['config']) : null;
                if ($who === null) {
                    continue;
                }
                $known = $who['id'];
                DB::table('user_integrations')->where('id', $row->id)->update(['config' => json_encode($config + ['_account_id' => $who['id']] + array_filter(['_account' => $who['name']]))]);
            }
            if (hash_equals((string) $known, $accountId)) {
                return (string) ($config['_label'] ?? Integrations::provider((string) $row->provider)['name'] ?? $row->provider);
            }
        }

        return null;
    }

    /**
     * A valid access token for this person's connected account, renewed when it is close to running out.
     * Lane platform-posts (W-0643): $refused is a token the provider just refused. When the stored token
     * is still that one, it is renewed now even when its end time has not come.
     */
    public function accessToken(string $userId, string $provider, array $config, ?string $clientSecret, ?string $use = null, ?string $refused = null): ?string
    {
        $row = empty($config['_token_id']) ? null : DB::table('user_secrets')->where('id', $config['_token_id'])->first();
        // Lane credential-homes (W-0681): on a home, the stored account is a copy held for its owner.
        if ($row === null && ! empty($config['_token_id'])) {
            $row = app(\App\Services\Credentials\Homes\HeldCredentials::class)->row((string) $config['_token_id']);
        }
        // Lane connections-scopes (W-0509): the token row opens for the named use the connection was loaded for,
        // or else the use in force (a page, the assistant or a routine).
        $tokens = $row ? json_decode((string) $this->access->open($userId, $row, $use ?? \App\Services\Credentials\ServiceUses::current()), true) : null;
        if (! is_array($tokens) || empty($tokens['access_token'])) {
            return null;
        }
        $stale = fn (array $t) => $refused !== null && hash_equals($refused, (string) ($t['access_token'] ?? ''));
        if ((int) ($tokens['expires_at'] ?? 0) - self::RENEW_BEFORE_SECONDS > time() && ! $stale($tokens)) {
            return (string) $tokens['access_token'];
        }
        // Lane credential-homes (W-0681): one node renews each stored account. A held copy is renewed by the node the
        // owner named, or asked from the origin. The origin asks the home the owner named, when it is not this node.
        if (($row->home_copy ?? false) === true) {
            return app(\App\Services\Credentials\Homes\HeldCredentials::class)->renewedAccessToken($row, $userId, $provider, $config, $clientSecret, $use ?? \App\Services\Credentials\ServiceUses::current());
        }
        $homes = app(\App\Services\Credentials\Homes\CredentialHomes::class);
        if ($homes->authorityOf((string) $row->id) !== null) {
            return $homes->accessTokenFromAuthority($row, $userId, $use ?? \App\Services\Credentials\ServiceUses::current());
        }
        $spec = self::spec($provider, $config);
        if (! $spec || empty($tokens['refresh_token'])) {
            return null;
        }
        $renewed = false;
        // One renewal at a time for a credential. A second caller waits and reads the renewed token.
        $token = Cache::lock('oauth-renew:'.$row->id, 20)->block(15, function () use ($row, $tokens, $spec, $config, $clientSecret, $userId, $stale, &$renewed) {
            $fresh = DB::table('user_secrets')->where('id', $row->id)->first();
            $now = $fresh ? json_decode((string) CredentialVault::open($fresh), true) : null;
            if (is_array($now) && (int) ($now['expires_at'] ?? 0) - self::RENEW_BEFORE_SECONDS > time() && ! $stale($now)) {
                return (string) $now['access_token'];
            }
            $r = $this->tokenCall($spec, $config, $clientSecret, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
            if (! $r->successful() || ! is_string($r->json('access_token'))) {
                $this->access->log($row, $userId, 'renew', 'refused');

                return null;
            }
            $payload = $this->payload($r->json(), (string) $tokens['refresh_token']);
            DB::table('user_secrets')->where('id', $row->id)->update(
                CredentialVault::seal((string) $row->owner_type, (string) $row->owner_id, (string) $row->id, json_encode($payload))
                + ['expires_at' => date('c', $payload['expires_at']), 'updated_at' => now()] + self::scopeDetails($payload)
            );
            $this->access->log($row, $userId, 'renew', 'ok');
            $renewed = true;

            return (string) $payload['access_token'];
        });
        // Lane credential-homes (W-0681): the renewed token goes to every home that holds it, so they do not fall out of step.
        if ($renewed) {
            $homes->afterChange((string) $row->id);
        }

        return $token;
    }

    /** Remove the stored tokens of a connection. */
    public function forget(string $userId, array $config): void
    {
        if (! empty($config['_token_id'])) {
            DB::table('user_secrets')->where('id', $config['_token_id'])->where('user_id', $userId)->where('kind', 'oauth')->delete();
        }
    }

    /**
     * One call to the provider's token address. Providers differ in where the app's id and secret go.
     * Lane org-accounts (W-0641): public so an organization's account signs in and renews by the same call.
     */
    public function tokenCall(array $spec, array $config, ?string $clientSecret, array $body): \Illuminate\Http\Client\Response
    {
        $http = Http::asForm()->timeout(15)->acceptJson()->withUserAgent((string) config('app.name', 'Statecraft').' node');
        $idParam = (string) ($spec['client_id_param'] ?? 'client_id');
        $clientId = (string) ($config['client_id'] ?? '');
        if (($spec['token_auth'] ?? 'body') === 'basic' && (string) $clientSecret !== '') {
            return $http->withBasicAuth($clientId, (string) $clientSecret)->post($spec['token'], $body);
        }

        return $http->post($spec['token'], array_filter($body + [$idParam => $clientId, 'client_secret' => $clientSecret], fn ($v) => $v !== null && $v !== ''));
    }

    /** The tokens to keep from one answer of the token address. Lane org-accounts (W-0641): public for the same reason. */
    public function payload(array $answer, ?string $oldRefresh): array
    {
        return [
            'access_token' => (string) $answer['access_token'],
            // Some providers send a new refresh token on each renewal and some send none. Keep the newest.
            'refresh_token' => is_string($answer['refresh_token'] ?? null) ? $answer['refresh_token'] : $oldRefresh,
            // No end and nothing to renew with: the token lasts until the provider refuses it (Mastodon).
            'expires_at' => time() + (isset($answer['expires_in']) || ! empty($answer['refresh_token']) || $oldRefresh ? max(60, (int) ($answer['expires_in'] ?? 3600)) : self::NO_END_SECONDS),
            'scope' => is_array($answer['scope'] ?? null) ? implode(' ', $answer['scope']) : (string) ($answer['scope'] ?? ''),
        ];
    }

    /**
     * Lane connections-scopes (W-0509): the permissions the provider gave, kept beside the sealed tokens in plain
     * words so the connections page shows them without opening the secret. An answer with no scope keeps the
     * last one. A box before the credential types update has no details column, and nothing is written there.
     *
     * @return array<string, string>
     */
    private static function scopeDetails(array $payload): array
    {
        $scope = trim((string) ($payload['scope'] ?? ''));
        if ($scope === '' || ! \Illuminate\Support\Facades\Schema::hasColumn('user_secrets', 'details')) {
            return [];
        }

        return ['details' => json_encode(['scope' => mb_substr($scope, 0, 2000)])];
    }

    private function store(string $userId, string $provider, array $payload): string
    {
        $name = 'oauth:'.$provider;
        $existing = DB::table('user_secrets')->where('user_id', $userId)->where('name', $name)->where('kind', 'oauth')->first();
        $id = $existing ? (string) $existing->id : (string) Str::uuid();
        $ownerType = $existing ? (string) $existing->owner_type : 'user';
        $ownerId = $existing ? (string) $existing->owner_id : $userId;
        $sealed = CredentialVault::seal($ownerType, $ownerId, $id, json_encode($payload)) + ['expires_at' => date('c', $payload['expires_at']), 'updated_at' => now()] + self::scopeDetails($payload);
        $existing
            ? DB::table('user_secrets')->where('id', $id)->update($sealed)
            : DB::table('user_secrets')->insert($sealed + [
                'id' => $id, 'user_id' => $userId, 'name' => $name, 'provider' => $provider, 'kind' => 'oauth', 'hint' => null,
                'owner_type' => $ownerType, 'owner_id' => $ownerId, 'created_at' => now(),
            ]);

        return $id;
    }
}
