<?php

namespace App\Services\Auth;

use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\Integrations;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * This node as an OpenID Connect client. Any provider that publishes a discovery document works
 * (Microsoft, Google, Keycloak, Authentik and so on). Authorization code flow with PKCE, state and
 * nonce. The ID token is checked in full: RS256 signature against the provider's published keys,
 * issuer, audience, nonce and expiry. The client secret is an owned credential opened only here.
 */
class OidcClient
{
    public function __construct(private readonly CredentialAccess $access) {}

    /** @return array<string, mixed>|null */
    public function discovery(object $provider): ?array
    {
        $issuer = rtrim((string) $provider->issuer, '/');
        if (! str_starts_with($issuer, 'https://') || ! Integrations::safeUrl($issuer)) {
            return null;
        }

        return Cache::remember('oidc-rp-discovery:'.sha1($issuer), 3600, function () use ($issuer) {
            $r = Http::timeout(10)->acceptJson()->get($issuer.'/.well-known/openid-configuration');
            $d = $r->successful() ? $r->json() : null;
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $k) {
                if (! is_array($d) || ! is_string($d[$k] ?? null) || ! str_starts_with($d[$k], 'https://')) {
                    return null;
                }
            }

            return $d;
        });
    }

    /** @return array{url: string, state: string, nonce: string, verifier: string}|null */
    public function begin(object $provider, string $redirectUri): ?array
    {
        $d = $this->discovery($provider);
        if ($d === null) {
            return null;
        }
        $state = Str::random(40);
        $nonce = Str::random(40);
        $verifier = Str::random(64);
        $url = $d['authorization_endpoint'].(str_contains($d['authorization_endpoint'], '?') ? '&' : '?').http_build_query([
            'response_type' => 'code', 'client_id' => $provider->client_id, 'redirect_uri' => $redirectUri,
            'scope' => $provider->scopes ?: 'openid email profile', 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        ]);

        return ['url' => $url, 'state' => $state, 'nonce' => $nonce, 'verifier' => $verifier];
    }

    /**
     * Trade the code for the ID token and return its checked claims, or null.
     *
     * @return array<string, mixed>|null
     */
    public function finish(object $provider, string $code, string $redirectUri, string $verifier, string $nonce): ?array
    {
        $d = $this->discovery($provider);
        if ($d === null) {
            return null;
        }
        $form = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'client_id' => $provider->client_id, 'code_verifier' => $verifier];
        $secret = $this->clientSecret($provider);
        if ($secret !== null) {
            $form['client_secret'] = $secret;
        }
        try {
            $r = Http::timeout(15)->asForm()->acceptJson()->post($d['token_endpoint'], $form);
        } catch (\Throwable) {
            return null;
        }
        $idToken = $r->successful() ? $r->json('id_token') : null;
        if (! is_string($idToken)) {
            return null;
        }
        $claims = $this->verify($idToken, $d);
        if ($claims === null) {
            return null;
        }
        $aud = (array) ($claims['aud'] ?? []);
        $issuerOk = hash_equals(rtrim((string) ($d['issuer'] ?? $provider->issuer), '/'), rtrim((string) ($claims['iss'] ?? ''), '/'))
            // Microsoft's shared endpoints publish a template issuer with the tenant id filled in per token.
            || (str_contains((string) ($d['issuer'] ?? ''), '{tenantid}') && isset($claims['tid'])
                && hash_equals(str_replace('{tenantid}', (string) $claims['tid'], rtrim((string) $d['issuer'], '/')), rtrim((string) ($claims['iss'] ?? ''), '/')));
        if (! $issuerOk || ! in_array((string) $provider->client_id, $aud, true)
            || ! hash_equals($nonce, (string) ($claims['nonce'] ?? '')) || (int) ($claims['exp'] ?? 0) < time() - 60
            || ! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            return null;
        }

        return $claims;
    }

    /** @return array<string, mixed>|null the claims when the RS256 signature matches a published key */
    public function verify(string $jwt, array $discovery): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $header = json_decode(self::unb64url($parts[0]), true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            return null; // the algorithm is pinned: no "none", no key confusion
        }
        foreach ([false, true] as $refetch) {
            foreach ($this->keys((string) $discovery['jwks_uri'], $refetch) as $jwk) {
                if (($jwk['kty'] ?? '') !== 'RSA' || (isset($header['kid'], $jwk['kid']) && $jwk['kid'] !== $header['kid'])) {
                    continue;
                }
                $pem = self::rsaPem(self::unb64url((string) ($jwk['n'] ?? '')), self::unb64url((string) ($jwk['e'] ?? '')));
                if (@openssl_verify($parts[0].'.'.$parts[1], self::unb64url($parts[2]), $pem, OPENSSL_ALGO_SHA256) === 1) {
                    $claims = json_decode(self::unb64url($parts[1]), true);

                    return is_array($claims) ? $claims : null;
                }
            }
        }

        return null;
    }

    private function clientSecret(object $provider): ?string
    {
        if (empty($provider->credential_id)) {
            return null; // a public client: PKCE alone
        }
        $row = DB::table('user_secrets')->where('id', $provider->credential_id)->first();
        // A domain or a certificate is never a client secret. Its sealed part stays on the node.
        // Lane org-accounts (W-0641): neither is an organization's outside account. Its tokens open only through OrgAccounts.
        if (! $row || in_array($row->kind ?? null, [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND], true)) {
            return null;
        }
        $this->access->log($row, null, 'signin', 'ok', null, (string) $provider->slug);

        return CredentialVault::open($row);
    }

    /** @return list<array<string, mixed>> */
    private function keys(string $uri, bool $refetch): array
    {
        $key = 'oidc-rp-jwks:'.sha1($uri);
        if ($refetch) {
            Cache::forget($key);
        }

        return Cache::remember($key, 3600, function () use ($uri) {
            try {
                $r = Http::timeout(10)->acceptJson()->get($uri);
            } catch (\Throwable) {
                return [];
            }

            return $r->successful() && is_array($r->json('keys')) ? $r->json('keys') : [];
        });
    }

    /** An RSA public key in PEM form from its modulus and exponent. */
    public static function rsaPem(string $n, string $e): string
    {
        $int = fn (string $b) => "\x02".self::derLen(strlen($b = (ord($b[0] ?? "\0") > 0x7F ? "\0".$b : $b))).$b;
        $seq = fn (string $b) => "\x30".self::derLen(strlen($b)).$b;
        $rsa = $seq($int(ltrim($n, "\0") ?: "\0").$int(ltrim($e, "\0") ?: "\0"));
        $spki = $seq($seq("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00")."\x03".self::derLen(strlen($rsa) + 1)."\0".$rsa);

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function derLen(int $n): string
    {
        if ($n < 0x80) {
            return chr($n);
        }
        $b = ltrim(pack('N', $n), "\0");

        return chr(0x80 | strlen($b)).$b;
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64url(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }
}
