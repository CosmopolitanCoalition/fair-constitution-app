<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\Http;

/**
 * Lane platform-posts (W-0643). Swaps the short first token of a provider for a long one.
 *
 * Meta (Facebook Pages, Instagram, Threads) gives a token that lasts about one hour after sign-in,
 * and no renewal token. The provider swaps it for a token that lasts about sixty days. Without the
 * swap a post planned for tomorrow could not go. OAuthAccounts::finish calls exchange() once, right
 * after sign-in, for a service whose connector template names an "exchange" block:
 *
 *   "exchange": {"url": "...", "grant_type": "...", "token_param": "...", "secret_param": "client_secret", "id_param": "client_id"}
 *
 * The provider takes the short token and the app secret as values of the address. That is the
 * provider's own design. The node never logs this address. When the swap fails, the short token is kept.
 * Unverified against the real service until a test account is used.
 */
final class LongLivedTokens
{
    /**
     * The token answer to store: the long token when the swap worked, else the answer as it came.
     *
     * @param  array<string, mixed>  $spec  the OAuth block of the service with the settings filled in
     * @param  array<string, mixed>  $config  the saved settings of the connection
     * @param  array<string, mixed>  $answer  the answer of the provider's token address
     * @return array<string, mixed>
     */
    public static function exchange(array $spec, array $config, ?string $clientSecret, array $answer): array
    {
        $x = $spec['exchange'] ?? null;
        if (! is_array($x) || ! is_string($answer['access_token'] ?? null) || $answer['access_token'] === '') {
            return $answer;
        }
        $url = (string) ($x['url'] ?? '');
        if (! str_starts_with($url, 'https://') || ! Integrations::safeUrl($url) || empty($x['grant_type']) || empty($x['token_param'])) {
            return $answer;
        }
        $query = ['grant_type' => (string) $x['grant_type'], (string) $x['token_param'] => $answer['access_token']];
        if ((string) $clientSecret !== '') {
            $query[(string) ($x['secret_param'] ?? 'client_secret')] = (string) $clientSecret;
        }
        if (! empty($x['id_param'])) {
            $query[(string) $x['id_param']] = (string) ($config['client_id'] ?? '');
        }
        try {
            $r = Http::timeout(15)->acceptJson()->withUserAgent((string) config('app.name', 'Statecraft').' node')->get($url, $query);
        } catch (\Throwable) {
            return $answer;
        }
        if (! $r->successful() || ! is_string($r->json('access_token')) || $r->json('access_token') === '') {
            return $answer;
        }
        $long = ['access_token' => (string) $r->json('access_token'), 'expires_in' => max(3600, (int) $r->json('expires_in', 5184000))];
        if (isset($answer['scope'])) {
            $long['scope'] = $answer['scope'];
        }
        if (is_string($answer['refresh_token'] ?? null)) {
            $long['refresh_token'] = $answer['refresh_token'];
        }

        return $long;
    }
}
