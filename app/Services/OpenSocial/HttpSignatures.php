<?php

namespace App\Services\OpenSocial;

use Illuminate\Http\Request;

/**
 * W-1114. The signature on each message between servers of the open social network: the HTTP Signatures
 * draft with RSA and SHA-256, which Mastodon and the servers like it use.
 *
 * A signature always covers the method with the address, the host and the date, and for a message with a
 * body also the digest of the body. A signature that leaves one of them out is refused.
 */
final class HttpSignatures
{
    /**
     * The headers of a signed request.
     *
     * @return array<string, string>
     */
    public static function sign(string $method, string $url, ?string $body, string $keyId, string $privatePem): array
    {
        $p = parse_url($url);
        $values = [
            '(request-target)' => strtolower($method).' '.($p['path'] ?? '/').(isset($p['query']) ? '?'.$p['query'] : ''),
            'host' => strtolower((string) ($p['host'] ?? '')).(isset($p['port']) ? ':'.$p['port'] : ''),
            'date' => gmdate('D, d M Y H:i:s').' GMT',
        ];
        if ($body !== null) {
            $values['digest'] = 'SHA-256='.base64_encode(hash('sha256', $body, true));
        }
        $signature = '';
        if (! openssl_sign(self::text($values), $signature, $privatePem, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('open social: the signing key does not work');
        }

        return array_filter(['Host' => $values['host'], 'Date' => $values['date'], 'Digest' => $values['digest'] ?? null])
            + ['Signature' => sprintf('keyId="%s",algorithm="rsa-sha256",headers="%s",signature="%s"', $keyId, implode(' ', array_keys($values)), base64_encode($signature))];
    }

    /**
     * The parts of the signature of a request, or null when it has none that this box takes.
     *
     * @return array{key_id: string, headers: list<string>, signature: string, created: ?string, expires: ?string}|null
     */
    public static function read(Request $r): ?array
    {
        $line = (string) $r->headers->get('Signature', '');
        if ($line === '' || strlen($line) > 4096 || preg_match_all('/([a-zA-Z]+)=(?:"([^"]*)"|(\d+))/', $line, $m, PREG_SET_ORDER) < 1) {
            return null;
        }
        $parts = [];
        foreach ($m as $one) {
            $parts[$one[1]] = ($one[3] ?? '') !== '' ? $one[3] : $one[2];
        }
        $signature = base64_decode($parts['signature'] ?? '', true);
        $headers = array_values(array_filter(explode(' ', strtolower($parts['headers'] ?? 'date'))));
        if (($parts['keyId'] ?? '') === '' || $signature === false || $signature === '' || count($headers) !== count(array_unique($headers)) || count($headers) > 20
            || ! in_array(strtolower($parts['algorithm'] ?? 'hs2019'), ['rsa-sha256', 'hs2019'], true)) {
            return null;
        }
        $needs = ['(request-target)', 'host', ...($r->isMethod('POST') ? ['digest'] : [])];
        if (array_diff($needs, $headers) !== [] || array_intersect(['date', '(created)'], $headers) === []) {
            return null;
        }

        return ['key_id' => $parts['keyId'], 'headers' => $headers, 'signature' => $signature, 'created' => $parts['created'] ?? null, 'expires' => $parts['expires'] ?? null];
    }

    /** Is the signed date near the clock of this box, and is the signature not past its end? */
    public static function fresh(array $signature, Request $r): bool
    {
        $slack = max(1, (int) config('open_social.clock_minutes', 60)) * 60;
        if (in_array('date', $signature['headers'], true)) {
            $at = strtotime((string) $r->headers->get('Date', ''));
            if ($at === false || abs(time() - $at) > $slack) {
                return false;
            }
        }
        if (in_array('(created)', $signature['headers'], true) && ($signature['created'] === null || abs(time() - (int) $signature['created']) > $slack)) {
            return false;
        }

        return $signature['expires'] === null || (int) $signature['expires'] >= time() - 60;
    }

    /** Does the digest name the bytes of the body? */
    public static function digestHolds(Request $r): bool
    {
        foreach (explode(',', (string) $r->headers->get('Digest', '')) as $one) {
            if (preg_match('/^\s*sha-256=(\S+)\s*$/i', $one, $m) === 1) {
                return hash_equals(base64_encode(hash('sha256', $r->getContent(), true)), $m[1]);
            }
        }

        return false;
    }

    /** $host is the host this box answers to, so a message signed for another server does not pass here. */
    public static function holds(array $signature, Request $r, string $host, string $publicPem): bool
    {
        $values = [];
        foreach ($signature['headers'] as $h) {
            $values[$h] = match ($h) {
                '(request-target)' => strtolower($r->getMethod()).' '.$r->getRequestUri(),
                '(created)' => (string) $signature['created'],
                '(expires)' => (string) $signature['expires'],
                'host' => $host,
                default => implode(', ', array_map('trim', array_filter($r->headers->all($h), 'is_string'))),
            };
        }

        return openssl_verify(self::text($values), $signature['signature'], $publicPem, OPENSSL_ALGO_SHA256) === 1;
    }

    /** An RSA key of a usual size, as another server gives it. */
    public static function usable(string $pem): bool
    {
        $key = strlen($pem) < 8192 && str_contains($pem, 'PUBLIC KEY') ? @openssl_pkey_get_public($pem) : false;
        $facts = $key !== false ? openssl_pkey_get_details($key) : false;

        return $facts !== false && $facts['type'] === OPENSSL_KEYTYPE_RSA && $facts['bits'] >= 2048 && $facts['bits'] <= 8192;
    }

    /** @param  array<string, string>  $values */
    private static function text(array $values): string
    {
        return implode("\n", array_map(fn ($k, $v) => $k.': '.$v, array_keys($values), $values));
    }
}
