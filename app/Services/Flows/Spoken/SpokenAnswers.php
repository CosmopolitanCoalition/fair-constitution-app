<?php

namespace App\Services\Flows\Spoken;

use App\Services\Flows\FlowClock;

/**
 * Lane F29-W1: reads a spoken answer as text. No state, no database, no model.
 *
 * The rule of every method: tolerant, and never a guess. An answer that fits one thing gives that
 * thing. An answer that fits nothing, or more than one thing, says so, and the runner asks again
 * in plain words. The words are English: speech to text on a box writes English words for the
 * numbers and the control words. Option labels and names are matched in any language.
 */
final class SpokenAnswers
{
    /** The control words of a spoken run. */
    private const CONTROL = [
        'next' => '/^(next|next step|next one|go on|continue|carry on|move on|keep going|and then)$/',
        'back' => '/^(back|go back|previous|previous step|step back|one step back|the step before)$/',
        'repeat' => '/^(repeat|repeat that|repeat it|say it again|say that again|again|read it again|read that again|what was that|pardon|come again|one more time)$/',
        'stop' => '/^(stop|stop it|stop that|stop the guide|stop the practice|stop practice|quit|exit|leave|leave the guide|cancel|cancel that|end the guide|close the guide|i am done|im done|that is all|thats all|enough|never ?mind)$/',
        'skip' => '/^(skip|skip it|skip this|skip that|skip for now|skip this step|leave it out|leave it empty|nothing|pass)$/',
        'help' => '/^(help|help me|what can i say|what do i say|what are my options|what are the options)$/',
        'screen' => '/^(show me|show it|show it to me|on the screen|on a screen|open it on (the|my|a) (screen|tv|phone|tablet)|show it on (the|my|a) (screen|tv|phone|tablet)|put it on (the|my|a) (screen|tv|phone|tablet)|use the screen)$/',
        'restart' => '/^(start again|start over|from the start|from the beginning|restart|begin again)$/',
    ];

    private const YES = '/^(yes|yes please|yes i do|yes it is|yeah|yep|yup|sure|ok|okay|do it|yes do it|go ahead|confirm|i confirm|correct|that is correct|thats correct|right|that is right|thats right|keep it|cast it|save it)$/';

    private const NO = '/^(no|no thanks|no thank you|nope|nah|dont|do not|dont do it|do not do it|not now|wrong|that is wrong|thats wrong|not right|that is not right|change it)$/';

    private const NUMBERS = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18,
        'nineteen' => 19, 'twenty' => 20];

    private const ORDINALS = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8,
        'ninth' => 9, 'tenth' => 10, '1st' => 1, '2nd' => 2, '3rd' => 3, '4th' => 4, '5th' => 5, '6th' => 6, '7th' => 7, '8th' => 8, '9th' => 9, '10th' => 10];

    /** What speech to text writes for a number said alone. Read as a number only when it is the whole answer. */
    private const SOUNDS_LIKE = ['won' => 1, 'to' => 2, 'too' => 2, 'tu' => 2, 'for' => 4, 'fore' => 4, 'ate' => 8];

    /** What speech to text writes for a letter said alone, for names that differ by a letter ("Sample candidate B"). */
    private const LETTERS = ['ay' => 'a', 'eh' => 'a', 'bee' => 'b', 'be' => 'b', 'see' => 'c', 'sea' => 'c', 'cee' => 'c', 'dee' => 'd', 'ee' => 'e',
        'eff' => 'f', 'ef' => 'f', 'gee' => 'g'];

    /** Words that carry no choice. */
    private const SMALL = ['the', 'a', 'an', 'of', 'to', 'is', 'are', 'it', 'its', 'i', 'my', 'me', 'please', 'in', 'on', 'and', 'or', 'that', 'this',
        'with', 'be', 'option', 'number', 'choice', 'answer', 'choose', 'pick', 'want', 'take', 'say', 'would', 'like', 'will', 'go', 'one'];

    /** Words around the names of a spoken order that are not names. */
    private const ORDER_WORDS = ['i', 'rank', 'my', 'order', 'is', 'then', 'and', 'next', 'after', 'that', 'choice', 'number', 'put', 'vote', 'for', 'the',
        'last', 'finally', 'lastly', 'would', 'like', 'want', 'to', 'please', 'um', 'uh', 'at', 'top', 'comes', 'followed', 'by', 'in', 'place', 'pick', 'as',
        'first', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'eighth', 'ninth', 'tenth', 'only', 'just', 'with', 'start', 'be', 'will', 'it', 'on'];

    /** The said words in lower case with no marks: letters of any language, digits and single spaces. */
    public static function norm(string $said): string
    {
        $t = mb_strtolower(str_replace(['’', "'"], '', $said));
        $t = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
        $t = trim((string) preg_replace('/\s+/', ' ', $t));
        $t = (string) preg_replace('/^(please|ok|okay|um|uh|well|so) (?=\S)/', '', $t);

        return trim((string) preg_replace('/ (please|thanks|thank you)$/', '', $t));
    }

    /** The control word of the answer (next, back, repeat, stop, skip, help, screen, restart), or null. */
    public static function control(string $said): ?string
    {
        $t = self::norm($said);
        foreach (self::CONTROL as $name => $pattern) {
            if (preg_match($pattern, $t)) {
                return $name;
            }
        }

        return null;
    }

    /** True for a plain yes, false for a plain no, null for anything else. */
    public static function yesNo(string $said): ?bool
    {
        $t = self::norm($said);
        if (preg_match(self::YES, $t)) {
            return true;
        }

        return preg_match(self::NO, $t) ? false : null;
    }

    /** A whole number said as the whole answer ("two", "2", "the second", "number 2", "to"), or null. */
    public static function number(string $said): ?int
    {
        $t = self::norm($said);
        $t = trim((string) preg_replace('/^(i (choose|pick|want|take|say) )?((the|option|number|choice|answer) )*/', '', $t));
        // "The second one": a last "one" after another word is not the number.
        if (str_contains($t, ' ')) {
            $t = trim((string) preg_replace('/ (one|option|choice|answer)$/', '', $t));
        }
        if (preg_match('/^\d{1,3}$/', $t)) {
            return (int) $t;
        }

        return self::NUMBERS[$t] ?? self::ORDINALS[$t] ?? self::SOUNDS_LIKE[$t] ?? null;
    }

    /**
     * The option the answer names.
     *
     * In order: its number ("two", "the second one", "option 2"; "the last one"), its whole label,
     * the first words of its label, its value, then its words: every word of the answer that
     * carries meaning is in one label only, or the answer holds a word that only one label holds.
     * "Yeah" and "nope" read as yes and no where an option is yes or no.
     *
     * @param  list<string>  $labels  the option labels as they were said, in order
     * @param  list<string>  $values  the option values, in the same order (may be empty)
     * @return array{0: 'one'|'none'|'many', 1: list<int>} the indexes that fit
     */
    public static function option(string $said, array $labels, array $values = []): array
    {
        $t = self::norm($said);
        $count = count($labels);
        if ($t === '' || $count === 0) {
            return ['none', []];
        }
        if (preg_match('/^(the )?last( one| option| choice)?$/', $t)) {
            return ['one', [$count - 1]];
        }
        $n = self::number($said);
        if ($n !== null) {
            return $n >= 1 && $n <= $count ? ['one', [$n - 1]] : ['none', []];
        }
        $norms = array_map(fn ($l) => self::norm((string) $l), $labels);
        $vals = array_map(fn ($v) => self::norm(str_replace(['-', '_'], ' ', (string) $v)), $values);
        $t = strtr(' '.$t.' ', [' yeah ' => ' yes ', ' yep ' => ' yes ', ' yup ' => ' yes ', ' nope ' => ' no ', ' nah ' => ' no ']);
        $t = trim($t);
        // The whole label, or the value.
        $hit = array_keys(array_filter($norms, fn ($l) => $l === $t));
        if (count($hit) !== 1) {
            $hit = array_keys(array_filter($vals, fn ($v) => $v !== '' && $v === $t));
        }
        if (count($hit) === 1) {
            return ['one', array_values($hit)];
        }
        // The first words of the label. (A label with more words after it is not taken: "yes, but not today" is not a yes.)
        $hit = array_keys(array_filter($norms, fn ($l) => $l !== '' && str_starts_with($l.' ', $t.' ')));
        if (count($hit) === 1) {
            return ['one', array_values($hit)];
        }
        if (count($hit) > 1) {
            return ['many', array_values($hit)];
        }
        // The words. A "not" that no label holds turns the answer round: ask again.
        $words = self::words($t);
        $sets = array_map(fn ($l) => self::words($l, false), $norms);
        if (in_array('not', explode(' ', $t), true) && array_filter($sets, fn ($s) => in_array('not', $s, true)) === []) {
            return ['none', []];
        }
        if ($words === []) {
            return ['none', []];
        }
        $all = array_keys(array_filter($sets, fn ($s) => array_diff($words, $s) === []));
        if (count($all) === 1) {
            return ['one', array_values($all)];
        }
        if (count($all) > 1) {
            return ['many', array_values($all)];
        }
        // A word that only one label holds. Words of two different labels do not decide.
        $own = [];
        foreach ($words as $w) {
            $in = array_keys(array_filter($sets, fn ($s) => in_array($w, $s, true)));
            if (count($in) === 1) {
                $own[$in[0]] = true;
            }
        }
        if (count($own) === 1) {
            return ['one', array_keys($own)];
        }

        return count($own) > 1 ? ['many', array_keys($own)] : ['none', []];
    }

    /**
     * The options a many-choice answer names ("one and three", "today and tomorrow"). Every part
     * must fit one option; else the answer fits nothing.
     *
     * @return array{0: 'one'|'none'|'many', 1: list<int>}
     */
    public static function options(string $said, array $labels, array $values = []): array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*(?:,|;|\band\b|\bplus\b|\bthen\b)\s*/iu', $said) ?: [])));
        if (count($parts) < 2) {
            return self::option($said, $labels, $values);
        }
        $out = [];
        $fault = null;
        foreach ($parts as $p) {
            [$k, $h] = self::option($p, $labels, $values);
            if ($k === 'one') {
                $out[$h[0]] = true;
            } else {
                $fault ??= [$k, $h];
            }
        }
        if ($fault === null) {
            return ['one', array_keys($out)];
        }

        // No part is an option by itself: the words may be one label that holds "and". Else a part that fits nothing decides.
        return $out === [] ? self::option($said, $labels, $values) : $fault;
    }

    /**
     * The order of names in a spoken ranking ("Bram, then Zarah", "two then one", "B and A").
     *
     * Each word is read as: a whole name; a word only one name holds (a first name, a letter); a
     * word that sounds like such a word (one letter off, or the same sound); the number of a name
     * in the list as it was read out. Words that are no name ("then", "first", "my order is") are
     * left out. A word that fits no name, a word that fits two names and a name said twice are
     * answered as faults: the runner asks again. The order is read back and confirmed before it
     * is kept, so a near match is never kept unheard.
     *
     * @param  list<string>  $names  the names as they were read out, in order
     * @return array{order: list<int>, unknown: list<string>, two: list<string>, twice: list<int>}
     */
    public static function names(string $said, array $names): array
    {
        $tokens = array_values(array_filter(explode(' ', self::norm($said)), fn ($w) => $w !== ''));
        $sets = array_map(fn ($n) => array_values(array_filter(explode(' ', self::norm((string) $n)), fn ($w) => $w !== '')), $names);
        $count = count($names);
        // A word every name holds ("sample", "candidate") tells no name from another.
        $common = $count > 1 ? array_values(array_intersect(...$sets)) : [];
        $owners = function (string $w) use ($sets, $common): array {
            if (in_array($w, $common, true)) {
                return [];
            }

            return array_keys(array_filter($sets, fn ($s) => in_array($w, $s, true)));
        };
        $near = function (string $w) use ($sets, $common): array {
            if (mb_strlen($w) < 4 || is_numeric($w)) {
                return [];
            }
            $max = mb_strlen($w) >= 7 ? 2 : 1;
            $hit = [];
            foreach ($sets as $i => $s) {
                foreach ($s as $word) {
                    if (in_array($word, $common, true) || mb_strlen($word) < 4) {
                        continue;
                    }
                    $ascii = ! preg_match('/[^\x00-\x7F]/', $w.$word);
                    if (($ascii && levenshtein($w, $word) <= $max) || ($ascii && metaphone($w) !== '' && metaphone($w) === metaphone($word))) {
                        $hit[$i] = true;
                    }
                }
            }

            return array_keys($hit);
        };
        $order = $unknown = $two = $twice = [];
        $take = function (int $i) use (&$order, &$twice): void {
            if (in_array($i, $order, true)) {
                $twice[] = $i;
            } else {
                $order[] = $i;
            }
        };
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $w = $tokens[$i];
            // A whole name, the longest first.
            $whole = null;
            foreach ($sets as $k => $s) {
                $len = count($s);
                if ($len > 0 && array_slice($tokens, $i, $len) === $s && ($whole === null || $len > count($sets[$whole]))) {
                    $whole = $k;
                }
            }
            if ($whole !== null) {
                $take($whole);
                $i += count($sets[$whole]) - 1;

                continue;
            }
            $who = $owners($w);
            if ($who === [] && isset(self::LETTERS[$w]) && count($owners(self::LETTERS[$w])) === 1) {
                // A letter said alone is written as a word ("bee" for B).
                $who = $owners(self::LETTERS[$w]);
            }
            if ($who === [] && ! in_array($w, $common, true) && ! in_array($w, self::ORDER_WORDS, true) && ! isset(self::NUMBERS[$w]) && ! ctype_digit($w)) {
                $who = $near($w);
            }
            if (count($who) > 1 && $i + 1 < $n) {
                // Two names share the word: the next word may tell them apart.
                $both = array_values(array_intersect($who, $owners($tokens[$i + 1])));
                if (count($both) === 1) {
                    $who = $both;
                }
            }
            if (count($who) === 1) {
                $take($who[0]);
                // The other words of the same name that follow belong to it.
                while ($i + 1 < $n && in_array($tokens[$i + 1], $sets[$who[0]], true) && ! in_array($tokens[$i + 1], $common, true)) {
                    $i++;
                }

                continue;
            }
            if (count($who) > 1) {
                $two[] = $w;

                continue;
            }
            if (in_array($w, $common, true)) {
                continue;
            }
            $num = ctype_digit($w) ? (int) $w : (self::NUMBERS[$w] ?? null);
            if ($num !== null) {
                if ($num >= 1 && $num <= $count) {
                    $take($num - 1);
                } else {
                    $unknown[] = $w;
                }

                continue;
            }
            if (in_array($w, self::ORDER_WORDS, true)) {
                continue;
            }
            $unknown[] = $w;
        }

        return ['order' => $order, 'unknown' => array_values(array_unique($unknown)), 'two' => array_values(array_unique($two)), 'twice' => array_values(array_unique($twice))];
    }

    /** A number said for a number field ("12", "twelve", "3.5"), or null. */
    public static function amount(string $said): int|float|null
    {
        $t = trim(str_replace(',', '.', mb_strtolower(trim($said))), " .\t\n");
        if (is_numeric($t)) {
            return $t + 0;
        }

        return self::NUMBERS[self::norm($said)] ?? null;
    }

    /** A day said for a date field ("today", "tomorrow", "2027-01-31"), as YYYY-MM-DD in the person's time zone, or null. */
    public static function day(string $said, string $tz = 'UTC'): ?string
    {
        $t = self::norm($said);
        try {
            $now = now($tz);
        } catch (\Throwable) {
            $now = now();
        }
        if ($t === 'today') {
            return $now->toDateString();
        }
        if ($t === 'tomorrow') {
            return $now->addDay()->toDateString();
        }
        if (preg_match('/^(\d{4}) (\d{2}) (\d{2})$/', $t, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $m[1].'-'.$m[2].'-'.$m[3];
        }

        return null;
    }

    /** Number words of a time of day, 0 to 59. */
    private const CLOCK = ['zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
        'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
        'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fourty' => 40, 'fifty' => 50];

    /**
     * A time said for a time field, as HH:MM on a 24 hour clock, or null. "Seven thirty", "7:30 pm",
     * "nine in the morning", "half past seven", "quarter to eight", "twenty one fifteen", "noon".
     * A time with no am or pm is read on the 24 hour clock: "seven thirty" is 07:30. The runner says
     * the time back, so a wrong reading is heard and said again.
     */
    public static function time(string $said): ?string
    {
        $t = (string) preg_replace('/^(at|its|it is|about|around|say|make it) /', '', self::norm($said));
        if (in_array($t, ['noon', 'midday', 'twelve noon', '12 noon'], true)) {
            return '12:00';
        }
        if ($t === 'midnight') {
            return '00:00';
        }
        // "9am" and "730pm" are one word after norm.
        $t = trim((string) preg_replace('/^(\d{1,4})(am|pm)$/', '$1 $2', $t));
        $half = '';
        if (preg_match('/^(.+?) (am|a m|in the morning|this morning)$/', $t, $m)) {
            [$half, $t] = ['am', $m[1]];
        } elseif (preg_match('/^(.+?) (pm|p m|in the afternoon|this afternoon|in the evening|this evening|at night|tonight)$/', $t, $m)) {
            [$half, $t] = ['pm', $m[1]];
        }
        $t = trim((string) preg_replace('/ (o ?clock|oclock|hours|sharp)$/', '', $t));
        if (preg_match('/^(\d{1,2})(?: (\d{2}))?(?: 00)?$/', $t, $m)) {
            return FlowClock::of((int) $m[1], isset($m[2]) ? (int) $m[2] : 0, $half);
        }
        if (preg_match('/^(\d{1,2})(\d{2})$/', $t, $m)) {
            return FlowClock::of((int) $m[1], (int) $m[2], $half);
        }
        // "half past seven", "quarter to eight", "ten past nine", "twenty minutes to six".
        if (preg_match('/^(.+?)(?: minutes?)? (past|after|to|before|till) (.+)$/', $t, $m)) {
            $min = match ($m[1]) {
                'half' => 30, 'quarter', 'a quarter' => 15,
                default => self::clockNumber(explode(' ', $m[1])),
            };
            $h = self::clockNumber(explode(' ', $m[3]));
            if ($min === null || $h === null || $min < 1 || $min > 59 || ($m[1] === 'half' && in_array($m[2], ['to', 'before', 'till'], true))) {
                return null;
            }
            if (in_array($m[2], ['past', 'after'], true)) {
                return FlowClock::of($h, $min, $half);
            }
            $h = $h - 1;
            if ($h === 0 && $half !== '') {
                $h = 12;
            } elseif ($h < 0) {
                $h = 23;
            }

            return FlowClock::of($h, 60 - $min, $half);
        }
        // Words: the hour, then the minutes. The longest hour that leaves good minutes ("twenty one fifteen" is 21:15).
        $words = explode(' ', $t);
        for ($k = min(2, count($words)); $k >= 1; $k--) {
            $h = self::clockNumber(array_slice($words, 0, $k));
            $rest = array_slice($words, $k);
            $min = $rest === [] ? 0 : self::clockNumber($rest, true);
            if ($h !== null && $min !== null && $h <= 23) {
                return FlowClock::of($h, $min, $half);
            }
        }

        return null;
    }

    /**
     * A number of 0 to 59 said as words or digits ("seven", "twenty five", "45"), or null. Minutes may
     * start with "oh" ("seven oh five").
     *
     * @param  list<string>  $words
     */
    private static function clockNumber(array $words, bool $minutes = false): ?int
    {
        if ($minutes && count($words) === 2 && in_array($words[0], ['oh', 'o', 'zero'], true)) {
            $n = self::clockNumber([$words[1]]);

            return $n !== null && $n <= 9 ? $n : null;
        }
        if (count($words) === 1) {
            $w = $words[0];
            if (preg_match('/^\d{1,2}$/', $w)) {
                return (int) $w <= 59 ? (int) $w : null;
            }

            return self::CLOCK[$w] ?? null;
        }
        if (count($words) === 2 && in_array(self::CLOCK[$words[0]] ?? null, [20, 30, 40, 50], true)) {
            $unit = self::CLOCK[$words[1]] ?? (preg_match('/^\d$/', $words[1]) ? (int) $words[1] : null);

            return $unit !== null && $unit >= 1 && $unit <= 9 ? self::CLOCK[$words[0]] + $unit : null;
        }

        return null;
    }

    /**
     * The words of a text that carry meaning, each once. A plural reads as its singular.
     *
     * @return list<string>
     */
    private static function words(string $norm, bool $dropSmall = true): array
    {
        $out = [];
        foreach (explode(' ', $norm) as $w) {
            if ($w === '' || ($dropSmall && in_array($w, self::SMALL, true))) {
                continue;
            }
            $out[] = mb_strlen($w) > 3 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') ? mb_substr($w, 0, -1) : $w;
        }

        return array_values(array_unique($out));
    }
}
