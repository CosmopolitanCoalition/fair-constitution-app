<?php

namespace App\Services\Assistant\Modes;

use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenScript;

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
    private const SPOKEN_MARKS = ['paragraph' => "\n\n", 'line' => "\n", 'question' => '?', 'exclamation' => '!', 'stop' => '.', 'comma' => ','];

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
            [$text, $ended] = self::splitEnd($message, ModeBook::endWords($mode));
            $typed = self::marks($text);
            if ($typed !== '') {
                $this->modes->type($display, $typed);
            }
            if (! $ended) {
                return ['reply' => self::reply('dictation', '', $mode, true), 'message' => $message, 'mode' => $mode, 'dictated' => true];
            }
            $back = $this->modes->endDictation($display, $userId);

            // The words before the end words are dictated text: the turn is not kept in the conversation.
            return ['reply' => self::reply('command', __('Dictation ended. :name mode.', ['name' => $back['name']]), $back), 'message' => $message, 'mode' => $back, 'dictated' => true];
        }

        $t = self::norm($message);
        if (\App\Services\Assistant\Voice\CommandWords::current()->is('mode_leave', $t)) {
            $default = (string) $mode['default'];
            $this->modes->change($display, $userId, $default, 'voice');
            $now = $this->modes->current($display, $userId);

            return ['reply' => self::reply('command', __(':name mode.', ['name' => $now['name']]), $now), 'message' => $message, 'mode' => $now];
        }
        // A mode name is one to three words. A longer sentence that ends in "mode" is a question for the assistant.
        // Lane voice-join: the words are read and the mode is changed by DisplayActs, the same code the mode tool of the
        // typed and the model path runs. A name no mode has ("turn on dark mode", "airplane mode") is not a mode
        // request: the words go on to the other commands and to the assistant.
        $name = \App\Services\Display\DisplayActs::modeName($t);
        $found = $name !== null ? app(ModeBook::class)->named($userId, $name) : null;
        if ($found !== null) {
            $done = app(\App\Services\Display\DisplayActs::class)->changeMode($userId, $display, $found, 'voice', $mode);

            return ['reply' => self::reply('command', $done['said'], $done['mode'], $done['refused'] === null && $done['mode']['dictation']), 'message' => $message, 'mode' => $done['mode']];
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
            // The letters are counted, not the bytes. In a script where a letter is a syllable or a word, one other letter is another word.
            $close = mb_strlen($np) >= 6 && ! SpokenScript::unspaced($np) && substr_count($np, ' ') === substr_count($said, ' ')
                && levenshtein(...self::oneByte($said, $np)) <= max(1, intdiv(mb_strlen($np), 8));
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

    /** @return array{0: string, 1: string} the two texts with one byte for each letter, so that a distance counts letters */
    private static function oneByte(string $a, string $b): array
    {
        if (! preg_match('/[^\x00-\x7F]/', $a.$b)) {
            return [$a, $b];
        }
        $map = array_flip(array_values(array_unique(mb_str_split($a.$b))));
        $of = fn (string $s): string => implode('', array_map(fn ($l) => chr($map[$l] % 256), mb_str_split($s)));

        return [$of($a), $of($b)];
    }

    /**
     * The dictated words without the words that end the dictation, and whether they were said.
     *
     * @param  list<string>  $endWords
     * @return array{0: string, 1: bool}
     */
    public static function splitEnd(string $message, array $endWords): array
    {
        $text = SpokenScript::composed(trim($message));
        foreach ($endWords as $end) {
            $parts = array_filter(explode(' ', self::norm((string) $end)), fn ($w) => $w !== '');
            if ($parts === []) {
                continue;
            }
            $mark = '[\s,.;:!?،؛؟۔।॥。、，；：！？…]';
            $free = '(?<=['.SpokenLexicon::NO_SPACE.'])|(?=['.SpokenLexicon::NO_SPACE.'])';
            $pattern = '/(?:^|'.$mark.'+|'.$free.')'.SpokenScript::spelling(implode('(?:'.$mark.'+|'.$free.')', array_map(fn ($w) => preg_quote($w, '/'), $parts))).$mark.'*$/iu';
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
        // The words of a mark are the list mark_words of the person's language.
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        foreach (self::SPOKEN_MARKS as $code => $mark) {
            foreach ($lex->wordsFor('mark_words', $code) as $said) {
                $text = (string) preg_replace('/[\s,،，、]*'.\App\Services\Assistant\Voice\CommandWords::BEFORE.SpokenScript::spelling(str_replace(' ', \App\Services\Assistant\Voice\CommandWords::TYPED_GAP, SpokenScript::loose((string) $said, '\s*'))).\App\Services\Assistant\Voice\CommandWords::AFTER.'[\s,.،，、。۔।]*/iu', trim($mark) === '' ? $mark : $mark.' ', $text);
            }
        }

        return trim((string) preg_replace('/[ \t]+/', ' ', $text));
    }

    /** Lower case letters and digits with single spaces. */
    public static function norm(string $s): string
    {
        return \App\Services\Assistant\Voice\CommandWords::norm($s);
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
