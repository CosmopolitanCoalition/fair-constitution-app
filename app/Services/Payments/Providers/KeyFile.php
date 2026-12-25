<?php

namespace App\Services\Payments\Providers;

/**
 * Work row W-1117: the key file of an app the owner registered at a provider (form "key_file").
 *
 * It signs the requests to read. It is not the key of a wallet. Only one private key in the usual text
 * form (PEM) is taken. A file with a password, a certificate or a public key is refused.
 */
final class KeyFile
{
    public const MOST = 8000;

    /** The key with plain line ends, or null when the text is no such key. */
    public static function clean(string $text): ?string
    {
        $pem = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (strlen($pem) > self::MOST || ! preg_match('/^-----BEGIN ((?:RSA |EC )?PRIVATE KEY)-----\n[A-Za-z0-9+\/=\n]+\n-----END \1-----$/D', $pem)) {
            return null;
        }
        $key = @openssl_pkey_get_private($pem);
        while (openssl_error_string() !== false) {
            // An error of this text must not show up at the next caller.
        }

        return $key === false ? null : $pem."\n";
    }
}
