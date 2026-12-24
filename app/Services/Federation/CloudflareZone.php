<?php

namespace App\Services\Federation;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * W-0824, W-0539 - the calls this box makes to the DNS provider for one zone: which zone holds a
 * name, and the records of a name in it.
 *
 * A record this box writes carries the comment MARK. A record that stands there with another
 * comment, or with none, was put there by a person or another program. This box does not change it.
 *
 * The key is an argument. It is never kept, never logged and never part of an answer.
 */
final class CloudflareZone
{
    public const API = 'https://api.cloudflare.com/client/v4';

    /** The comment on each record this box made. */
    public const MARK = 'made by a Statecraft box';

    private const TIMEOUT = 20;

    /**
     * The zone that holds a name: the zone of that exact name, else the nearest one above it. Null when
     * the key shows none. A name with one label is never asked for. Throws when the provider does not answer.
     *
     * @return array<string, mixed>|null
     */
    public static function nearest(string $name, string $token): ?array
    {
        $labels = explode('.', strtolower($name));
        for ($i = 0; $i <= count($labels) - 2 && $i < 8; $i++) {
            $try = implode('.', array_slice($labels, $i));
            $r = Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT)->get(self::API.'/zones', ['name' => $try, 'per_page' => 1]);
            $zone = $r->successful() ? $r->json('result.0') : null;
            if (is_array($zone) && isset($zone['id']) && strtolower((string) ($zone['name'] ?? '')) === $try) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * Puts one record in place. The answer is one word:
     *   made      the record was not there and is there now
     *   kept      the same record was there, or a record that does the same work
     *   changed   a record this box made before has the new value now
     *   conflict  another record stands there that this box did not make; nothing was changed
     *   refused   the provider did not take it
     *
     * A name may have more than one mail server. $together names the MX values that belong together, this
     * one included: those stay beside this record, and an older mail server record of this box goes away.
     *
     * @param  array{type: string, host: string, value: string}  $record
     * @param  list<string>  $together
     */
    public static function put(string $zone, string $token, array $record, bool $proxied = false, array $together = []): string
    {
        $type = strtoupper($record['type']);
        $host = strtolower($record['host']);
        $value = $record['value'];
        $body = ['type' => $type, 'name' => $host, 'content' => $value, 'ttl' => $proxied ? 1 : 300, 'comment' => self::MARK];
        if ($type === 'MX') {
            [$priority, $target] = array_pad(explode(' ', $value, 2), 2, '');
            $body = ['content' => $target, 'priority' => (int) $priority] + $body;
        }
        if (in_array($type, ['A', 'AAAA', 'CNAME'], true)) {
            $body['proxied'] = $proxied;
        }
        $here = self::call($token, 'GET', "/zones/{$zone}/dns_records", ['name' => $host, 'per_page' => 100]);
        if (! self::ok($here)) {
            return 'refused';
        }
        $all = array_values(array_filter((array) $here->json('result'), fn ($r) => is_array($r) && strtolower((string) ($r['name'] ?? '')) === $host));

        // An alias and an address do not stand on one name together. The provider lets mail and text records stand beside them.
        $address = ['A', 'AAAA', 'CNAME'];
        $rivals = array_values(array_filter($all, fn ($r) => match (true) {
            $type === 'CNAME' => in_array($r['type'] ?? '', $address, true),
            in_array($type, $address, true) && ($r['type'] ?? '') === 'CNAME' => true,
            $type === 'TXT' => ($r['type'] ?? '') === 'TXT' && self::kind($value) !== null && self::kind((string) ($r['content'] ?? '')) === self::kind($value),
            default => ($r['type'] ?? '') === $type,
        }));
        $old = [];
        if ($type === 'MX') {
            $wanted = array_map(fn ($v) => strtolower(rtrim((string) $v, '.')), [...$together, $value]);
            $rivals = array_values(array_filter($rivals, fn ($r) => self::same($type, $r, $body)
                || ! in_array(strtolower((int) ($r['priority'] ?? 0).' '.rtrim((string) ($r['content'] ?? ''), '.')), $wanted, true)));
            $old = array_values(array_filter($rivals, fn ($r) => ! self::same($type, $r, $body) && ($r['comment'] ?? null) === self::MARK));
        }
        $mine = null;
        foreach ($type === 'TXT' ? $all : $rivals as $r) {
            if (($r['type'] ?? '') === $type && self::same($type, $r, $body)) {
                self::drop($zone, $token, $old);

                return 'kept';
            }
        }
        foreach ($rivals as $r) {
            // A mail rule a person wrote stays when it does the work of this one: any DMARC rule, or an SPF rule that names the same senders.
            if ($type === 'TXT' && ($r['comment'] ?? null) !== self::MARK && self::covers((string) ($r['content'] ?? ''), $value)) {
                return 'kept';
            }
            if (($r['comment'] ?? null) !== self::MARK || ! ($type === ($r['type'] ?? '') || (in_array($type, $address, true) && in_array($r['type'] ?? '', $address, true)))) {
                return 'conflict';
            }
            $mine ??= $r;
        }
        $sent = $mine === null
            ? self::call($token, 'POST', "/zones/{$zone}/dns_records", $body)
            : self::call($token, 'PUT', "/zones/{$zone}/dns_records/".rawurlencode((string) ($mine['id'] ?? '')), $body);
        if (! self::ok($sent)) {
            return 'refused';
        }
        self::drop($zone, $token, array_slice($old, 1));

        return $mine === null ? 'made' : 'changed';
    }

    /** Takes away records this box made before. */
    private static function drop(string $zone, string $token, array $records): void
    {
        foreach ($records as $r) {
            self::call($token, 'DELETE', "/zones/{$zone}/dns_records/".rawurlencode((string) ($r['id'] ?? '')));
        }
    }

    /** One call to the provider. Throws when it does not answer. */
    public static function call(string $token, string $method, string $path, array $data = []): Response
    {
        $http = Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT);

        return match ($method) {
            'GET' => $http->get(self::API.$path, $data),
            'DELETE' => $http->delete(self::API.$path),
            'PUT' => $http->asJson()->put(self::API.$path, $data),
            default => $http->asJson()->post(self::API.$path, $data),
        };
    }

    public static function ok(Response $r): bool
    {
        return $r->successful() && $r->json('success') === true;
    }

    /** A TXT record that may stand only one time on a name, by its first word. */
    private static function kind(string $text): ?string
    {
        return preg_match('/^(v=spf1|v=dmarc1|v=dkim1)\b/i', trim($text, "\" \t"), $m) === 1 ? strtolower($m[1]) : null;
    }

    private static function covers(string $theirs, string $ours): bool
    {
        if (self::kind($ours) === 'v=dmarc1') {
            return true;
        }
        $senders = fn (string $t) => array_filter(preg_split('/\s+/', strtolower(trim($t, "\" "))) ?: [], fn ($w) => $w !== 'v=spf1' && ! str_ends_with($w, 'all'));

        return self::kind($ours) === 'v=spf1' && array_diff($senders($ours), $senders($theirs)) === [];
    }

    private static function same(string $type, array $have, array $want): bool
    {
        $a = (string) ($have['content'] ?? '');
        $b = (string) $want['content'];
        if ($type === 'TXT') {
            $plain = fn (string $t) => trim((string) preg_replace('/"\s*"/', '', trim($t)), '"');

            return $plain($a) === $plain($b);
        }

        return strcasecmp(rtrim($a, '.'), rtrim($b, '.')) === 0
            && ($type !== 'MX' || (int) ($have['priority'] ?? 0) === (int) $want['priority'])
            && (! isset($want['proxied']) || (bool) ($have['proxied'] ?? false) === $want['proxied']);
    }
}
