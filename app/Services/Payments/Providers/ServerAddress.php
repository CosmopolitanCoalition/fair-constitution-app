<?php

namespace App\Services\Payments\Providers;

use App\Services\Integrations\Integrations;

/**
 * Work row W-1117: the address of the owner's own server, for a provider that the owner runs.
 *
 * The address goes through the check every typed address of the box goes through (Integrations::safeUrl).
 * A key travels to it, so it must be https. Only a number address inside the home may be plain http.
 */
final class ServerAddress
{
    /** The address with no slash at its end, or null when the box may not call it. */
    public static function clean(string $typed): ?string
    {
        $url = rtrim(trim($typed), '/');
        $p = parse_url($url);
        if (strlen($url) > 200 || ! is_array($p) || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($p)) !== []) {
            return null;
        }
        $scheme = strtolower($p['scheme'] ?? '');
        $host = strtolower($p['host'] ?? '');
        $path = $p['path'] ?? '';
        if (! preg_match('#^(?:/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)*$#D', $path)) {
            return null;
        }
        $number = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        // A name with no point is a part of the box itself. A name that ends in digits is another way to write a number.
        if (! $number && (! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $host) || preg_match('/\.(?:localhost|internal)$/D', $host))) {
            return null;
        }
        $home = $number && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) === false;
        if ($scheme !== 'https' && ! ($scheme === 'http' && $home)) {
            return null;
        }
        $clean = $scheme.'://'.$host.(isset($p['port']) ? ':'.$p['port'] : '').$path;

        return self::mayCall($clean) ? $clean : null;
    }

    /** May the box call this address now? Never itself, and never the address range of a cloud provider. */
    public static function mayCall(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);

        return ! str_starts_with($ip, '127.') && Integrations::safeUrl($url);
    }
}
