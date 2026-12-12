<?php

namespace App\Services\Integrations;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * The connector template repository: one JSON file per outside service in resources/connectors.
 *
 * A template says how to reach a service and nothing else: its address, how the credential is
 * presented (bearer token, header, user name and password, OAuth sign-in, client credentials, a
 * session login), one call that proves the connection, and the named calls a person may run.
 * Adding a service is adding a file. No code changes. Values in braces are filled from the settings
 * the person saved: {field}, or {field|default} when the field may be empty.
 */
final class ConnectorTemplates
{
    public const GROUPS = ['accounts' => 'Accounts', 'social' => 'Streaming and social', 'messaging' => 'Messaging', 'infra' => 'Infrastructure and web services', 'home' => 'Home and node'];

    private static ?array $all = null;

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $out = [];
        foreach (glob(resource_path('connectors/*.json')) ?: [] as $file) {
            $t = json_decode((string) file_get_contents($file), true);
            if (! is_array($t) || ! preg_match('/^[a-z][a-z0-9_]{0,14}$/', (string) ($t['id'] ?? '')) || basename($file, '.json') !== $t['id']) {
                continue;
            }
            $t += ['secret' => null, 'fields' => [], 'actions' => [], 'group' => 'infra'];
            $t['template'] = true;
            if (isset($t['oauth'])) {
                $t['oauth'] += ['api' => $t['api'] ?? '', 'ping' => $t['ping'] ?? '/', 'headers' => $t['headers'] ?? []];
            }
            $out[] = $t;
        }
        usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return self::$all = $out;
    }

    /** Fill {field} and {field|default} from the saved settings. The secret is offered only where a caller passes it. */
    public static function fill(string $text, array $config, ?string $secret = null): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)(?:\|([^}]*))?\}/', function ($m) use ($config, $secret) {
            $value = $m[1] === 'secret' ? (string) $secret : trim((string) ($config[$m[1]] ?? ''));

            return $value !== '' ? $value : ($m[2] ?? '');
        }, $text);
    }

    /** A client for a template that does not use the OAuth sign-in, or null when it cannot be built. */
    public static function client(array $t, array $config, ?string $secret, PendingRequest $req, string $cacheKey): ?PendingRequest
    {
        $auth = $t['auth'] ?? ['type' => 'none'];
        if (isset($t['reach']) || empty($t['api'])) {
            return null;
        }
        $base = rtrim(self::fill($t['api'], $config, $auth['type'] === 'path' ? $secret : null), '/');
        if (! Integrations::safeUrl($base)) {
            return null;
        }
        $req = $req->baseUrl($base)->withUserAgent((string) config('app.name', 'Statecraft').' node');
        foreach ($t['headers'] ?? [] as $name => $value) {
            $req = $req->withHeaders([$name => self::fill((string) $value, $config)]);
        }
        switch ($auth['type']) {
            case 'bearer':
                return $req->withToken((string) $secret);
            case 'header':
                $name = (string) ($auth['name'] ?? ($config[$auth['name_field'] ?? ''] ?? ''));

                return preg_match('/^[A-Za-z0-9-]{1,64}$/', $name) ? $req->withHeaders([$name => ($auth['prefix'] ?? '').$secret]) : null;
            case 'basic':
                return $req->withBasicAuth((string) ($config[$auth['username_field'] ?? ''] ?? ''), (string) $secret);
            case 'query':
                return $req->withQueryParameters([(string) $auth['name'] => (string) $secret]);
            case 'path':
            case 'none':
                return $req;
            case 'login':
            case 'client_credentials':
                $token = self::sessionToken($auth, $base, $config, $secret, $cacheKey);

                return $token === null ? null : $req->withToken($token);
        }

        return null;
    }

    /** A short-lived token from a login call or a client-credentials grant. Kept sealed in the cache until shortly before it ends. */
    private static function sessionToken(array $auth, string $base, array $config, ?string $secret, string $cacheKey): ?string
    {
        $key = 'connector-token:'.sha1($cacheKey.'|'.json_encode($config).'|'.sha1((string) $secret));
        if ($held = Cache::get($key)) {
            try {
                return Crypt::decryptString($held);
            } catch (\Throwable) {
                Cache::forget($key);
            }
        }
        $http = Http::timeout(15)->acceptJson()->withUserAgent((string) config('app.name', 'Statecraft').' node');
        if ($auth['type'] === 'login') {
            $body = array_map(fn ($v) => self::fill((string) $v, $config, $secret), $auth['body'] ?? []);
            $r = $http->post($base.$auth['path'], $body);
            $token = $r->json((string) ($auth['token_field'] ?? 'access_token'));
            $ttl = (int) ($auth['ttl'] ?? 3000);
        } else {
            $url = self::fill((string) $auth['token'], $config);
            if (! str_starts_with($url, 'https://') || ! Integrations::safeUrl($url)) {
                return null;
            }
            $r = $http->asForm()->post($url, [
                'grant_type' => 'client_credentials', 'client_id' => (string) ($config['client_id'] ?? ''), 'client_secret' => (string) $secret,
                'scope' => self::fill((string) ($auth['scope'] ?? ''), $config),
            ]);
            $token = $r->json('access_token');
            $ttl = max(60, (int) $r->json('expires_in', 3600) - 120);
        }
        if (! $r->successful() || ! is_string($token) || $token === '') {
            return null;
        }
        Cache::put($key, Crypt::encryptString($token), $ttl);

        return $token;
    }

    /**
     * Build one declared call: the method, the path with its values filled and encoded, and the body.
     *
     * @return array{method: string, path: string, body: array<string, string>}|string a message when a value is missing
     */
    public static function call(array $t, string $actionId, array $config, array $given): array|string
    {
        $action = collect($t['actions'] ?? [])->firstWhere('id', $actionId);
        if (! $action) {
            return 'This service has no such action.';
        }
        $values = [];
        foreach ($action['params'] as $p) {
            $v = is_scalar($given[$p['key']] ?? null) ? trim((string) $given[$p['key']]) : '';
            if ($v === '' && $p['required']) {
                return $p['label'].' is required.';
            }
            $values[$p['key']] = mb_substr($v, 0, 4000);
        }
        $inPath = [];
        $path = (string) preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($values, $config, &$inPath) {
            $inPath[$m[1]] = true;
            $v = (string) ($values[$m[1]] ?? ($config[$m[1]] ?? ''));

            // A whole path a person typed keeps its slashes. Any other value is one encoded segment.
            return $m[1] === 'path' ? '/'.ltrim(preg_replace('#^[a-z]+://[^/]*#i', '', $v), '/') : rawurlencode($v);
        }, (string) $action['path']);

        return ['method' => strtoupper((string) $action['method']), 'path' => $path, 'body' => array_diff_key($values, $inPath)];
    }
}
