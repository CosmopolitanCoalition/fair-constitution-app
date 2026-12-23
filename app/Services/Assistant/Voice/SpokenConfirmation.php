<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\ToolCatalog;
use Illuminate\Support\Facades\Cache;

/**
 * Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): the spoken confirmation of a
 * high risk request of the assistant. It is equal to the approval on a screen.
 *
 * A request that goes into the record (a form filing) waits on a card. A person who cannot see or
 * touch a screen confirms it by voice, in three steps:
 *
 *   1. THE READ-BACK. The assistant says what the card shows: the title and every value line.
 *      It then asks "Shall I do it?". The question holds no word that is itself an answer, so
 *      the assistant's own voice cannot answer it (OwnSpeech).
 *   2. THE YES. Only a clear yes of the closed list CLEAR_YES counts. "Okay", "sure", "yeah" or
 *      any other words are not a yes to a filing. The yes must come through the same voice key
 *      as the read-back, inside the time the read-back holds. The person of that key is the
 *      signed-in speaker of the turn.
 *   3. THE FILING. The card is decided as approved by voice and its tool runs through the same
 *      path as a card approved on a screen (AssistantService::runApproved), marked as confirmed
 *      by voice (App\Domain\Engine\ConfirmedBy).
 *
 * A no rejects the card. Silence and unclear words file nothing. The card stays on the screen for
 * a person who uses a screen.
 *
 * What is NOT confirmed here, and stays on its screen:
 *   - a ballot card. Its choices are secret. They are never said in this conversation, which is
 *     kept. A ballot is cast by voice in the ballot guide, whose read-back is a private turn
 *     (App\Services\Flows\Spoken\SpokenFlows).
 *   - a card with no catalog tool (a write of the coding agent, a card of a guide). Its card does
 *     not hold the full content, so no exact read-back exists.
 *   - a read-back longer than MAX_CHARS. It cannot be said in one answer.
 *
 * The note that a read-back was said is held in the cache only. Nothing about it is stored.
 */
class SpokenConfirmation
{
    /** The closed list of words that confirm a filing. */
    public const CLEAR_YES = '/^(yes|yes i do|yes do it|yes file it|yes i confirm|i confirm|confirm|i approve|approve|approve it|yes approve it)$/';

    /** The most characters of a read-back. A longer card is approved on a screen. */
    public const MAX_CHARS = 3000;

    public const QUESTION = 'Shall I do it?';

    public const UNCLEAR = 'I did not hear a clear answer for that one. Nothing was done.';

    public const NOT_READ = 'That one is high risk. Approve it on the screen.';

    /** The id of the request whose read-back was made in this turn, or null. The voice path opens its answer window. */
    public static ?string $asked = null;

    /** Seconds a read-back holds. From the settings, kept between 30 seconds and 30 minutes. */
    public static function seconds(): int
    {
        return max(30, min(1800, (int) config('assistant.voice.read_back_s', 600)));
    }

    /** True when this request can be confirmed by voice: a pending high risk card of a catalog tool with no sealed ballot. */
    public function covers(object $a): bool
    {
        return ($a->risk ?? '') === 'high' && ($a->sealed ?? null) === null && ($a->kind ?? '') !== 'ballot'
            && is_string($a->tool ?? null) && ToolCatalog::find($a->tool) !== null
            && $this->words($a) !== null;
    }

    /** True for a clear yes of the closed list. $t is in lower case with no marks. */
    public static function clearYes(string $t): bool
    {
        return preg_match(self::CLEAR_YES, trim($t)) === 1;
    }

    /**
     * Says the read-back of a request and notes it for this person and this voice key.
     * Null when the request has no read-back (covers() is false).
     */
    public function readBack(string $userId, object $a, string $keyId): ?string
    {
        if (! $this->covers($a)) {
            return null;
        }
        $seconds = self::seconds();
        Cache::put(self::key($userId), ['approval' => (string) $a->id, 'key' => $keyId, 'until' => now()->getTimestamp() + $seconds], $seconds + 5);
        self::$asked = (string) $a->id;

        return $this->words($a);
    }

    /** True when the read-back of this request was said through this voice key and still holds. */
    public function wasRead(string $userId, string $approvalId, string $keyId): bool
    {
        $n = Cache::get(self::key($userId));

        return is_array($n) && hash_equals((string) ($n['approval'] ?? ''), $approvalId) && (string) ($n['key'] ?? '') === $keyId
            && now()->getTimestamp() <= (int) ($n['until'] ?? 0);
    }

    /** Ends the note. A request is confirmed once. */
    public function forget(string $userId): void
    {
        Cache::forget(self::key($userId));
    }

    /** The words of the read-back: the title and every line of the card, then the question. Null when too long. */
    private function words(object $a): ?string
    {
        $lines = [rtrim((string) preg_replace('/^Run:\s*/', 'I am ready to do this: ', (string) $a->title), '.').'.'];
        // The first line of a card is the description of the tool. It is not a value of the request, so it is not read.
        $does = trim((string) (ToolCatalog::find((string) $a->tool)['does'] ?? ''));
        foreach (preg_split('/\R/', (string) ($a->detail ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line === $does) {
                continue;
            }
            // A form id and a record id tell a listener nothing. The label of the line is said, and that an item is named.
            $line = (string) preg_replace('/\s*\(F-[A-Z]{3}-\d{3}\)/', '', $line);
            $line = (string) preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', 'the item you named', $line);
            $lines[] = rtrim($line, '.').'.';
        }
        $lines[] = __(self::QUESTION);
        $text = implode(' ', $lines);

        return mb_strlen($text) <= self::MAX_CHARS ? $text : null;
    }

    private static function key(string $userId): string
    {
        return 'vlp:read-back:'.$userId;
    }
}
