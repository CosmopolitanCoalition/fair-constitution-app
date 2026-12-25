<?php

namespace App\Services\Flows\Spoken;

/**
 * The letters of spoken words in every script. No word of a language stands here: only what a script does.
 *
 *   letters()   one written form for one letter: composed letters, 0-9 for the digits of every script,
 *               no invisible sign, no vowel sign that speech to text writes only at times.
 *   spelling()  a pattern that takes the letters speech to text mixes ("أ" and "ا", "फ़" and "फ", "ё" and "е").
 *   fold()      the same for two texts that are compared and not matched by a pattern (a row of a table).
 *   tight()     no space beside a letter of a script that writes no space between two words.
 *   cuts()      the places a sentence may be cut in two, for a script with spaces and for one without.
 *   holds()     whole words inside other words.
 *
 * The room voice loop holds the same rule of letters() (voice-assistant/statecraft_voice/script.py), and
 * the page (resources/js/lib/pageVoice.js, plainWords).
 */
final class SpokenScript
{
    /** The zero of every decimal digit that speech to text or a keyboard writes for the languages of the box. */
    private const ZEROS = [0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0DE6,
        0x0E50, 0x0ED0, 0x0F20, 0x1040, 0x1090, 0x17E0, 0x1810, 0xA9D0, 0xFF10];

    /** Letters that speech to text writes one for the other. The first of a group is its fold(). */
    private const SAME = ['اأإآٱ', 'يىیې', 'كکڪ', 'هةہۃ', 'وؤ', 'её', 'ंँ'];

    /** Consonants of Devanagari that carry the dot below. The dot is written or left out. */
    private const DOTTED = ['क', 'ख', 'ग', 'ज', 'ड', 'ढ', 'फ', 'य'];

    private const DOT = "\u{093C}";

    /** Two vowels of Vietnamese that carry one tone sign. It is written on the first or on the second ("xóa", "xoá"). The first is the fold(). "oè", "oé" and "õe" are left out: they are letters of other languages ("cioè", "opções"). */
    private const TONED = ['òa' => 'oà', 'óa' => 'oá', 'ỏa' => 'oả', 'õa' => 'oã', 'ọa' => 'oạ', 'ỏe' => 'oẻ', 'ọe' => 'oẹ',
        'ùy' => 'uỳ', 'úy' => 'uý', 'ủy' => 'uỷ', 'ũy' => 'uỹ', 'ụy' => 'uỵ'];

    /** @var array<string, string>|null */
    private static ?array $digits = null;

    /** @var array<string, string>|null */
    private static ?array $spelling = null;

    /** @var array<string, string>|null */
    private static ?array $fold = null;

    /** The digits of every script as 0 to 9. Every other sign is kept. */
    public static function digits(string $text): string
    {
        if (! preg_match('/[^\x00-\x7F]/', $text)) {
            return $text;
        }
        if (self::$digits === null) {
            self::$digits = [];
            foreach (self::ZEROS as $zero) {
                for ($n = 0; $n < 10; $n++) {
                    self::$digits[mb_chr($zero + $n, 'UTF-8')] = (string) $n;
                }
            }
        }

        return strtr($text, self::$digits);
    }

    /** The text with one written form for each letter and digit. Words of the Latin script in their usual form are not changed. */
    public static function letters(string $text): string
    {
        if (! preg_match('/[^\x{00}-\x{AC}\x{AE}-\x{02FF}\x{2010}-\x{2027}\x{2030}-\x{205F}\x{20A0}-\x{20CF}]/u', $text)) {
            return $text;
        }
        $t = \Normalizer::normalize($text, \Normalizer::FORM_C);
        $t = $t === false ? $text : $t;
        // Full width Latin letters and digits, half width katakana, and the joined forms of Arabic letters.
        $t = (string) preg_replace_callback('/[\x{FF01}-\x{FFEE}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFC}]+/u',
            fn (array $m) => \Normalizer::normalize($m[0], \Normalizer::FORM_KC) ?: $m[0], $t);
        // Between two Arabic letters the sign that joins nothing parts two words, as a space does. In every other script it is no letter.
        $t = (string) preg_replace('/(?<=\p{Arabic})\x{200C}(?=\p{Arabic})/u', ' ', $t);
        $t = (string) preg_replace('/[\x{AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\x{0640}\x{064B}-\x{0652}\x{0670}\x{0591}-\x{05BD}\x{05BF}\x{05C1}\x{05C2}\x{05C4}\x{05C5}\x{05C7}]/u', '', $t);

        return self::digits($t);
    }

    /** The text as it was typed, with composed letters: a list holds its words so. */
    public static function composed(string $text): string
    {
        return preg_match('/[^\x{00}-\x{02FF}]/u', $text) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
    }

    /**
     * A finished pattern that also takes the other spellings of its letters. It is called once for a
     * pattern: the groups it writes hold the same letters again.
     */
    public static function spelling(string $pattern): string
    {
        if (! preg_match('/[^\x00-\x7F]/', $pattern)) {
            return $pattern;
        }
        if (self::$spelling === null) {
            // "ı" is heard as "i" after a capital I, and "ß" as "ss".
            self::$spelling = ['ı' => '[ıi]', 'ß' => '(?:ß|ss)', self::DOT => ''];
            foreach (self::SAME as $group) {
                foreach (mb_str_split($group) as $letter) {
                    self::$spelling[$letter] = '['.$group.']';
                }
            }
            foreach (self::DOTTED as $letter) {
                self::$spelling[$letter] = self::$spelling[$letter.self::DOT] = $letter.self::DOT.'?';
            }
            foreach (self::TONED as $one => $other) {
                self::$spelling[$one] = self::$spelling[$other] = '(?:'.$one.'|'.$other.')';
            }
        }

        return strtr($pattern, self::$spelling);
    }

    /** True when the two letters are two vowels that carry one tone sign: they stay beside one another in a pattern. */
    public static function toned(string $two): bool
    {
        return isset(self::TONED[$two]) || in_array($two, self::TONED, true);
    }

    /** One text for every spelling of the same words, to look a word up. */
    public static function fold(string $text): string
    {
        if (! preg_match('/[^\x00-\x7F]/', $text)) {
            return $text;
        }
        if (self::$fold === null) {
            self::$fold = ['ı' => 'i', 'ß' => 'ss', self::DOT => ''] + array_flip(self::TONED);
            foreach (self::SAME as $group) {
                $all = mb_str_split($group);
                foreach ($all as $letter) {
                    self::$fold[$letter] = $all[0];
                }
            }
        }

        return self::tight(strtr($text, self::$fold));
    }

    /** True when the text holds a letter of a script that writes no space between two words. */
    public static function unspaced(string $text): bool
    {
        return preg_match('/['.SpokenLexicon::NO_SPACE.']/u', $text) === 1;
    }

    /** The words with no space beside a letter of such a script: "打开 tv" is "打开tv". */
    public static function tight(string $words): string
    {
        return self::unspaced($words) ? (string) preg_replace('/(?<=['.SpokenLexicon::NO_SPACE.']) +| +(?=['.SpokenLexicon::NO_SPACE.'])/u', '', $words) : $words;
    }

    /** Plain words as a pattern: beside a letter of such a script a space may stand or not. */
    public static function loose(string $words, string $space = ' ?'): string
    {
        if (! self::unspaced($words)) {
            return $words;
        }
        $all = '['.SpokenLexicon::NO_SPACE.']';
        $words = (string) preg_replace('/(?<='.$all.') +(?!\?)| +(?!\?)(?='.$all.')/u', $space, $words);

        // "打开tv" is heard as "打开 tv" too.
        return (string) preg_replace('/(?<='.$all.')(?!'.$all.')(?=[\p{L}\p{N}])|(?<=[\p{L}\p{N}])(?<!'.$all.')(?='.$all.')/u', $space, $words);
    }

    /**
     * The words cut in two at every place where a word may end, the longest first part first. A script
     * with spaces is cut at its spaces. A script with none is cut between any two of its letters.
     *
     * @return list<array{0: string, 1: string}> the first part is never empty, the second is empty once
     */
    public static function cuts(string $words): array
    {
        $words = trim($words);
        if ($words === '') {
            return [];
        }
        $all = '['.SpokenLexicon::NO_SPACE.']';
        $parts = preg_split('/ +'.(self::unspaced($words) ? '|(?<='.$all.')(?!\p{M}| )|(?<! )(?='.$all.')(?!\p{M})' : '').'/u', $words, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $out = [[$words, '']];
        for ($i = count($parts) - 1; $i > 0; $i--) {
            $at = $parts[$i][1];
            $out[] = [trim(substr($words, 0, $at)), substr($words, $at)];
        }

        return $out;
    }

    /** True when the words begin with $name as whole words. In a script with no spaces the next word follows at once. */
    public static function starts(string $words, string $name): bool
    {
        $name = trim($name);

        return $name !== '' && ($words === $name || str_starts_with($words, $name.' ') || (self::unspaced(mb_substr($name, -1)) && str_starts_with($words, $name)));
    }

    /**
     * True when every part of $said is a part of $name: a whole word, or in a script with no spaces the
     * run of letters. "太郎" is a part of "山田太郎".
     */
    public static function within(string $said, string $name): bool
    {
        $all = '(?:['.SpokenLexicon::NO_SPACE.']\p{M}*)';
        preg_match_all('/'.$all.'+|(?:(?!'.$all.')[^ ])+/u', $said, $m);
        foreach ($m[0] as $part) {
            if (! self::holds($name, $part)) {
                return false;
            }
        }

        return $m[0] !== [];
    }

    /** True when $name stands in $words as whole words. In a script with no spaces a word stands anywhere. */
    public static function holds(string $words, string $name): bool
    {
        $name = trim($name);

        return $name !== '' && preg_match(self::whole($name), $words) === 1;
    }

    /** The words without $name, where it stands as whole words. */
    public static function drop(string $words, string $name): string
    {
        $name = trim($name);

        return $name === '' ? $words : trim((string) preg_replace('/ {2,}/', ' ', (string) preg_replace(self::whole($name), ' ', $words)));
    }

    /** What stands after the first $name in the words, or null when it does not stand there as whole words. */
    public static function after(string $words, string $name): ?string
    {
        $name = trim($name);

        return $name !== '' && preg_match(self::whole($name), $words, $m, PREG_OFFSET_CAPTURE) === 1 ? trim(substr($words, $m[0][1] + strlen($m[0][0]))) : null;
    }

    private static function whole(string $name): string
    {
        return '/'.\App\Services\Assistant\Voice\CommandWords::BEFORE.self::loose(preg_quote($name, '/')).\App\Services\Assistant\Voice\CommandWords::AFTER.'/u';
    }

    /**
     * The words of a text, to compare two texts word by word. Words with spaces are taken as they stand.
     * A run of letters with no space gives each two letters that follow one another ("红色的" is "红色",
     * "色的"): one letter is too little to tell two names apart. $each adds each letter alone.
     *
     * @return list<string>
     */
    public static function pieces(string $words, bool $each = false): array
    {
        $out = [];
        $all = '(?:['.SpokenLexicon::NO_SPACE.']\p{M}*)';
        preg_match_all('/'.$all.'+|(?:(?!'.$all.')[^ ])+/u', $words, $m);
        foreach ($m[0] as $run) {
            if (! self::unspaced($run)) {
                $out[] = $run;

                continue;
            }
            preg_match_all('/'.$all.'/u', $run, $l);
            for ($i = 0; $i < count($l[0]) - 1; $i++) {
                $out[] = $l[0][$i].$l[0][$i + 1];
            }
            if ($each || count($l[0]) === 1) {
                array_push($out, ...$l[0]);
            }
        }

        return $out;
    }
}
