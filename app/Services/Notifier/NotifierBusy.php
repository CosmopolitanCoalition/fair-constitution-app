<?php

namespace App\Services\Notifier;

use App\Services\Assistant\Voice\VoiceLoopState;
use Illuminate\Support\Facades\Cache;

/**
 * Lane notifier (W-0736): whether the person is dictating or in a live call on the display.
 *
 * Dictation is read from the state the room voice loop reports (VoiceLoopState). A live call is
 * marked by the display with mark() and ends with mark(..., false). A call mark that is never
 * ended runs out after the busy_max_seconds setting. Held in the cache only.
 */
class NotifierBusy
{
    public const KINDS = ['call', 'dictation'];

    public function __construct(private readonly VoiceLoopState $loop) {}

    /** Marks or ends a live call or a dictation of the person. Returns false for an unknown kind. */
    public function mark(string $userId, string $kind, bool $on): bool
    {
        if (! in_array($kind, self::KINDS, true)) {
            return false;
        }
        if ($on) {
            Cache::put(self::key($kind, $userId), now()->getTimestamp(), max(60, (int) config('notifier.busy_max_seconds', 7200)));
        } else {
            Cache::forget(self::key($kind, $userId));
        }

        return true;
    }

    /** call or dictation while the person is busy, else null. */
    public function busy(string $userId): ?string
    {
        if (Cache::has(self::key('call', $userId))) {
            return 'call';
        }
        if (Cache::has(self::key('dictation', $userId)) || $this->loop->view($userId)['state'] === 'dictating') {
            return 'dictation';
        }

        return null;
    }

    private static function key(string $kind, string $userId): string
    {
        return 'ntf:busy:'.$kind.':'.$userId;
    }
}
