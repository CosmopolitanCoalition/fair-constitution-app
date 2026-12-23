<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * W-0602 - the seal on a ballot card (operator ruling 2026-12-13, the assistant may carry the ranking).
 *
 * A ballot card is one row of assistant_approvals. W-0763: the choices the person stated are not
 * kept on that row, or in any other row. They are kept sealed in the cache, under the card id
 * only, with a time limit that ends when the card ends. A backup of the database therefore holds
 * no ranking at all. This class is the only writer and the only reader of that cache entry.
 *
 * How the seal is made:
 *  - The choices are written as JSON and padded to a fixed block size, so the length of the seal
 *    does not tell how many people were ranked.
 *  - The key is derived for one card: HKDF-SHA256 over the node's application key, with the card
 *    id and the person's id as the context. A seal copied to another card or another person does
 *    not open.
 *  - The text is closed with XSalsa20-Poly1305 (sodium secretbox) under a fresh random nonce.
 *
 * Where the seal is kept: the cache store of the node. When that store is the database (a table
 * row), the file store is used in its place, so the seal is never a database row.
 *
 * How the seal is destroyed: the cache entry is removed when the card is approved, refused,
 * replaced or decided, and it ends by itself at the card's time limit. The key is never stored,
 * so nothing is left to open. The column assistant_approvals.sealed is no longer written; it
 * stays null (a card made before W-0763 loses it at the next sweep).
 */
class BallotSeal
{
    /** The tools whose cards carry a seal. */
    public const TOOLS = ['blt_cast_ballot', 'blt_ballot_approve', 'blt_referendum_vote', 'blt_board_chair_vote'];

    /** The padded size of the sealed text grows in steps of this many bytes. */
    private const BLOCK = 1024;

    /** True when this node has the approval table with its seal column. A node before its database update makes no ballot card. */
    public static function ready(): bool
    {
        return (bool) rescue(fn () => Schema::hasTable('assistant_approvals') && Schema::hasColumn('assistant_approvals', 'sealed'), false, false);
    }

    /**
     * Seals the choices of one card and keeps the seal in the cache until the card ends.
     *
     * @param  array<string, mixed>  $choices
     */
    public static function keep(string $cardId, string $userId, array $choices, \DateTimeInterface $until): void
    {
        $seconds = max(1, $until->getTimestamp() - time());
        self::store()->put(self::cacheKey($cardId), self::seal($cardId, $userId, $choices), $seconds);
    }

    /** The seal of one card, or null when it is gone (decided, ended, or never made). */
    public static function held(string $cardId): ?string
    {
        $sealed = self::store()->get(self::cacheKey($cardId));

        return is_string($sealed) && $sealed !== '' ? $sealed : null;
    }

    /** Takes the seal of one card out of the cache: it can be taken once. */
    public static function take(string $cardId): ?string
    {
        $sealed = self::store()->pull(self::cacheKey($cardId));

        return is_string($sealed) && $sealed !== '' ? $sealed : null;
    }

    /** Destroys the seal of one card. */
    public static function forget(string $cardId): void
    {
        self::store()->forget(self::cacheKey($cardId));
    }

    /**
     * Closes the choices for one card of one person.
     *
     * @param  array<string, mixed>  $choices
     */
    public static function seal(string $cardId, string $userId, array $choices): string
    {
        $plain = (string) json_encode($choices, JSON_UNESCAPED_SLASHES);
        $plain = str_pad($plain, (int) (ceil((strlen($plain) + 1) / self::BLOCK) * self::BLOCK), ' ');
        $key = self::key($cardId, $userId);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $closed = sodium_crypto_secretbox($plain, $nonce, $key);
        sodium_memzero($key);
        sodium_memzero($plain);

        return base64_encode($nonce.$closed);
    }

    /**
     * Opens a seal for the card and the person it was made for. Null when it does not open.
     *
     * @return array<string, mixed>|null
     */
    public static function open(string $cardId, string $userId, ?string $sealed): ?array
    {
        $raw = $sealed === null || $sealed === '' ? false : base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $key = self::key($cardId, $userId);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        sodium_memzero($key);
        if ($plain === false) {
            return null;
        }
        $choices = json_decode(rtrim($plain, ' '), true);

        return is_array($choices) ? $choices : null;
    }

    /**
     * Destroys the seal of one card that is no longer waiting: decided, or past its time.
     * Approvals::decide calls this at the moment a card is decided.
     */
    public static function destroyDecided(string $userId, string $cardId): void
    {
        if (! self::ready()) {
            return;
        }
        $waiting = DB::table('assistant_approvals')->where('id', $cardId)->where('user_id', $userId)
            ->where('status', 'pending')->where('expires_at', '>', now())->exists();
        if (! $waiting) {
            self::forget($cardId);
        }
    }

    /**
     * Ends the cards that are past their time, for one person or for the whole node, and destroys
     * their seals. A seal ends by itself at the card's time limit; this also clears a seal that a
     * card made before W-0763 still holds in its row. Returns how many cards it closed.
     */
    public static function sweep(?string $userId = null): int
    {
        if (! self::ready()) {
            return 0;
        }
        $mine = fn ($q) => $q->when($userId !== null, fn ($w) => $w->where('user_id', $userId));
        // The cache entry of a card past its time has ended with it (its time limit is the card's).
        $late = DB::table('assistant_approvals')->whereIn('tool', self::TOOLS)->where('status', 'pending')->where('expires_at', '<=', now())
            ->tap($mine)->update(['sealed' => null, 'status' => 'expired', 'updated_at' => now()]);
        $old = DB::table('assistant_approvals')->whereNotNull('sealed')->tap($mine)->update(['sealed' => null, 'updated_at' => now()]);

        return $late + $old;
    }

    /** The cache entry of one card. It names the card only, never the person. */
    private static function cacheKey(string $cardId): string
    {
        return 'assistant-ballot-card:'.strtolower($cardId);
    }

    /** The cache store that keeps seals: the node's store, or the file store when that is the database. */
    private static function store(): \Illuminate\Contracts\Cache\Repository
    {
        $name = (string) config('cache.default');
        if ((string) config("cache.stores.{$name}.driver") === 'database') {
            $name = 'file';
        }

        return Cache::store($name);
    }

    /** The key of one card of one person. It is derived on each use and never stored. */
    private static function key(string $cardId, string $userId): string
    {
        $app = (string) config('app.key');
        if (str_starts_with($app, 'base64:')) {
            $app = (string) base64_decode(substr($app, 7), true);
        }
        if ($app === '') {
            throw new RuntimeException(__('This box has no application key, so a ballot card cannot be sealed.'));
        }

        return hash_hkdf('sha256', $app, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'assistant-ballot-card|'.strtolower($cardId).'|'.strtolower($userId));
    }
}
