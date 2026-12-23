<?php

namespace App\Services\Replication;

/**
 * The key file of a copy (W-0505, lane copies-restore): the file a person keeps so that a new
 * box can open their copy after the old box is lost.
 *
 * The key inside is sealed with a phrase the person chooses. The phrase is stretched with
 * PBKDF2-SHA256 and a random salt, and the key is sealed with AES-256-GCM. The copy id and the
 * key version are bound into the seal. This box makes the file once for each request and gives
 * it to the person. It keeps neither the file nor the phrase.
 */
class CopyKeyFile
{
    public const FORMAT = 'cga-copy-key';

    public const VERSION = 1;

    public const MIN_PHRASE = 8;

    /** The fewest and the most stretching rounds a file may name. */
    private const MIN_ROUNDS = 1000;

    private const MAX_ROUNDS = 5000000;

    /** Stretching rounds for a new file. The setting can raise or lower it within the bounds. */
    public function rounds(): int
    {
        $set = (int) config('replication.key_file_rounds');

        return max(self::MIN_ROUNDS, min(self::MAX_ROUNDS, $set > 0 ? $set : 210000));
    }

    /**
     * Makes the file. $about is shown in the file as it is; $secret is sealed.
     *
     * @param  array<string, mixed>  $about
     * @param  array<string, mixed>  $secret
     * @return array<string, mixed>
     */
    public function make(array $about, array $secret, string $phrase, string $copyId, int $keyVersion): array
    {
        $salt = random_bytes(16);
        $rounds = $this->rounds();
        $wrap = hash_pbkdf2('sha256', $phrase, $salt, $rounds, 32, true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt((string) json_encode($secret, JSON_UNESCAPED_SLASHES), 'aes-256-gcm', $wrap, OPENSSL_RAW_DATA, $iv, $tag, self::bound($copyId, $keyVersion), 16);
        if ($cipher === false) {
            throw new \RuntimeException(__('The key file could not be sealed.'));
        }

        return ['format' => self::FORMAT, 'version' => self::VERSION] + $about + [
            'copy' => $copyId, 'key_version' => $keyVersion,
            'stretch' => ['name' => 'pbkdf2-sha256', 'rounds' => $rounds, 'salt' => base64_encode($salt)],
            'sealed' => base64_encode($iv.$tag.$cipher),
        ];
    }

    /**
     * Opens a file with the phrase. Null when the file is not a key file, or the phrase does not
     * open it, or the file was changed.
     *
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>|null
     */
    public function open(array $file, string $phrase): ?array
    {
        if (($file['format'] ?? null) !== self::FORMAT || ($file['version'] ?? null) !== self::VERSION
            || ! is_string($file['copy'] ?? null) || ! is_int($file['key_version'] ?? null) || ! is_array($file['stretch'] ?? null)) {
            return null;
        }
        $stretch = $file['stretch'];
        $rounds = $stretch['rounds'] ?? null;
        $salt = base64_decode((string) ($stretch['salt'] ?? ''), true);
        $raw = base64_decode((string) ($file['sealed'] ?? ''), true);
        if (($stretch['name'] ?? null) !== 'pbkdf2-sha256' || ! is_int($rounds) || $rounds < self::MIN_ROUNDS || $rounds > self::MAX_ROUNDS
            || ! is_string($salt) || strlen($salt) < 16 || ! is_string($raw) || strlen($raw) < 29) {
            return null;
        }
        $wrap = hash_pbkdf2('sha256', $phrase, $salt, $rounds, 32, true);
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $wrap, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::bound($file['copy'], $file['key_version']));
        $secret = is_string($plain) ? json_decode($plain, true) : null;

        return is_array($secret) ? $secret : null;
    }

    private static function bound(string $copyId, int $keyVersion): string
    {
        return self::FORMAT.'|'.$copyId.'|'.$keyVersion;
    }
}
