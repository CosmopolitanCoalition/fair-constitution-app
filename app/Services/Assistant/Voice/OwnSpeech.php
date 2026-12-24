<?php

namespace App\Services\Assistant\Voice;

use Illuminate\Support\Facades\Cache;

/**
 * W-0657 - the words the assistant is saying in the room, so its own voice cannot approve a card.
 *
 * The room loop sends what its microphone heard. While the assistant still says an answer, the
 * microphone can hear that answer: a quoted mail subject "Yes", or the closing words "say approve
 * or reject". A yes or an approve that repeats words of the answer still being said is the
 * assistant's own voice. It decides nothing.
 *
 * The answer is kept in the cache only, for the time it takes to say it: two words a second plus
 * a few seconds for the room to fall quiet, the same estimate ApprovalWindow uses. After that time
 * every yes counts again, so a person is never shut out. Nothing is stored.
 */
final class OwnSpeech
{
    /** The most words of one answer that are kept for the check. */
    private const MOST_WORDS = 400;

    /** Notes the words the assistant is about to say to this person. Empty words clear the note. */
    public static function remember(string $userId, string $speech): void
    {
        $words = self::words($speech);
        if ($words === []) {
            Cache::forget(self::key($userId));

            return;
        }
        $seconds = self::seconds(count($words));
        Cache::put(self::key($userId), ['words' => array_slice($words, 0, self::MOST_WORDS), 'until' => now()->getTimestamp() + $seconds], $seconds + 5);
    }

    /** True when the heard words are a run of the words the assistant is still saying. */
    public static function echoes(string $userId, string $heard): bool
    {
        $note = Cache::get(self::key($userId));
        if (! is_array($note) || now()->getTimestamp() > (int) ($note['until'] ?? 0)) {
            return false;
        }
        $h = self::words($heard);
        $said = is_array($note['words'] ?? null) ? array_values($note['words']) : [];
        $n = count($h);
        if ($n === 0 || $n > count($said)) {
            return false;
        }
        for ($i = 0; $i + $n <= count($said); $i++) {
            if (array_slice($said, $i, $n) === $h) {
                return true;
            }
        }

        return false;
    }

    /** The seconds an answer of this many words takes to say, plus the quiet after it. From the settings, 0 to 30 extra. */
    public static function seconds(int $words): int
    {
        return (int) ceil($words / 2) + max(0, min(30, (int) config('assistant.voice.own_speech_margin_s', 4)));
    }

    /** How many words a text has, in any language. It gives the time the text takes to say. */
    public static function count(string $text): int
    {
        return count(self::words($text));
    }

    /**
     * @return list<string> the words in lower case, letters and digits only. In a script that writes
     *                      no space between words each letter is one, so a word is found inside a sentence.
     */
    private static function words(string $text): array
    {
        $letter = '['.\App\Services\Flows\Spoken\SpokenLexicon::NO_SPACE.']\p{M}*';
        preg_match_all('/'.$letter.'|(?:(?!'.$letter.')[\p{L}\p{M}\p{N}])+/u', \App\Services\Flows\Spoken\SpokenLexicon::plain($text), $m);

        return $m[0];
    }

    private static function key(string $userId): string
    {
        return 'vlp:own-speech:'.$userId;
    }
}
