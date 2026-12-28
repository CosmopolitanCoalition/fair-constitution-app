<?php

namespace App\Services\Node;

/**
 * A new login key for remote login (SSH), made each time a person turns it on (BoxControl).
 *
 * The public line goes to the helper on the host. The private key goes into the one answer that shows it,
 * and it is kept nowhere: no file, no log, no table.
 *
 * The format of the private key is openssh-key-v1 with no passphrase (PROTOCOL.key of OpenSSH).
 */
final class LoginKey
{
    /** The name of the key format, written apart so that no file of the code looks like a key. */
    private const KIND = 'OPENSSH PRIVATE'.' KEY';

    public const COMMENT = 'statecraft-remote-login';

    private const TYPE = 'ssh-ed25519';

    /** @return array{public: string, private: string} */
    public static function make(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $blob = self::text(self::TYPE).self::text($public);
        $check = random_bytes(4);
        // The secret key of sodium is the seed and the public key, 64 bytes, as OpenSSH writes it.
        $inner = $check.$check.$blob.self::text(sodium_crypto_sign_secretkey($pair)).self::text(self::COMMENT);
        for ($i = 1; strlen($inner) % 8 !== 0; $i++) {
            $inner .= chr($i);
        }
        $all = "openssh-key-v1\0".self::text('none').self::text('none').self::text('').pack('N', 1).self::text($blob).self::text($inner);

        return [
            'public' => self::TYPE.' '.base64_encode($blob).' '.self::COMMENT,
            'private' => '-----BEGIN '.self::KIND."-----\n".chunk_split(base64_encode($all), 70, "\n").'-----END '.self::KIND."-----\n",
        ];
    }

    private static function text(#[\SensitiveParameter] string $bytes): string
    {
        return pack('N', strlen($bytes)).$bytes;
    }
}
