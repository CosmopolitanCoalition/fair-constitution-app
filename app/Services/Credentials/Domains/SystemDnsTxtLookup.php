<?php

namespace App\Services\Credentials\Domains;

/**
 * Asks the resolver of this machine for the TXT records of one host name. It makes one query
 * for one name and keeps at most MAX_RECORDS values. The resolver settings of the machine limit
 * how long the query waits.
 */
class SystemDnsTxtLookup implements DnsTxtLookup
{
    private const MAX_RECORDS = 20;

    public function txt(string $host): ?array
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B."));
        if ($host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9._-]+$/', $host) !== 1) {
            return [];
        }

        try {
            $records = @dns_get_record($host, DNS_TXT);
        } catch (\Throwable) {
            $records = false;
        }
        // No answer from the resolver. The caller changes nothing.
        if (! is_array($records)) {
            return null;
        }

        $out = [];
        foreach ($records as $record) {
            $value = $record['txt'] ?? null;
            if (is_string($value) && $value !== '') {
                $out[] = mb_substr($value, 0, 512);
            }
            if (count($out) >= self::MAX_RECORDS) {
                break;
            }
        }

        return $out;
    }
}
