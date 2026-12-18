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
 *
 * Lane wi-voice-state-card: "transcribing" is the time after the microphone closed and before the
 * words are written down. On a helper box it lasts until the main box returns the words. The
 * state is kept per box (VoiceBox), so a screen shows the loop of its own box.
 */
class VoiceLoopState
{
    public const STATES = ['idle', 'listening', 'transcribing', 'thinking', 'speaking', 'dictating', 'waiting', 'error'];

    /** States in which the microphone records a request. */
    public const OPEN = ['listening', 'dictating', 'waiting'];

    /** A loop that has not reported for this many seconds is not running. */
    public const LIVE_SECONDS = 75;

    /** The cache prefix of the loop state (VoiceBox names the entries). */
    private const PREFIX = 'vlp:loop';

    /** How long a failure stays on the display after it happened. */
    public const FAULT_SECONDS = 30;

    /**
     * @param  array{box: ?string, bound: bool}|null  $box  the box of the loop (VoiceBox::ofKey); null writes the person's entry only
     */
    public function put(string $userId, string $state, ?string $mic = null, ?string $fault = null, ?int $window = null, ?array $box = null): void
    {
        $now = now()->getTimestamp();
        $keys = VoiceBox::writeKeys(self::PREFIX, $userId, $box ?? ['box' => null, 'bound' => true]);
        $old = Cache::get($keys[0]) ?? [];
        if ($fault !== null) {
            $faultAt = $now;
        } elseif (in_array($state, ['listening', 'dictating', 'waiting', 'transcribing', 'thinking'], true)) {
            // A new request starts: the earlier failure is over.
            [$fault, $faultAt] = [null, null];
        } else {
            [$fault, $faultAt] = [$old['fault'] ?? null, $old['fault_at'] ?? null];
        }
        $entry = [
            'state' => $state,
            'mic' => $mic === 'none' ? 'none' : (in_array($state, self::OPEN, true) ? 'open' : 'closed'),
            'fault' => $fault,
            'fault_at' => $faultAt,
            'until' => $state === 'waiting' && $window ? $now + $window : null,
            'at' => $now,
        ];
        foreach ($keys as $key) {
            Cache::put($key, $entry, 120);
        }
    }

    /**
     * What the display shows. state is none when no voice loop reported for this person, and
     * offline when it stopped reporting. left is the seconds left to answer yes or no.
     * $screen is what the screen reads (VoiceBox::ofScreen): null shows the newest loop of the person.
     *
     * @return array{state: string, mic: string, fault: ?string, fault_text: ?string, left: int, live: bool}
     */
    public function view(string $userId, ?string $screen = null): array
    {
        $s = null;
        foreach (VoiceBox::readKeys(self::PREFIX, $userId, $screen) as $key) {
            if (is_array($s = Cache::get($key))) {
                break;
            }
        }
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
}
