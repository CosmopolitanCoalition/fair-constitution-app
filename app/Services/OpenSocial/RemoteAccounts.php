<?php

namespace App\Services\OpenSocial;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * W-1114. The outside accounts this box knows: the public key each one signs with, and where it takes its
 * messages. A profile is read from its own server only, a bounded number of times in a minute.
 */
class RemoteAccounts
{
    public const TABLE = 'open_social_remote';

    /** The longest address this box keeps. */
    public const LONGEST = 500;

    public function __construct(private readonly SocialWire $wire) {}

    public function known(string $actor): ?object
    {
        return DB::table(self::TABLE)->where('actor', $actor)->first();
    }

    /** The account that owns this key. $again reads it from its server also when the box has it. */
    public function byKey(string $keyId, object $profile, bool $again = false): ?object
    {
        if (! self::address($keyId)) {
            return null;
        }
        $row = $again ? null : DB::table(self::TABLE)->where('key_id', $keyId)->first();
        if ($row !== null) {
            return $row;
        }
        $host = self::host($keyId);
        $miss = 'open-social-miss:'.hash('sha256', $keyId);
        if (Cache::has($miss) || RateLimiter::tooManyAttempts('open-social-read:'.$host, max(1, (int) config('open_social.reads_per_server', 30)))
            || RateLimiter::tooManyAttempts('open-social-read', max(1, (int) config('open_social.reads_per_minute', 300)))) {
            return null;
        }
        RateLimiter::hit('open-social-read:'.$host);
        RateLimiter::hit('open-social-read');
        $facts = $this->facts($keyId, $profile);
        if ($facts === null) {
            Cache::put($miss, true, 60);

            return null;
        }
        $set = $facts + ['read_at' => now()];
        DB::table(self::TABLE)->upsert([$set + ['id' => (string) Str::uuid()]], ['actor'], array_keys(array_diff_key($set, ['actor' => 1])));

        return $this->known($facts['actor']);
    }

    /** @return array<string, ?string>|null what the server of the account says, when the key and the account name each other */
    private function facts(string $keyId, object $profile): ?array
    {
        $at = explode('#', $keyId)[0];
        $doc = $this->wire->read($at, $profile);
        $owner = $doc === null ? null : (isset($doc['publicKeyPem']) ? ($doc['owner'] ?? null) : ($doc['id'] ?? null));
        if (! is_string($owner) || ! self::address($owner) || self::host($owner) !== self::host($keyId)) {
            return null;
        }
        if ($owner !== $at) {
            $doc = $this->wire->read($owner, $profile); // the key has an address of its own
        }
        if ($doc === null || ($doc['id'] ?? null) !== $owner || ! is_string($doc['inbox'] ?? null) || ! self::address($doc['inbox'])) {
            return null;
        }
        $keys = is_array($doc['publicKey'] ?? null) ? (array_is_list($doc['publicKey']) ? $doc['publicKey'] : [$doc['publicKey']]) : [];
        foreach ($keys as $key) {
            if (is_array($key) && ($key['id'] ?? null) === $keyId && ($key['owner'] ?? $owner) === $owner && is_string($key['publicKeyPem'] ?? null) && HttpSignatures::usable($key['publicKeyPem'])) {
                $shared = is_array($doc['endpoints'] ?? null) ? ($doc['endpoints']['sharedInbox'] ?? null) : null;
                $name = self::plain($doc['name'] ?? null, 200);
                $user = self::plain($doc['preferredUsername'] ?? null, 100);

                return [
                    'actor' => $owner, 'key_id' => $keyId, 'public_pem' => $key['publicKeyPem'], 'inbox' => $doc['inbox'],
                    // A shared address of another server would let one account send this box's messages elsewhere.
                    'shared_inbox' => is_string($shared) && self::address($shared) && self::host($shared) === self::host($doc['inbox']) ? $shared : null,
                    'name' => $name ?? $user, 'address' => $user !== null ? mb_substr('@'.$user.'@'.self::host($owner), 0, 320) : null,
                ];
            }
        }

        return null;
    }

    /** An https address of a usual length. */
    public static function address(string $url): bool
    {
        return strlen($url) <= self::LONGEST && preg_match('#^https://[^/\s@"<>]+(/[^\s"<>]*)?$#i', $url) === 1;
    }

    public static function host(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /** One line of plain text from another server, with no hidden signs in it. */
    private static function plain(mixed $value, int $max): ?string
    {
        $text = is_string($value) ? trim((string) preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($value))) : '';

        return $text !== '' ? mb_substr($text, 0, $max) : null;
    }
}
