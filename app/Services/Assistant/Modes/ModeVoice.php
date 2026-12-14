<?php

namespace App\Services\Assistant\Modes;

/**
 * W-0733 - the spoken side of assistant modes, for one turn of the room voice loop.
 *
 *  - "network mode", "switch to studio mode", "mode comms": the display of the voice key changes
 *    to that mode. A name no mode has is refused in one plain sentence that names the modes.
 *  - "leave this mode": the display goes back to its default mode.
 *  - In a dictation mode every word is text for the focused field of the display. Only the words
 *    that end the dictation act. "Lights off" is typed, not run.
 *  - In every other mode the words are compared with the mode's primed words first: a phrase
 *    heard nearly right ("server statis") or split ("net work") is read as the primed phrase.
 */
class ModeVoice
{
    /** Spoken punctuation in a dictation, and what is typed for it. */
    private const SPOKEN_MARKS = [
        'new paragraph' => "\n\n", 'new line' => "\n", 'question mark' => '?', 'exclamation mark' => '!',
        'full stop' => '.', 'period' => '.', 'comma' => ',',
    ];

    public function __construct(private readonly DisplayModes $modes) {}

    /**
     * One spoken turn. "reply" is the answer when this turn was a mode turn, else null; then
     * "message" is the words for the rest of the assistant, read against the primed words.
     *
     * @return array{reply: ?array<string, mixed>, message: string, mode: array<string, mixed>, dictated?: bool}
     */
    public function turn(string $userId, string $apiKeyId, string $message): array
    {
        $display = DisplayModes::forVoiceKey($userId, $apiKeyId);
        $mode = $this->modes->current($display, $userId);
        // A spoken turn is a use of the display: the idle time starts again.
        $this->modes->touch($display);

        if ($mode['dictation']) {
            [$text, $ended] = self::splitEnd($message, $mode['end_words']);
            $typed = self::marks($text);
            if ($typed !== '') {
                $this->modes->type($display, $typed);
            }
            if (! $ended) {
                return ['reply' => self::reply('dictation', '', $mode, true), 'message' => $message, 'mode' => $mode, 'dictated' => true];
            }
            $back = $this->modes->endDictation($display, $userId);

            // The words before the end words are dictated text: the turn is not kept in the conversation.
            return ['reply' => self::reply('command', 'Dictation ended. '.$back['name'].' mode.', $back), 'message' => $message, 'mode' => $back, 'dictated' => true];
        }

        $t = self::norm($message);
        if (preg_match('/^(?:(?:please )?(?:leave|exit|quit|end) (?:this|the) mode|back to (?:the )?default mode|default mode)$/', $t)) {
            $default = (string) $mode['default'];
            $this->modes->change($display, $userId, $default, 'voice');
            $now = $this->modes->current($display, $userId);

            return ['reply' => self::reply('command', $now['name'].' mode.', $now), 'message' => $message, 'mode' => $now];
        }
        $name = null;
        // A mode name is one to three words. A longer sentence that ends in "mode" is a question for the assistant.
        if (preg_match('/^(?:(?:switch|go|change|turn) (?:on |over )?(?:to |into )?|enter |start |use |open )?(?:the )?([a-z0-9]+(?: [a-z0-9]+){0,2}?) mode$/', $t, $m)) {
            $name = $m[1];
        } elseif (preg_match('/^mode ([a-z0-9]+(?: [a-z0-9]+){0,2})$/', $t, $m)) {
            $name = $m[1];
        }
        if ($name !== null) {
            $book = app(ModeBook::class);
            $found = $book->named($userId, $name);
            if ($found === null) {
                return ['reply' => self::reply('command', DisplayModes::unknown($name, $book->forPerson($userId)), $mode), 'message' => $message, 'mode' => $mode];
            }
            $refused = $this->modes->change($display, $userId, $found['key'], 'voice');
            if ($refused !== null) {
                return ['reply' => self::reply('command', $refused, $mode), 'message' => $message, 'mode' => $mode];
            }
            $now = $this->modes->current($display, $userId);
            $say = $now['dictation'] ? 'Dictation mode. Say '.($now['end_words'][0] ?? 'end dictation').' when you are done.' : $now['name'].' mode.';

            return ['reply' => self::reply('command', $say, $now, $now['dictation']), 'message' => $message, 'mode' => $now];
        }

        return ['reply' => null, 'message' => self::snap($message, $mode['primed']), 'mode' => $mode];
    }

    /**
     * The words read against the primed phrases of the mode. A whole request that is a primed
     * phrase said nearly right becomes that phrase. Two heard words that join into a primed word
     * are joined. Anything else is left exactly as heard.
     *
     * @param  list<string>  $primed
     */
    public static function snap(string $message, array $primed): string
    {
        $said = self::norm($message);
        if ($said === '' || $primed === [] || strlen($said) > 120) {
            return $message;
        }
        foreach ($primed as $p) {
            $np = self::norm((string) $p);
            if ($np === '' || $np === $said) {
                continue;
            }
            $close = strlen($np) >= 6 && substr_count($np, ' ') === substr_count($said, ' ')
                && levenshtein($said, $np) <= max(1, intdiv(strlen($np), 8));
            if (str_replace(' ', '', $said) === str_replace(' ', '', $np) || $close) {
                return (string) $p;
            }
        }
        $single = [];
        foreach ($primed as $p) {
            $np = self::norm((string) $p);
            if ($np !== '' && ! str_contains($np, ' ')) {
                $single[$np] = true;
            }
        }
        $words = explode(' ', $said);
        $out = [];
        $joined = false;
        for ($i = 0; $i < count($words); $i++) {
            if (isset($words[$i + 1]) && isset($single[$words[$i].$words[$i + 1]])) {
                $out[] = $words[$i].$words[$i + 1];
                $i++;
                $joined = true;
            } else {
                $out[] = $words[$i];
            }
        }

        return $joined ? implode(' ', $out) : $message;
    }

    /**
     * The dictated words without the words that end the dictation, and whether they were said.
     *
     * @param  list<string>  $endWords
     * @return array{0: string, 1: bool}
     */
    public static function splitEnd(string $message, array $endWords): array
    {
        $text = trim($message);
        foreach ($endWords as $end) {
            $parts = array_filter(explode(' ', self::norm((string) $end)), fn ($w) => $w !== '');
            if ($parts === []) {
                continue;
            }
            $pattern = '/(?:^|[\s,.;:!?]+)'.implode('[\s,.;:!?]+', array_map(fn ($w) => preg_quote($w, '/'), $parts)).'[\s,.;:!?]*$/iu';
            if (preg_match($pattern, $text)) {
                return [trim((string) preg_replace($pattern, '', $text)), true];
            }
        }

        return [$text, false];
    }

    /** Spoken punctuation becomes the mark: "new line" is a line break, "comma" is a comma. */
    public static function marks(string $text): string
    {
        $text = trim($text);
        foreach (self::SPOKEN_MARKS as $said => $mark) {
            $text = (string) preg_replace('/[\s,]*\b'.str_replace(' ', '\s+', $said).'\b[\s,.]*/iu', $mark === "\n" || $mark === "\n\n" ? $mark : $mark.' ', $text);
        }

        return trim((string) preg_replace('/[ \t]+/', ' ', $text));
    }

    /** Lower case letters and digits with single spaces. */
    public static function norm(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $s)))));
    }

    /**
     * The answer of a mode turn in the shape of the voice route, with the mode for the loop:
     * its primed words for the speech recognition and whether it keeps listening for dictation.
     *
     * @param  array<string, mixed>  $mode
     * @return array<string, mixed>
     */
    private static function reply(string $kind, string $speech, array $mode, bool $keepListening = false): array
    {
        return [
            'mode' => $kind, 'text' => $speech, 'speech' => $speech, 'follow' => $keepListening, 'approval_window' => 0,
            'assistant_mode' => self::forLoop($mode),
        ];
    }

    /**
     * What the voice loop needs to know about a mode.
     *
     * @param  array<string, mixed>  $mode
     * @return array<string, mixed>
     */
    public static function forLoop(array $mode): array
    {
        return ['key' => $mode['key'], 'name' => $mode['name'], 'primed' => $mode['primed'], 'dictation' => (bool) $mode['dictation'], 'end_words' => $mode['end_words']];
    }
}
