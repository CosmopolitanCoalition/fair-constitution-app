<?php

namespace App\Services\Node;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Remote login with no password: a computer on the home network asks, and the person at this box lets it in
 * with one press (order of 2026-12-30).
 *
 *   1 The person opens "Remote login" on this box. Only then does the box listen, and only while the panel is open.
 *   2 The other computer sends its name and its public login key. The box holds one request at a time.
 *   3 The screen shows the name and a number. The number comes from the key, so the other computer shows the same
 *     one, and a second computer with the same name has another number.
 *   4 The person says yes or no. Yes gives the key to BoxControl, which turns remote login on with it.
 *
 * Nothing here is a secret: a public key opens nothing by itself. Nothing is written to the database.
 */
final class LoginDoor
{
    /** The panel says "still open" once a minute. The box stops listening this long after the last time. */
    public const LISTEN_SECONDS = 150;

    public const KNOCK_SECONDS = 300;

    /** The same shape as KEY in scripts/ops/box_control.py, without the comment. */
    private const KEY = '/^ssh-ed25519 ([A-Za-z0-9+\/]{60,80}={0,2})(?: .*)?$/D';

    private const LISTEN = 'login-door:listen';

    private const KNOCK = 'login-door:knock';

    public function listen(): void
    {
        Cache::put(self::LISTEN, true, self::LISTEN_SECONDS);
    }

    public function close(): void
    {
        Cache::forget(self::LISTEN);
    }

    public function listening(): bool
    {
        return Cache::get(self::LISTEN) === true;
    }

    /** @return array{id: string, number: string}|string the request, or why there is none: closed, busy, key */
    public function knock(string $name, string $key): array|string
    {
        if (! $this->listening()) {
            return 'closed';
        }
        if (! preg_match(self::KEY, trim($key), $m)) {
            return 'key';
        }
        $name = trim(Str::limit(preg_replace('/[^A-Za-z0-9_.-]+/', '-', $name) ?? '', 40, ''), '-.') ?: 'computer';
        $one = ['id' => (string) Str::uuid(), 'name' => $name, 'number' => self::number($m[1]), 'key' => "ssh-ed25519 {$m[1]} $name", 'answer' => null];
        $now = Cache::get(self::KNOCK);
        // The same computer may ask again. Another one waits until this one has its answer.
        if (is_array($now) && $now['answer'] === null && $now['number'] !== $one['number']) {
            return 'busy';
        }
        Cache::put(self::KNOCK, $one, self::KNOCK_SECONDS);

        return ['id' => $one['id'], 'number' => $one['number']];
    }

    /** What the screen shows, or null when nobody asks. @return array{id: string, name: string, number: string}|null */
    public function waiting(): ?array
    {
        $now = Cache::get(self::KNOCK);

        return is_array($now) && $now['answer'] === null ? ['id' => $now['id'], 'name' => $now['name'], 'number' => $now['number']] : null;
    }

    /** waiting, yes, no, or gone. */
    public function answerFor(string $id): string
    {
        $now = Cache::get(self::KNOCK);

        return is_array($now) && $now['id'] === $id ? ($now['answer'] ?? 'waiting') : 'gone';
    }

    /** The public key of the request that waits, or null when it is gone. The answer is written by settle(). */
    public function keyOf(string $id): ?string
    {
        $now = Cache::get(self::KNOCK);

        return is_array($now) && $now['id'] === $id && $now['answer'] === null ? $now['key'] : null;
    }

    public function settle(string $id, bool $yes): void
    {
        $now = Cache::get(self::KNOCK);
        if (is_array($now) && $now['id'] === $id) {
            Cache::put(self::KNOCK, ['answer' => $yes ? 'yes' : 'no'] + $now, self::KNOCK_SECONDS);
        }
    }

    /** Six digits from the key: the first 8 hex digits of its SHA-256, the last six decimals. The asking computer makes the same. */
    public static function number(string $blob): string
    {
        return str_pad((string) (hexdec(substr(hash('sha256', $blob), 0, 8)) % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
