<?php

namespace App\Services\Credentials\Domains;

/** The issuer of a node with no ACME service. It makes no outside call. The request is recorded and waits. */
class NoAcmeIssuer implements CertificateIssuer
{
    public function request(string $domain): array
    {
        return ['state' => self::NEEDS_ACME, 'note' => __('This box has no ACME service yet. The request is saved and waits for one.')];
    }
}
