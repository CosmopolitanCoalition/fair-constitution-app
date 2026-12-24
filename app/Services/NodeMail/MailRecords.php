<?php

namespace App\Services\NodeMail;

use App\Services\NodeMail\Dns\MailDnsLookup;
use App\Services\NodeMail\Dns\SystemMailDnsLookup;
use App\Services\Node\ZoneData;

/**
 * Lane node-mail (W-0501): the DNS records one mail domain needs, and the check of them.
 *
 *   mx     where mail for the domain goes: the mail host of this node
 *   spf    which servers may send for the domain: the ones named by the MX record
 *   dkim   the public half of the signing key of the domain (NodeMailKeys)
 *   dmarc  what a receiver does with mail that fails the two checks above
 * A domain whose mail host is under the domain itself also needs the address record of that host.
 *
 * For the zone origin the same records are in the zone of this node (ZoneData), when the operator
 * switched the mail service on there. For an own domain the holder publishes them at their DNS
 * provider. check() reads public DNS, and only when a person presses Check.
 */
class MailRecords
{
    public const SPF = 'v=spf1 mx -all';

    public const DMARC = 'v=DMARC1; p=quarantine';

    public function __construct(
        private readonly NodeMailDomains $domains,
        private readonly NodeMailKeys $keys,
        private readonly ZoneData $zone,
        private readonly MailWay $way,
    ) {}

    /**
     * @return list<array{about: string, type: string, host: string, value: string}>
     */
    public function records(string $domain): array
    {
        $domain = strtolower(trim($domain, '. '));
        $host = $this->domains->mailHost() ?? 'mail.'.$domain;
        // W-0501: another box or a relay service can take the mail of this box. Then its hosts stand here.
        $others = $this->way->mxHosts();
        $out = [];
        foreach ($others ?? [$host] as $i => $mx) {
            $out[] = ['about' => 'mx', 'type' => 'MX', 'host' => $domain, 'value' => (10 * ($i + 1)).' '.$mx];
        }
        if ($others === null && $host === 'mail.'.$domain) {
            $v4 = $this->zone->ipv4();
            $v6 = $this->zone->ipv6();
            if ($v4 !== null) {
                $out[] = ['about' => 'a', 'type' => 'A', 'host' => $host, 'value' => $v4];
            }
            if ($v6 !== null) {
                $out[] = ['about' => 'a', 'type' => 'AAAA', 'host' => $host, 'value' => $v6];
            }
        }
        $out[] = ['about' => 'spf', 'type' => 'TXT', 'host' => $domain, 'value' => $this->way->spf()];
        $dkim = $this->keys->record($domain);
        if ($dkim !== null) {
            $out[] = ['about' => 'dkim', 'type' => 'TXT', 'host' => $dkim['host'].'.'.$domain, 'value' => $dkim['value']];
        }
        $out[] = ['about' => 'dmarc', 'type' => 'TXT', 'host' => '_dmarc.'.$domain, 'value' => self::DMARC];

        return $out;
    }

    /**
     * Looks each record up once in public DNS. `found` is true when the record is there, false when
     * it is not, and null when the resolver gave no answer. An address record is not looked up.
     *
     * @return list<array{about: string, type: string, host: string, value: string, found: ?bool}>
     */
    public function check(string $domain): array
    {
        $dns = app()->bound(MailDnsLookup::class) ? app(MailDnsLookup::class) : new SystemMailDnsLookup;
        $out = [];
        foreach ($this->records($domain) as $record) {
            if ($record['about'] === 'a') {
                $out[] = $record + ['found' => null];

                continue;
            }
            try {
                $values = $dns->records($record['host'], $record['type']);
            } catch (\Throwable) {
                $values = null;
            }
            $out[] = $record + ['found' => $values === null ? null : $this->matches($record, $values)];
        }

        return $out;
    }

    /** @param list<string> $values */
    private function matches(array $record, array $values): bool
    {
        $want = self::clean($record['value']);
        foreach ($values as $value) {
            $have = self::clean($value);
            $ok = match ($record['about']) {
                'mx' => rtrim(substr($have, (int) strpos($have, ' ') + 1), '.') === rtrim(substr($want, (int) strpos($want, ' ') + 1), '.'),
                // A record that names the MX servers passes, also when it names other senders too.
                'spf' => str_starts_with($have, 'v=spf1') && str_contains($have, ' mx') && (preg_match('/ include:\S+/', $want, $m) !== 1 || str_contains($have, $m[0])),
                'dmarc' => str_starts_with($have, 'v=dmarc1'),
                default => $have === $want,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** A record value in one form: lower case, the quotes and the spaces between pieces taken out. */
    private static function clean(string $value): string
    {
        $value = strtolower(trim($value));
        $value = (string) preg_replace('/"\s*"/', '', $value);

        return trim((string) preg_replace('/\s+/', ' ', trim($value, '"')));
    }
}
