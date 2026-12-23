<?php

namespace App\Services\Display;

use App\Services\Household\SharedDisplay;
use Illuminate\Support\Facades\Cache;

/**
 * W-0538 - who is speaking at a shared display, and what that is good for.
 *
 * The room loop sends the print of a heard voice. This class proposes the closest member of the
 * household and decides what the display must ask before it acts:
 *
 *   act "open"     a thing for the whole household (a timer, music, a shared list).
 *                  A strong match goes on. A weak match, or none, asks who it is: a tap on a name.
 *   act "private"  a person's own items. The display always asks for that person's PIN or passkey.
 *                  A voice match only puts the person first on the picker.
 *   act "locked", "payment", "vote"
 *                  never on a shared display by voice. The person uses their own device.
 *
 * A voice match never changes who is signed in, never opens private data, a locked area, a payment
 * or a vote. Without an enrolment everything works by asking.
 *
 * The proposal and the tapped answer are kept in the cache for a short time, for the household's
 * display and its room loop only. They hold a person id and a strength, never a print or words.
 */
class SpeakerGate
{
    public const ACTS = ['open', 'private', 'locked', 'payment', 'vote'];

    /** Seconds a proposal and an answer stay for the display. */
    public const TTL = 90;

    /** Seconds an enrolment waits for the room loop. */
    public const ENROL_TTL = 300;

    public function __construct(private readonly SharedDisplay $display, private readonly VoicePrints $prints) {}

    /**
     * The closest member of the household for a heard voice, with its strength: "strong", "weak" or "none".
     *
     * @param  list<float|int>  $heard
     * @return array{user_id: ?string, name: ?string, strength: string}
     */
    public function propose(string $householdId, array $heard, string $model = ''): array
    {
        $people = $this->display->people($householdId);
        $names = array_column($people, 'name', 'user_id');
        $match = $this->prints->closest(array_keys($names), $heard, $model);
        if ($match['user_id'] === null || $match['score'] < self::weakAt()) {
            return ['user_id' => null, 'name' => null, 'strength' => 'none'];
        }
        $strong = $match['score'] >= self::strongAt() && ($match['score'] - $match['second']) >= self::margin();

        return ['user_id' => $match['user_id'], 'name' => (string) ($names[$match['user_id']] ?? ''), 'strength' => $strong ? 'strong' : 'weak'];
    }

    /**
     * What the display asks before it acts: "none", "who" (tap a name), "unlock" (PIN or passkey)
     * or "refuse" (use your own device). An act this class does not know counts as private.
     */
    public static function ask(string $strength, string $act): string
    {
        $act = in_array($act, self::ACTS, true) ? $act : 'private';

        return match ($act) {
            'open' => $strength === 'strong' ? 'none' : 'who',
            'private' => 'unlock',
            default => 'refuse',
        };
    }

    /** The sentence the room loop says for an ask. */
    public static function say(string $ask, ?string $name): string
    {
        return match ($ask) {
            'who' => $name ? __('Is this :name? Tap your name on the screen.', ['name' => $name]) : __('Who is speaking? Tap your name on the screen.'),
            'unlock' => __('That is private. Unlock the screen with your PIN or passkey.'),
            'refuse' => __('I cannot do that on a shared screen. Use your own device.'),
            default => '',
        };
    }

    /** Keeps the newest proposal for the household's display. */
    public function heard(string $householdId, array $proposal, string $act): array
    {
        $act = in_array($act, self::ACTS, true) ? $act : 'private';
        $ask = self::ask($proposal['strength'], $act);
        $entry = ['user_id' => $proposal['user_id'], 'strength' => $proposal['strength'], 'act' => $act, 'ask' => $ask, 'at' => time()];
        Cache::put(self::key('heard', $householdId), $entry, self::TTL);
        // Work row W-1080: the household where the voice of this person was last matched strongly.
        if ($proposal['user_id'] !== null && $proposal['strength'] === 'strong') {
            Cache::put(self::key('matched', (string) $proposal['user_id']), $householdId, self::TTL);
        }
        // A new voice clears the tap of the voice before.
        Cache::forget(self::key('answer', $householdId));

        return $entry;
    }

    /**
     * The newest proposal for the display, with the name read from the picker list, or null.
     *
     * @return array{user_id: ?string, name: ?string, strength: string, act: string, ask: string}|null
     */
    public function current(string $householdId): ?array
    {
        $entry = Cache::get(self::key('heard', $householdId));
        if (! is_array($entry)) {
            return null;
        }
        $names = array_column($this->display->people($householdId), 'name', 'user_id');
        // A person who left the household since is not proposed.
        $id = isset($entry['user_id'], $names[$entry['user_id']]) ? (string) $entry['user_id'] : null;

        return ['user_id' => $id, 'name' => $id !== null ? (string) $names[$id] : null, 'strength' => $id !== null ? (string) $entry['strength'] : 'none',
            'act' => (string) $entry['act'], 'ask' => (string) $entry['ask']];
    }

    /**
     * Work row W-1080: true when the newest voice heard at the display where this person was last
     * matched is this person, with a strong match, in the last TTL seconds. A spoken yes then counts
     * as confirmed by voice print. A weak match, no match, or a newer voice of another person: false.
     * A match only sets the level of the record. It never signs anybody in and opens nothing.
     */
    public function matched(string $userId): bool
    {
        $householdId = Cache::get(self::key('matched', $userId));
        if (! is_string($householdId) || $householdId === '') {
            return false;
        }
        $entry = Cache::get(self::key('heard', $householdId));

        return is_array($entry) && ($entry['user_id'] ?? null) === $userId && ($entry['strength'] ?? null) === 'strong'
            && time() - (int) ($entry['at'] ?? 0) <= self::TTL;
    }

    /** A member tapped their name for an open act. The room loop reads it and goes on. */
    public function answer(string $householdId, string $userId): void
    {
        Cache::put(self::key('answer', $householdId), ['user_id' => $userId, 'at' => time()], self::TTL);
        Cache::forget(self::key('heard', $householdId));
    }

    /** @return array{user_id: string, name: string}|null */
    public function answered(string $householdId): ?array
    {
        $entry = Cache::get(self::key('answer', $householdId));
        if (! is_array($entry)) {
            return null;
        }
        $names = array_column($this->display->people($householdId), 'name', 'user_id');

        return isset($names[$entry['user_id']]) ? ['user_id' => (string) $entry['user_id'], 'name' => (string) $names[$entry['user_id']]] : null;
    }

    /**
     * The person starts an enrolment. The room loop of each of their households may take it for
     * a few minutes.
     *
     * @param  list<string>  $householdIds
     */
    public function startEnrol(string $userId, array $householdIds): void
    {
        foreach ($householdIds as $h) {
            Cache::put(self::key('enrol', $h), $userId, self::ENROL_TTL);
        }
    }

    /** The person who waits to enrol at this household's room loop, or null. */
    public function pendingEnrol(string $householdId): ?string
    {
        $id = Cache::get(self::key('enrol', $householdId));

        return is_string($id) && $this->display->isMember($householdId, $id) ? $id : null;
    }

    /**
     * Ends the person's waiting enrolment in the given households.
     *
     * @param  list<string>  $householdIds
     */
    public function endEnrol(string $userId, array $householdIds): void
    {
        foreach ($householdIds as $h) {
            if (Cache::get(self::key('enrol', $h)) === $userId) {
                Cache::forget(self::key('enrol', $h));
            }
        }
    }

    /** The score at or above which a match is strong. The node operator may change it in config/display.php. */
    public static function strongAt(): float
    {
        return (float) config('display.speaker_strong', 0.80);
    }

    /** Below this score a voice is nobody's. */
    public static function weakAt(): float
    {
        return (float) config('display.speaker_weak', 0.55);
    }

    /** A strong match must also lead the next person by this much. */
    public static function margin(): float
    {
        return (float) config('display.speaker_margin', 0.08);
    }

    private static function key(string $what, string $householdId): string
    {
        return 'pas:'.$what.':'.$householdId;
    }
}
