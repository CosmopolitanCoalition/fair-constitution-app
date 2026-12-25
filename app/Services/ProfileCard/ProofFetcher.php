<?php

namespace App\Services\ProfileCard;

use App\Services\Node\SelfAddress;
use Illuminate\Support\Facades\Http;

/**
 * Lane profile-card (W-0679): reads one outside page to check the proof of a link.
 *
 * The rules of the read:
 *  - the address starts with https://;
 *  - the host is not this machine, and is not a name of a local network;
 *  - every number the host name stands for is a public address (the check is made before the
 *    read, and the read is pinned to the number that was checked);
 *  - a redirect is followed only to the same host over https, at most three times;
 *  - at most a bounded number of bytes is read. A longer page is refused, not cut.
 *
 * It answers ['ok' => true, 'body' => text] or ['ok' => false, 'reason' => word]. A page that
 * answered with a refusal also gives its 'status'.
 */
class ProofFetcher
{
    /** How many redirects to the same host are followed. */
    private const MAX_REDIRECTS = 3;

    /**
     * Looks up the numbers of a host name. Tests set it, so no name is looked up off the machine.
     *
     * @var (\Closure(string): list<string>)|null
     */
    public static ?\Closure $resolver = null;

    /** The most bytes one read takes. */
    public static function maxBytes(): int
    {
        return max(1024, (int) config('profile_card.proof_max_bytes', 262144));
    }

    /** @return array{ok: bool, body?: string, reason?: string, status?: int} */
    public function fetch(string $url): array
    {
        $host = null;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $check = $this->allowed($url, $host);
            if ($check !== null) {
                return ['ok' => false, 'reason' => $check];
            }
            $host ??= strtolower((string) parse_url($url, PHP_URL_HOST));
            $ip = $this->publicNumber($host);
            if (is_string($ip) && str_starts_with($ip, '!')) {
                return ['ok' => false, 'reason' => substr($ip, 1)];
            }

            // The body is taken by curl in pieces. A piece past the limit stops the read at once, so
            // no more than the limit is ever held. The read stays on the curl handler: a streamed
            // request would go to another handler that ignores the curl options below.
            $buffer = '';
            $over = false;
            $max = self::maxBytes();
            try {
                $options = [];
                if (extension_loaded('curl') && defined('CURLOPT_RESOLVE') && defined('CURLOPT_WRITEFUNCTION')) {
                    $curl = [CURLOPT_WRITEFUNCTION => static function ($ch, string $piece) use (&$buffer, &$over, $max): int {
                        if (strlen($buffer) + strlen($piece) > $max) {
                            $over = true;

                            return 0;
                        }
                        $buffer .= $piece;

                        return strlen($piece);
                    }];
                    if ($ip !== null) {
                        // The read goes to the number that was checked, so the name cannot change in between.
                        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
                        $curl[CURLOPT_RESOLVE] = [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)];
                    }
                    $options['curl'] = $curl;
                }
                $response = Http::withoutRedirecting()->withOptions($options)->timeout(10)->connectTimeout(5)
                    ->withHeaders(['Accept' => 'text/html, text/plain;q=0.9, */*;q=0.1'])->get($url);
            } catch (\Throwable) {
                return ['ok' => false, 'reason' => $over ? 'too_large' : 'unreachable'];
            }
            if ($over) {
                return ['ok' => false, 'reason' => 'too_large'];
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400) {
                $next = trim((string) $response->header('Location'));
                if ($next === '') {
                    return ['ok' => false, 'reason' => 'unreachable'];
                }
                $next = $this->absolute($url, $next);
                if (strtolower((string) parse_url($next, PHP_URL_HOST)) !== $host) {
                    return ['ok' => false, 'reason' => 'redirect_other_host'];
                }
                $url = $next;

                continue;
            }
            if ($status < 200 || $status >= 300) {
                return ['ok' => false, 'reason' => 'not_found', 'status' => $status];
            }
            $length = (int) $response->header('Content-Length');
            if ($length > self::maxBytes()) {
                return ['ok' => false, 'reason' => 'too_large'];
            }

            // With curl the body is in the buffer. Without it (or under a faked client) the body is
            // read from the answer, and a body past the limit is refused all the same.
            return $buffer !== '' ? ['ok' => true, 'body' => $buffer] : $this->readBounded($response);
        }

        return ['ok' => false, 'reason' => 'too_many_redirects'];
    }

    /**
     * W-1114: may a file be fetched from this address? A word that says why not, or the curl options that
     * pin the read to the public number that was checked. The caller follows no redirect without asking again.
     *
     * @return string|array<int, mixed>
     */
    public function pin(string $url): string|array
    {
        $check = $this->allowed($url, null);
        if ($check !== null) {
            return $check;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $ip = $this->publicNumber($host);
        if (is_string($ip) && str_starts_with($ip, '!')) {
            return substr($ip, 1);
        }
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);

        return $ip === null || ! defined('CURLOPT_RESOLVE') ? [] : [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]];
    }

    /** The reason this address may not be read, or null. $host is the host of the first address. */
    private function allowed(string $url, ?string $host): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            return 'not_https';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'not_https';
        }
        if ($host !== null && strtolower((string) $parts['host']) !== $host) {
            return 'redirect_other_host';
        }
        if (SelfAddress::isThisMachine($url) || ! SelfAddress::isPublic($url)) {
            return 'local_address';
        }
        $bare = trim((string) $parts['host'], '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false && ! self::onTheInternet($bare)) {
            return 'local_address';
        }

        return null;
    }

    /**
     * The public number the host stands for, null when the host is a number itself, or a reason
     * prefixed with "!" when the host may not be read.
     */
    private function publicNumber(string $host): ?string
    {
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        $resolve = self::$resolver ?? static function (string $name): array {
            $v4 = @gethostbynamel($name);
            $out = is_array($v4) ? $v4 : [];
            $v6 = @dns_get_record($name, DNS_AAAA);
            foreach (is_array($v6) ? $v6 : [] as $r) {
                if (isset($r['ipv6'])) {
                    $out[] = (string) $r['ipv6'];
                }
            }

            return $out;
        };
        $numbers = array_values(array_filter((array) $resolve($host), 'is_string'));
        if ($numbers === []) {
            return '!unreachable';
        }
        foreach ($numbers as $n) {
            if (! self::onTheInternet($n)) {
                return '!local_address';
            }
        }

        return $numbers[0];
    }

    /**
     * W-1114: true for the number of one machine on the public internet. A number of a private network, of a
     * carrier or an overlay network (100.64.0.0/10), of a test network or of a group of machines is refused,
     * also when it is written inside an IPv6 number.
     */
    private static function onTheInternet(string $number): bool
    {
        if (filter_var($number, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $bytes = (string) inet_pton($number);
        if (strlen($bytes) === 4) {
            return ord($bytes[0]) < 224;
        }
        // NAT64 (64:ff9b::/96) carries an IPv4 number in its last four bytes: that number counts.
        if (str_starts_with($bytes, "\x00\x64\xff\x9b".str_repeat("\0", 8))) {
            return self::onTheInternet((string) inet_ntop(substr($bytes, 12)));
        }

        // The numbers in use on the public internet are 2000::/3.
        return (ord($bytes[0]) & 0xE0) === 0x20;
    }

    /** Reads the body up to the limit. A body past the limit is refused. */
    private function readBounded($response): array
    {
        $max = self::maxBytes();
        try {
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $body = '';
            while (! $stream->eof()) {
                $body .= $stream->read(8192);
                if (strlen($body) > $max) {
                    $stream->close();

                    return ['ok' => false, 'reason' => 'too_large'];
                }
            }
        } catch (\Throwable) {
            return ['ok' => false, 'reason' => 'unreachable'];
        }

        return ['ok' => true, 'body' => $body];
    }

    /** A redirect target as a full address. */
    private function absolute(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base);
        $origin = strtolower((string) ($p['scheme'] ?? 'https')).'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($location, '//')) {
            return strtolower((string) ($p['scheme'] ?? 'https')).':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $dir = isset($p['path']) ? preg_replace('#/[^/]*$#', '/', $p['path']) : '/';

        return $origin.$dir.$location;
    }
}
