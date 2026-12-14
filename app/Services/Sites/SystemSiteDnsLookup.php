<?php

namespace App\Services\Sites;

/**
 * Lane sites (W-0748): asks the resolver of this machine where one host name points. Two queries
 * for one name, at most MAX_RECORDS values each. The resolver settings of the machine limit how
 * long a query waits.
 */
class SystemSiteDnsLookup implements SiteDnsLookup
{
    private const MAX_RECORDS = 20;

    public function records(string $host): ?array
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B."));
        if ($host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9._-]+$/', $host) !== 1) {
            return ['cname' => [], 'address' => []];
        }
        try {
            $cnames = @dns_get_record($host, DNS_CNAME);
            $addresses = @dns_get_record($host, DNS_A | DNS_AAAA);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($cnames) && ! is_array($addresses)) {
            return null;
        }
        $out = ['cname' => [], 'address' => []];
        foreach (is_array($cnames) ? $cnames : [] as $r) {
            if (is_string($r['target'] ?? null) && count($out['cname']) < self::MAX_RECORDS) {
                $out['cname'][] = strtolower(rtrim($r['target'], '.'));
            }
        }
        foreach (is_array($addresses) ? $addresses : [] as $r) {
            $ip = $r['ip'] ?? $r['ipv6'] ?? null;
            if (is_string($ip) && count($out['address']) < self::MAX_RECORDS) {
                $out['address'][] = strtolower($ip);
            }
        }

        return $out;
    }
}
