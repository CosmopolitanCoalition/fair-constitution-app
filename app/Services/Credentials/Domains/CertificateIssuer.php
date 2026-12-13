<?php

namespace App\Services\Credentials\Domains;

/**
 * Asks for a certificate for a verified domain. DomainAssets records what the issuer answers.
 * This node has no ACME client yet, so the issuer in use (NoAcmeIssuer) answers "needs_acme".
 * An ACME service binds its own issuer in the container later.
 */
interface CertificateIssuer
{
    public const NEEDS_ACME = 'needs_acme';

    public const ISSUED = 'issued';

    /**
     * The answer to one request.
     *
     * state        needs_acme, or issued.
     * certificate  the public certificate text, when issued.
     * private_key  the private key text, when issued. DomainAssets seals it and never returns it.
     * expires_at   the last moment the certificate is valid, when issued.
     * issuer       the name of the authority, when known.
     * note         a short line for the holder.
     *
     * @return array{state: string, certificate?: string, private_key?: string, expires_at?: \DateTimeInterface|string, issuer?: string, note?: string}
     */
    public function request(string $domain): array;
}
