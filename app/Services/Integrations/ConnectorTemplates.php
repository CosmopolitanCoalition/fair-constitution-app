<?php

namespace App\Services\Integrations;

use App\Support\Words;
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
    private static ?array $all = null;

    /** @return array<string, string> the names of the groups, in the language of the person */
    public static function groups(): array
    {
        return ['accounts' => __('Accounts'), 'social' => __('Streaming and social'), 'messaging' => __('Messaging'), 'devices' => __('Devices on your network'), 'infra' => __('Infrastructure and web services'), 'home' => __('Home and box')];
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return array_map(self::worded(...), self::read());
    }

    /** One template by its id, or null. */
    public static function find(string $id): ?array
    {
        foreach (self::read() as $t) {
            if ($t['id'] === $id) {
                return self::worded($t);
            }
        }

        return null;
    }

    /**
     * The template with its text for a person in the language of that person: its name, what it does, the
     * name of its secret, and the names of its settings, calls and call values. Everything else is for the
     * service (a header name, a path) and stays as it is.
     */
    private static function worded(array $t): array
    {
        foreach (['name', 'does', 'secret'] as $k) {
            $t[$k] = Words::of($t[$k] ?? null);
        }
        $t['fields'] = array_map(fn ($f) => ['label' => Words::of($f['label'] ?? $f['key'])] + $f, $t['fields']);
        $t['actions'] = array_map(fn ($a) => ['name' => Words::of($a['name'] ?? $a['id'])] + (isset($a['params'])
            ? ['params' => array_map(fn ($p) => ['label' => Words::of($p['label'] ?? $p['key'])] + $p, $a['params'])] : []) + $a, $t['actions']);

        return $t;
    }

    /** @return list<array<string, mixed>> the files as they are written, read once */
    private static function read(): array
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
        if (($t['tls'] ?? '') === 'lan') {
            // A device on the home network signs its own certificate. The call stays on that network.
            $req = $req->withoutVerifying();
        }
        foreach ($t['headers'] ?? [] as $name => $value) {
            $req = $req->withHeaders([$name => self::fill((string) $value, $config)]);
        }
        switch ($auth['type']) {
            case 'bearer':
                return $req->withToken((string) $secret);
            case 'header':
                if (isset($auth['or_session']) && self::byAccount($t, $config)) {
                    return self::withSession($req, $auth['or_session'] + ['lan' => ($t['tls'] ?? '') === 'lan'], $base, $config, (string) $secret, $cacheKey);
                }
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

    /** Does the person sign in to this service with an account in place of a key? Then the account name is filled in. */
    public static function byAccount(array $t, array $config): bool
    {
        $field = (string) ($t['auth']['or_session']['field'] ?? '');

        return $field !== '' && trim((string) ($config[$field] ?? '')) !== '';
    }

    /**
     * W-0739: a client that signs in with an account and carries the cookies of that session. For a service
     * that makes no key, for example a UniFi Network application a person hosts themselves. The cookies are kept
     * sealed for a short time. When the service ended the session, one new sign-in is made.
     */
    private static function withSession(PendingRequest $req, array $s, string $base, array $config, string $secret, string $cacheKey): ?PendingRequest
    {
        $cookies = self::sessionCookies($s, $base, $config, $secret, $cacheKey);
        if ($cookies === null) {
            return null;
        }

        return $req->withHeaders(['Cookie' => $cookies])->retry(2, 0, function ($e, PendingRequest $again) use ($s, $base, $config, $secret, $cacheKey) {
            if (! $e instanceof \Illuminate\Http\Client\RequestException || $e->response->status() !== 401) {
                return false;
            }
            $new = self::sessionCookies($s, $base, $config, $secret, $cacheKey, true);
            if ($new === null) {
                return false;
            }
            $again->replaceHeaders(['Cookie' => $new]);

            return true;
        }, false);
    }

    /** The cookies of a signed-in session, or null when the service refused the account. A refusal is not tried again for two minutes, so the account is not locked. */
    private static function sessionCookies(array $s, string $base, array $config, string $secret, string $cacheKey, bool $fresh = false): ?string
    {
        $key = 'connector-session:'.sha1($cacheKey.'|'.json_encode($config).'|'.sha1($secret));
        $held = Cache::get($key);
        if ($held === 'refused') {
            return null;
        }
        if ($held && ! $fresh) {
            try {
                return Crypt::decryptString($held);
            } catch (\Throwable) {
                Cache::forget($key);
            }
        }
        $body = array_map(fn ($v) => self::fill((string) $v, $config, $secret), $s['body'] ?? []);
        $refused = false;
        foreach ((array) $s['paths'] as $path) {
            $http = Http::timeout(15)->acceptJson()->withoutRedirecting()->withUserAgent((string) config('app.name', 'Statecraft').' node');
            $r = (empty($s['lan']) ? $http : $http->withoutVerifying())->post($base.$path, $body);
            $pairs = [];
            foreach ($r->cookies()->toArray() as $c) {
                $pairs[] = $c['Name'].'='.$c['Value'];
            }
            if ($r->successful() && $pairs !== []) {
                $cookies = implode('; ', $pairs);
                Cache::put($key, Crypt::encryptString($cookies), max(60, (int) ($s['ttl'] ?? 1200)));

                return $cookies;
            }
            $refused = $refused || in_array($r->status(), [400, 401, 403, 429], true);
        }
        if ($refused) {
            Cache::put($key, 'refused', 120);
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

    /** The call roles a spoken command can ask of a device. A template marks an action with one of them. */
    public const ROLES = ['power_on', 'power_off', 'play', 'pause', 'stop', 'next', 'previous', 'volume_up', 'volume_down', 'mute', 'unmute', 'set_volume', 'play_media'];

    /**
     * Build one declared call: the method, the path with its values filled and encoded, and the body.
     *
     * The body is one of three: the person's values as they are, a JSON shape the template gives ("json"),
     * or a UPnP SOAP envelope ("soap": service type, action name, arguments).
     *
     * @return array{method: string, path: string, body: array<string, mixed>, raw: ?string, content_type: ?string, headers: array<string, string>}|string a message when a value is missing
     */
    public static function call(array $t, string $actionId, array $config, array $given): array|string
    {
        $action = collect($t['actions'] ?? [])->firstWhere('id', $actionId);
        if (! $action) {
            return __('This service has no such action.');
        }
        $values = [];
        $types = [];
        foreach ($action['params'] ?? [] as $p) {
            $v = is_scalar($given[$p['key']] ?? null) ? trim((string) $given[$p['key']]) : '';
            if ($v === '' && ! empty($p['required'])) {
                return __(':label is required.', ['label' => $p['label']]);
            }
            if ($v !== '' && ($p['type'] ?? '') === 'number' && ! is_numeric($v)) {
                return __(':label must be a number.', ['label' => $p['label']]);
            }
            $values[$p['key']] = mb_substr($v, 0, 4000);
            $types[$p['key']] = $p['type'] ?? 'text';
        }
        $inPath = [];
        $path = (string) preg_replace_callback('/\{([a-z_]+)(?:\|([^}]*))?\}/', function ($m) use ($values, $config, &$inPath) {
            $inPath[$m[1]] = true;
            $v = (string) ($values[$m[1]] ?? ($config[$m[1]] ?? ''));
            $v = $v !== '' ? $v : (string) ($m[2] ?? '');

            // A whole path a person typed keeps its slashes. Any other value is one encoded segment.
            return $m[1] === 'path' || str_ends_with($m[1], '_path') ? '/'.ltrim(preg_replace('#^[a-z]+://[^/]*#i', '', $v), '/') : rawurlencode($v);
        }, (string) $action['path']);
        $out = ['method' => strtoupper((string) $action['method']), 'path' => $path, 'body' => array_diff_key($values, $inPath), 'raw' => null, 'content_type' => null, 'headers' => []];
        if (isset($action['json'])) {
            // A leaf that is exactly one value in braces keeps that value's type: a number stays a number.
            $shape = function ($node) use (&$shape, $values, $types, $config) {
                if (is_array($node)) {
                    return array_map($shape, $node);
                }
                if (is_string($node) && preg_match('/^\{([a-z_]+)\}$/', $node, $m) && isset($values[$m[1]])) {
                    $v = $values[$m[1]];

                    return match ($types[$m[1]]) {
                        'number' => $v + 0,
                        'boolean' => in_array(strtolower($v), ['1', 'true', 'on', 'yes'], true),
                        default => $v,
                    };
                }

                return is_string($node) ? self::fill($node, $values + $config) : $node;
            };
            $out['body'] = $shape($action['json']);
        } elseif (isset($action['soap'])) {
            $s = $action['soap'];
            $args = '';
            foreach ($s['args'] ?? [] as $name => $value) {
                $args .= "<{$name}>".htmlspecialchars(self::fill((string) $value, $values + $config), ENT_XML1)."</{$name}>";
            }
            $out['raw'] = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">'
                ."<s:Body><u:{$s['action']} xmlns:u=\"{$s['service']}\">{$args}</u:{$s['action']}></s:Body></s:Envelope>";
            $out['content_type'] = 'text/xml; charset="utf-8"';
            $out['headers'] = ['SOAPACTION' => "\"{$s['service']}#{$s['action']}\""];
        }

        return $out;
    }

    /** Send a call that call() built. */
    public static function send(PendingRequest $client, array $call): \Illuminate\Http\Client\Response
    {
        $client = $client->withHeaders($call['headers']);
        if ($call['raw'] !== null) {
            return $client->withBody($call['raw'], (string) $call['content_type'])->send($call['method'], $call['path']);
        }

        return $call['method'] === 'GET' ? $client->get($call['path']) : $client->send($call['method'], $call['path'], $call['body'] === [] ? [] : ['json' => $call['body']]);
    }
}
