<?php

namespace App\Services\NodeMail\Dns;

/**
 * Lane node-mail (W-0501): asks the resolver of this machine for the MX or TXT records of one name.
 * One query for one name. At most MAX_RECORDS values are kept.
 */
class SystemMailDnsLookup implements MailDnsLookup
{
    private const MAX_RECORDS = 20;

    public function records(string $host, string $type): ?array
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B."));
        $flag = match (strtoupper($type)) {
            'MX' => DNS_MX,
            'TXT' => DNS_TXT,
            default => null,
        };
        if ($flag === null || $host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9._-]+$/', $host) !== 1) {
            return [];
        }
        try {
            $records = @dns_get_record($host, $flag);
        } catch (\Throwable) {
            $records = false;
        }
        if (! is_array($records)) {
            return null;
        }
        $out = [];
        foreach ($records as $record) {
            $value = $flag === DNS_MX
                ? (isset($record['target']) ? ((int) ($record['pri'] ?? 0)).' '.strtolower((string) $record['target']) : null)
                : ($record['txt'] ?? null);
            if (is_string($value) && $value !== '') {
                $out[] = mb_substr($value, 0, 2048);
            }
            if (count($out) >= self::MAX_RECORDS) {
                break;
            }
        }

        return $out;
    }
}
