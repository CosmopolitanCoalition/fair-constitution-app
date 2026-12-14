<?php

namespace App\Services\Assistant\Voice;

use Illuminate\Support\Facades\Cache;

/**
 * W-0551 - the true state of the room voice loop and its microphone, for the display.
 *
 * The loop reports each change and repeats its state every 30 seconds. The microphone is shown
 * open only in a state that records a request: listening, dictating, or waiting for a yes or no.
 * In every other state it is closed and only the wake word is heard. A loop that stopped
 * reporting is shown as not running, never as listening. A failure stays shown for 30 seconds,
 * or as long as the microphone is missing. Held in the cache for two minutes, never stored.
 */
class VoiceLoopState
{
    public const STATES = ['idle', 'listening', 'thinking', 'speaking', 'dictating', 'waiting', 'error'];

    /** States in which the microphone records a request. */
    public const OPEN = ['listening', 'dictating', 'waiting'];

    /** A loop that has not reported for this many seconds is not running. */
    public const LIVE_SECONDS = 75;

    /** How long a failure stays on the display after it happened. */
    public const FAULT_SECONDS = 30;

    public function put(string $userId, string $state, ?string $mic = null, ?string $fault = null, ?int $window = null): void
    {
        $now = now()->getTimestamp();
        $old = Cache::get(self::key($userId)) ?? [];
        if ($fault !== null) {
            $faultAt = $now;
        } elseif (in_array($state, ['listening', 'dictating', 'waiting', 'thinking'], true)) {
            // A new request starts: the earlier failure is over.
            [$fault, $faultAt] = [null, null];
        } else {
            [$fault, $faultAt] = [$old['fault'] ?? null, $old['fault_at'] ?? null];
        }
        Cache::put(self::key($userId), [
            'state' => $state,
            'mic' => $mic === 'none' ? 'none' : (in_array($state, self::OPEN, true) ? 'open' : 'closed'),
            'fault' => $fault,
            'fault_at' => $faultAt,
            'until' => $state === 'waiting' && $window ? $now + $window : null,
            'at' => $now,
        ], 120);
    }

    /**
     * What the display shows. state is none when no voice loop reported for this person, and
     * offline when it stopped reporting. left is the seconds left to answer yes or no.
     *
     * @return array{state: string, mic: string, fault: ?string, fault_text: ?string, left: int, live: bool}
     */
    public function view(string $userId): array
    {
        $s = Cache::get(self::key($userId));
        $now = now()->getTimestamp();
        if (! is_array($s)) {
            return ['state' => 'none', 'mic' => 'closed', 'fault' => null, 'fault_text' => null, 'left' => 0, 'live' => false];
        }
        if ($now - (int) $s['at'] > self::LIVE_SECONDS) {
            return ['state' => 'offline', 'mic' => 'closed', 'fault' => null, 'fault_text' => null, 'left' => 0, 'live' => false];
        }
        $state = (string) $s['state'];
        $mic = (string) $s['mic'];
        $left = $s['until'] ? max(0, (int) $s['until'] - $now) : 0;
        if ($state === 'waiting' && $left === 0) {
            // The time to answer ended: the microphone closed.
            [$state, $mic] = ['idle', $mic === 'none' ? 'none' : 'closed'];
        }
        $fault = $s['fault'] ?? null;
        if ($fault !== null && $state !== 'error' && $mic !== 'none' && $now - (int) $s['fault_at'] > self::FAULT_SECONDS) {
            $fault = null;
        }

        return ['state' => $state, 'mic' => $mic, 'fault' => $fault, 'fault_text' => $fault !== null ? VoiceFailures::sentence($fault) : null, 'left' => $left, 'live' => true];
    }

    private static function key(string $userId): string
    {
        return 'vlp:loop:'.$userId;
    }
}
