<?php

namespace App\Services\Credentials\Domains;

/** Asks the resolver of this machine for the CNAME record of one host name. One query for one name. */
class SystemDnsCnameLookup implements DnsCnameLookup
{
    public function cname(string $host): ?string
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B."));
        if ($host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9._-]+$/', $host) !== 1) {
            return '';
        }
        try {
            $records = @dns_get_record($host, DNS_CNAME);
        } catch (\Throwable) {
            $records = false;
        }
        if (! is_array($records)) {
            return null;
        }
        foreach ($records as $record) {
            $target = $record['target'] ?? null;
            if (is_string($target) && $target !== '') {
                return strtolower(rtrim(mb_substr($target, 0, 253), '.'));
            }
        }

        return '';
    }
}
