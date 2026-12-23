<?php

namespace App\Services\Credentials\Domains;

use RuntimeException;

/** Makes the private key and the signing request of a certificate on this box. The key goes to no other machine. */
class CertificateKeys
{
    /**
     * @return array{private_key: string, csr: string}
     */
    public static function make(string $domain): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new RuntimeException(__('The key of the certificate cannot be made.'));
        }
        $csr = openssl_csr_new(['commonName' => $domain], $key, ['digest_alg' => 'sha256']);
        if ($csr === false) {
            throw new RuntimeException(__('The certificate request cannot be made.'));
        }
        $csrPem = '';
        openssl_csr_export($csr, $csrPem);
        $keyPem = '';
        openssl_pkey_export($key, $keyPem);

        return ['private_key' => $keyPem, 'csr' => $csrPem];
    }

    /**
     * What a certificate text says, or null when it is not a certificate that fits the key.
     *
     * @return array{expires_at: \Illuminate\Support\Carbon, issuer: ?string}|null
     */
    public static function read(string $certificate, string $privateKey): ?array
    {
        $x509 = @openssl_x509_read($certificate);
        $info = $x509 === false ? false : @openssl_x509_parse($x509);
        if (! is_array($info) || empty($info['validTo_time_t']) || @openssl_x509_check_private_key($x509, $privateKey) !== true) {
            return null;
        }
        $issuer = $info['issuer']['O'] ?? $info['issuer']['CN'] ?? null;

        return ['expires_at' => \Illuminate\Support\Carbon::createFromTimestamp((int) $info['validTo_time_t']), 'issuer' => is_string($issuer) ? $issuer : null];
    }
}
