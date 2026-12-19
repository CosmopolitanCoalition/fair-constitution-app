<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * W-0602 - the seal on a ballot card (operator ruling 2026-12-13, the assistant may carry the ranking).
 *
 * A ballot card is one row of assistant_approvals. The choices the person stated are kept on that
 * row in the column `sealed`, and nowhere else. This class is the only writer and the only reader
 * of that column.
 *
 * How the seal is made:
 *  - The choices are written as JSON and padded to a fixed block size, so the length of the seal
 *    does not tell how many people were ranked.
 *  - The key is derived for one card: HKDF-SHA256 over the node's application key, with the card
 *    id and the person's id as the context. A seal copied to another card or another person does
 *    not open.
 *  - The text is closed with XSalsa20-Poly1305 (sodium secretbox) under a fresh random nonce.
 *
 * The seal protects the ranking in the database, in a copy of the database and in every list
 * that reads the approval rows. It does not protect it from a program that holds both the
 * application key and the database. The ballot store has the same limit.
 *
 * How the seal is destroyed: the column is set to null. The key is never stored, so nothing is
 * left to open. That happens when the card is approved, refused, replaced or past its time.
 */
class BallotSeal
{
    /** The tools whose cards carry a seal. */
    public const TOOLS = ['blt_cast_ballot', 'blt_ballot_approve', 'blt_referendum_vote'];

    /** The padded size of the sealed text grows in steps of this many bytes. */
    private const BLOCK = 1024;

    /** True when this node has the column. A node before its database update makes no ballot card. */
    public static function ready(): bool
    {
        return (bool) rescue(fn () => Schema::hasTable('assistant_approvals') && Schema::hasColumn('assistant_approvals', 'sealed'), false, false);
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
        DB::table('assistant_approvals')->where('id', $cardId)->where('user_id', $userId)->whereNotNull('sealed')
            ->where(fn ($w) => $w->where('status', '!=', 'pending')->orWhere('expires_at', '<=', now()))
            ->update(['sealed' => null, 'updated_at' => now()]);
    }

    /**
     * Destroys every seal that is no longer waiting, for one person or for the whole node, and
     * marks a card past its time as expired. The approval table holds a few rows a person, and
     * only rows that still carry a seal are touched. Returns how many seals were destroyed.
     */
    public static function sweep(?string $userId = null): int
    {
        if (! self::ready()) {
            return 0;
        }
        $rows = fn () => DB::table('assistant_approvals')->whereNotNull('sealed')->when($userId !== null, fn ($q) => $q->where('user_id', $userId));
        $late = $rows()->where('status', 'pending')->where('expires_at', '<=', now())
            ->update(['sealed' => null, 'status' => 'expired', 'updated_at' => now()]);
        $decided = $rows()->where('status', '!=', 'pending')->update(['sealed' => null, 'updated_at' => now()]);

        return $late + $decided;
    }

    /** The key of one card of one person. It is derived on each use and never stored. */
    private static function key(string $cardId, string $userId): string
    {
        $app = (string) config('app.key');
        if (str_starts_with($app, 'base64:')) {
            $app = (string) base64_decode(substr($app, 7), true);
        }
        if ($app === '') {
            throw new RuntimeException('This box has no application key, so a ballot card cannot be sealed.');
        }

        return hash_hkdf('sha256', $app, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'assistant-ballot-card|'.strtolower($cardId).'|'.strtolower($userId));
    }
}
