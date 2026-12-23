<?php

namespace App\Services\Credentials\Domains;

/**
 * W-0498 - a certificate service for tests on a box. It signs with an authority that exists on
 * this box only (storage/app/acme/test-ca.crt), so no browser trusts its certificates until a
 * person adds that file to the test client. It never calls another machine.
 *
 * It follows the same rule as the real service: when a challenge zone is set, the holder's CNAME
 * record must be published, or no certificate is made. The key is made on this box.
 * Setting: cga.own_domains.acme.provider = local_test, and test_days for the length of validity.
 */
class LocalTestIssuer implements CertificateIssuer
{
    public const NAME = 'Statecraft test authority (this box only)';

    public function __construct(private readonly AcmeDelegation $delegation) {}

    public function request(string $domain): array
    {
        $state = $this->delegation->state($domain);
        if ($state === 'missing' || $state === 'unknown') {
            return ['state' => self::NEEDS_ACME, 'note' => $state === 'unknown'
                ? __('The lookup of the CNAME record got no answer. The request is saved. Try again in a few minutes.')
                : __('Publish the CNAME record first. The request is saved.')];
        }
        $keys = CertificateKeys::make($domain);
        $certificate = $this->sign($keys['csr'], $domain, max(1, min(397, (int) config('cga.own_domains.acme.test_days', 90))));
        if ($certificate === null) {
            return ['state' => self::NEEDS_ACME, 'note' => __('The test authority of this box cannot sign. The request is saved.')];
        }

        return ['state' => self::ISSUED, 'certificate' => $certificate, 'private_key' => $keys['private_key'],
            'expires_at' => CertificateKeys::read($certificate, $keys['private_key'])['expires_at'], 'issuer' => self::NAME];
    }

    /** The public certificate of the test authority of this box. A test client trusts this file. */
    public function authorityPath(): string
    {
        return $this->dir().'/test-ca.crt';
    }

    /** Signs a request for one name. The certificate names the domain in the field browsers read. */
    public function sign(string $csr, string $domain, int $days): ?string
    {
        $ca = $this->authority();
        if ($ca === null) {
            return null;
        }
        $conf = tempnam(sys_get_temp_dir(), 'tca');
        file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[site]\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:".$domain."\n");
        try {
            $cert = @openssl_csr_sign($csr, $ca['cert'], $ca['key'], $days, ['digest_alg' => 'sha256', 'config' => $conf, 'x509_extensions' => 'site'], random_int(1, PHP_INT_MAX));
        } finally {
            @unlink($conf);
        }
        if ($cert === false) {
            return null;
        }
        $out = '';
        openssl_x509_export($cert, $out);

        return $out."\n".$ca['cert'];
    }

    /** @return array{cert: string, key: string}|null the test authority, made on first use */
    private function authority(): ?array
    {
        $dir = $this->dir();
        $certPath = $dir.'/test-ca.crt';
        $keyPath = $dir.'/test-ca.key';
        if (is_file($certPath) && is_file($keyPath)) {
            return ['cert' => (string) file_get_contents($certPath), 'key' => (string) file_get_contents($keyPath)];
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return null;
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $conf = tempnam(sys_get_temp_dir(), 'tca');
        file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n");
        try {
            $csr = $key === false ? false : openssl_csr_new(['commonName' => self::NAME], $key, ['digest_alg' => 'sha256', 'config' => $conf]);
            $cert = $csr === false ? false : openssl_csr_sign($csr, null, $key, 3650, ['digest_alg' => 'sha256', 'config' => $conf, 'x509_extensions' => 'ca'], random_int(1, PHP_INT_MAX));
        } finally {
            @unlink($conf);
        }
        if ($cert === false) {
            return null;
        }
        $certPem = '';
        openssl_x509_export($cert, $certPem);
        $keyPem = '';
        openssl_pkey_export($key, $keyPem);
        file_put_contents($keyPath, $keyPem);
        @chmod($keyPath, 0600);
        file_put_contents($certPath, $certPem);

        return ['cert' => $certPem, 'key' => $keyPem];
    }

    private function dir(): string
    {
        return rtrim((string) config('cga.own_domains.acme.test_path', storage_path('app/acme')), '/\\');
    }
}
