<?php

namespace App\Services\Credentials\Domains;

/**
 * Reads the TXT records of one host name. DomainAssets calls this once for each "check" a holder
 * asks for. A test binds a fake in the container.
 */
interface DnsTxtLookup
{
    /**
     * The TXT values published at the host name. An empty list when the resolver answered and
     * there are none. Null when the resolver gave no answer, so nothing is known.
     *
     * @return list<string>|null
     */
    public function txt(string $host): ?array;
}
