<?php

namespace App\Services\Flows\Spoken;

use RuntimeException;

/**
 * Lane F29-W1: what a spoken run carries from one spoken turn to the next.
 *
 * The box keeps nothing of a spoken turn but the run itself (flow_runs). Everything else the next
 * turn needs travels with the voice loop as one closed token: which run is spoken, the question
 * that waits (a field of an input step, a question of a check step, an order read back and not yet
 * confirmed) and the sealed values of a later act (a ballot's ranking). The voice loop holds the
 * token in its memory only and sends it back with the next words. It cannot read it.
 *
 * How the token is closed: JSON, padded to a fixed block size so its length does not tell how many
 * names were ranked; XSalsa20-Poly1305 (sodium secretbox) under a fresh nonce; the key is derived
 * for one person (HKDF-SHA256 over the box's application key with the person's id). A token of
 * another person, a changed token and a token past its time do not open. The token is never
 * written to a table, a cache, a log or the conversation record.
 */
final class SpokenCarry
{
    /** The padded size of the closed text grows in steps of this many bytes. */
    private const BLOCK = 1024;

    /** The largest token taken from the voice loop, in characters. */
    public const MAX = 16384;

    /** Seconds a token opens after it was made (setting flows.spoken.carry_seconds). */
    public static function seconds(): int
    {
        return max(60, (int) config('flows.spoken.carry_seconds', 1800));
    }

    public static function seal(string $userId, array $state): string
    {
        $plain = (string) json_encode(['exp' => time() + self::seconds()] + $state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $plain = str_pad($plain, (int) (ceil((strlen($plain) + 1) / self::BLOCK) * self::BLOCK), ' ');
        $key = self::key($userId);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $closed = sodium_crypto_secretbox($plain, $nonce, $key);
        sodium_memzero($key);
        sodium_memzero($plain);

        return rtrim(strtr(base64_encode($nonce.$closed), '+/', '-_'), '=');
    }

    /** The state of a token made for this person, or null when it does not open or is past its time. */
    public static function open(string $userId, ?string $token): ?array
    {
        if (! is_string($token) || $token === '' || strlen($token) > self::MAX) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $key = self::key($userId);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        sodium_memzero($key);
        if ($plain === false) {
            return null;
        }
        $state = json_decode(rtrim($plain, ' '), true);
        if (! is_array($state) || (int) ($state['exp'] ?? 0) < time()) {
            return null;
        }
        unset($state['exp']);

        return $state;
    }

    private static function key(string $userId): string
    {
        $app = (string) config('app.key');
        if ($app === '') {
            throw new RuntimeException(__('This box has no application key.'));
        }
        if (str_starts_with($app, 'base64:')) {
            $app = (string) base64_decode(substr($app, 7), true);
        }

        return hash_hkdf('sha256', $app, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'flow-spoken-carry|'.$userId);
    }
}
