<?php

namespace App\Services\Sites;

/**
 * Lane sites (W-0748): reads where one host name points. SiteHosts calls this once for each
 * check the owner starts. A test binds a fake in the container.
 */
interface SiteDnsLookup
{
    /**
     * The CNAME names and the addresses (A and AAAA) of a host name, each list in lower case.
     * Null when the resolver gave no answer, so nothing is known.
     *
     * @return array{cname: list<string>, address: list<string>}|null
     */
    public function records(string $host): ?array;
}
