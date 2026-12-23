<?php

namespace App\Services\Credentials\Domains;

/**
 * W-0498 - the challenge delegation of an own domain.
 *
 * A certificate authority proves a domain by a text record at _acme-challenge.<domain>. The DNS
 * of an own domain is at the holder's own provider, and its key stays with the holder. The
 * holder publishes one CNAME record that points the challenge name into a zone the mesh can
 * write (cga.own_domains.acme.delegate_zone). The certificate client then answers each challenge
 * in that zone. The holder gives no DNS key to any box, and each hosting box makes its own
 * certificate key. When the holder removes the record, no box can get or renew a certificate.
 *
 * The target is the same for every box, so one record serves every box that hosts the domain.
 */
class AcmeDelegation
{
    public const LABEL = '_acme-challenge';

    /** The zone the challenges are answered in, or null when this box has none set. */
    public function zone(): ?string
    {
        $zone = strtolower(trim((string) config('cga.own_domains.acme.delegate_zone', ''), " \t\n\r."));

        return $zone !== '' && preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/', $zone) === 1 ? $zone : null;
    }

    /**
     * The record the holder publishes, or null when no zone is set.
     *
     * @return array{type: string, host: string, value: string}|null
     */
    public function record(string $domain): ?array
    {
        $zone = $this->zone();
        if ($zone === null) {
            return null;
        }
        $domain = strtolower(trim($domain, '.'));

        return ['type' => 'CNAME', 'host' => self::LABEL.'.'.$domain, 'value' => 'd'.substr(hash('sha256', $domain), 0, 32).'.'.$zone];
    }

    /**
     * Is the record published? "found", "missing" (the resolver answered and the record is not
     * there or points elsewhere), "unknown" (no answer), or "off" (no zone is set on this box).
     */
    public function state(string $domain): string
    {
        $record = $this->record($domain);
        if ($record === null) {
            return 'off';
        }
        try {
            $target = $this->dns()->cname($record['host']);
        } catch (\Throwable) {
            $target = null;
        }
        if ($target === null) {
            return 'unknown';
        }

        return hash_equals($record['value'], strtolower(rtrim($target, '.'))) ? 'found' : 'missing';
    }

    private function dns(): DnsCnameLookup
    {
        return app()->bound(DnsCnameLookup::class) ? app(DnsCnameLookup::class) : new SystemDnsCnameLookup;
    }
}
