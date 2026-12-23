<?php

namespace App\Services\Credentials\Domains;

/**
 * Asks DNS where one host name points (its CNAME record). The challenge delegation of an own
 * domain is one such record (AcmeDelegation). A test binds its own answers in the container.
 */
interface DnsCnameLookup
{
    /**
     * The target of the CNAME record of the host in lower case with no end dot, an empty text when
     * the resolver answered and the host has no such record, or null when the resolver gave no answer.
     */
    public function cname(string $host): ?string;
}
