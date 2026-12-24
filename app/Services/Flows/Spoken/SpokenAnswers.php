<?php

namespace App\Services\Flows\Spoken;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\FlowClock;

/**
 * Lane F29-W1: reads a spoken answer as text. No state, no database, no model.
 *
 * The rule of every method: tolerant, and never a guess. An answer that fits one thing gives that
 * thing. An answer that fits nothing, or more than one thing, says so, and the runner asks again
 * in plain words. The control words, yes, no and the number words are the lists of the person's
 * language (SpokenLexicon). Option labels and names are matched in any language. The words of a
 * time of day, a day, a letter said alone and the small words around an option or a ranking are
 * lists of the person's language too (wave R: CommandWords, keys spoken_words_* of c_spoken). A
 * language with no list of its own reads the English list.
 */
final class SpokenAnswers
{
    /*
     * Lane F29-W4: the control words, yes, no and the number words are not written here. They are
     * the lists of the person's language in the catalogue (SpokenLexicon, keys spoken_words_* of
     * c_flow). A language with no list of its own reads the English list, and digits always count.
     */

    /*
     * Wave R: the other words of an answer are lists of the catalogue c_spoken (CommandWords), read
     * in the person's language:
     *   answer_letters       what speech to text writes for a letter said alone ("bee=b"), for names
     *                        that differ by a letter ("Sample candidate B")
     *   answer_small         words that carry no choice
     *   answer_order_small   words around the names of a spoken order that are not names
     *   answer_number_lead, answer_number_before, answer_number_after   the words around a number
     *   answer_last, answer_not, answer_and   "the last one", "not", and the words between two choices
     *   day_today, day_tomorrow   a day
     *   time_*               a time of day; time_numbers is the table of its number words, 0 to 59
     */

    /** The word lists of the language of this turn. */
    private static function lists(): CommandWords
    {
        return CommandWords::current();
    }

    /** The said words in lower case with no marks: letters of any language, digits and single spaces. */
    public static function norm(string $said): string
    {
        return SpokenLexicon::current()->trim(SpokenLexicon::plain($said));
    }

    /** The control word of the answer (next, back, repeat, stop, skip, help, screen, restart, why), or null. */
    public static function control(string $said): ?string
    {
        return SpokenLexicon::current()->control(self::norm($said));
    }

    /** True for a plain yes, false for a plain no, null for anything else. */
    public static function yesNo(string $said): ?bool
    {
        $t = self::norm($said);
        $lex = SpokenLexicon::current();
        if ($lex->is('yes', $t)) {
            return true;
        }

        return $lex->is('no', $t) ? false : null;
    }

    /**
     * Lane F29-W4: the yes that does an act. Only a word of the closed list act_yes counts ("yes",
     * "do it", "confirm"). "Okay", "next" or a stray sound written down as a word is never a yes to an act.
     */
    public static function actYes(string $said): bool
    {
        return SpokenLexicon::current()->is('act_yes', self::norm($said));
    }

    /** A whole number said as the whole answer ("two", "2", "the second", "number 2", "to"), or null. */
    public static function number(string $said): ?int
    {
        $t = self::norm($said);
        $w = self::lists();
        $t = trim((string) preg_replace('/^(?:'.$w->part('answer_number_lead').' )?(?:'.$w->part('answer_number_before').' )*/u', '', $t));
        // "The second one": a last "one" after another word is not the number.
        if (str_contains($t, ' ')) {
            $t = trim((string) preg_replace('/ '.$w->part('answer_number_after').'$/u', '', $t));
        }
        if (preg_match('/^\d{1,3}$/', $t)) {
            return (int) $t;
        }

        return SpokenLexicon::current()->number($t);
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
        if (self::lists()->is('answer_last', $t)) {
            return ['one', [$count - 1]];
        }
        $n = self::number($said);
        if ($n !== null) {
            return $n >= 1 && $n <= $count ? ['one', [$n - 1]] : ['none', []];
        }
        $norms = array_map(fn ($l) => self::norm((string) $l), $labels);
        $vals = array_map(fn ($v) => self::norm(str_replace(['-', '_'], ' ', (string) $v)), $values);
        // The whole label, or the value. Then "yeah" and "nope" read as the first word of the yes list or
        // the no list of the language, where an option is yes or no. A label that is the word itself wins.
        $lex = SpokenLexicon::current();
        $forms = [$t];
        foreach (['yes', 'no'] as $kind) {
            if ($lex->is($kind, $t) && $lex->canonical($kind) !== '' && $lex->canonical($kind) !== $t) {
                $forms[] = $lex->canonical($kind);
                break;
            }
        }
        foreach ($forms as $form) {
            $hit = array_keys(array_filter($norms, fn ($l) => $l === $form));
            if (count($hit) !== 1) {
                $hit = array_keys(array_filter($vals, fn ($v) => $v !== '' && $v === $form));
            }
            if (count($hit) === 1) {
                return ['one', array_values($hit)];
            }
        }
        $t = end($forms);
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
        $not = self::lists()->words('answer_not');
        if (array_intersect($not, explode(' ', $t)) !== [] && array_filter($sets, fn ($s) => array_intersect($not, $s) !== []) === []) {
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
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*(?:,|;|\b'.self::lists()->part('answer_and').'\b)\s*/iu', $said) ?: [])));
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
        $lists = self::lists();
        $orderWords = $lists->words('answer_order_small');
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
            if ($who === [] && ($letter = $lists->value('answer_letters', $w)) !== null && count($owners($letter)) === 1) {
                // A letter said alone is written as a word ("bee" for B).
                $who = $owners($letter);
            }
            if ($who === [] && ! in_array($w, $common, true) && ! in_array($w, $orderWords, true) && SpokenLexicon::current()->cardinal($w) === null && ! ctype_digit($w)) {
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
            $num = ctype_digit($w) ? (int) $w : SpokenLexicon::current()->cardinal($w);
            if ($num !== null) {
                if ($num >= 1 && $num <= $count) {
                    $take($num - 1);
                } else {
                    $unknown[] = $w;
                }

                continue;
            }
            if (in_array($w, $orderWords, true)) {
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

        return SpokenLexicon::current()->cardinal(self::norm($said));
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
        if (self::lists()->is('day_today', $t)) {
            return $now->toDateString();
        }
        if (self::lists()->is('day_tomorrow', $t)) {
            return $now->addDay()->toDateString();
        }
        if (preg_match('/^(\d{4}) (\d{2}) (\d{2})$/', $t, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $m[1].'-'.$m[2].'-'.$m[3];
        }

        return null;
    }

    /**
     * A time said for a time field, as HH:MM on a 24 hour clock, or null. "Seven thirty", "7:30 pm",
     * "nine in the morning", "half past seven", "quarter to eight", "twenty one fifteen", "noon".
     * A time with no am or pm is read on the 24 hour clock: "seven thirty" is 07:30. The runner says
     * the time back, so a wrong reading is heard and said again.
     */
    public static function time(string $said): ?string
    {
        $w = self::lists();
        $t = (string) preg_replace('/^'.$w->part('time_lead').' /u', '', self::hoursApart(self::norm($said)));
        if ($w->is('time_noon', $t)) {
            return '12:00';
        }
        if ($w->is('time_midnight', $t)) {
            return '00:00';
        }
        // "9am" and "730pm" are one word after norm.
        $one = fn (string $list) => array_values(array_filter($w->words($list), fn ($x) => ! str_contains($x, ' ')));
        foreach (['time_am', 'time_pm'] as $list) {
            if ($one($list) !== [] && preg_match('/^(\d{1,4})('.implode('|', array_map(fn ($x) => preg_quote($x, '/'), $one($list))).')$/u', $t, $m)) {
                $t = $m[1].' '.$m[2];
                break;
            }
        }
        $t = trim($t);
        $half = '';
        $night = false;
        if (preg_match('/^(.+?) '.$w->part('time_am').'$/u', $t, $m)) {
            [$half, $night, $t] = ['am', $w->is('time_pm', trim(mb_substr($t, mb_strlen($m[1])))), $m[1]];
        } elseif (preg_match('/^(.+?) '.$w->part('time_pm').'$/u', $t, $m)) {
            [$half, $t] = ['pm', $m[1]];
        }
        $half = self::atNight($t, $half, $night);
        $t = trim((string) preg_replace('/ '.$w->part('time_oclock').'$/u', '', $t));
        if (preg_match('/^(\d{1,2})(?: (\d{2}))?(?: 00)?$/', $t, $m)) {
            return FlowClock::of((int) $m[1], isset($m[2]) ? (int) $m[2] : 0, $half);
        }
        if (preg_match('/^(\d{1,2})(\d{2})$/', $t, $m)) {
            return FlowClock::of((int) $m[1], (int) $m[2], $half);
        }
        if (($said = self::besideHour($t)) !== null) {
            [$h, $min] = $said;

            return FlowClock::of($h === 0 && $half !== '' ? 12 : $h, $min, $half);
        }
        // Words: the hour, then the minutes. The longest hour that leaves good minutes ("twenty one fifteen" is 21:15).
        $words = explode(' ', $t);
        for ($k = min(4, count($words)); $k >= 1; $k--) {
            $h = self::clockNumber(array_slice($words, 0, $k));
            $rest = array_slice($words, $k);
            $min = $rest === [] ? 0 : self::clockNumber($rest, true);
            if ($h !== null && $min !== null && $h <= 23) {
                return FlowClock::of($h, $min, $half);
            }
        }

        return null;
    }

    /** The mark of an hour that stands on the digits comes off: "7h30" is "7 30", "19h" is "19". Its words are in the list time_oclock. */
    public static function hoursApart(string $t): string
    {
        $marks = array_filter(self::lists()->words('time_oclock'), fn ($x) => ! str_contains($x, ' '));

        return $marks === [] ? $t : trim((string) preg_replace('/(?<![^ ])(\d{1,2})(?:'.implode('|', array_map(fn ($x) => preg_quote($x, '/'), $marks)).')(\d{2})?(?![^ ])/u', '$1 $2', $t));
    }

    /**
     * The half of the day of an hour of the night. Words that stand in both lists, time_am and time_pm ("di notte"), are
     * the evening from six to eleven and the morning before that. $both: the words that were said stand in both lists.
     */
    public static function atNight(string $t, ?string $half, bool $both): ?string
    {
        if (! $both || $half !== 'am') {
            return $half;
        }
        $words = explode(' ', $t);
        $h = null;
        for ($k = min(4, count($words)); $k >= 1 && $h === null; $k--) {
            $h = self::clockNumber(array_slice($words, 0, $k));
        }

        return $h !== null && $h >= 6 && $h < 12 ? 'pm' : 'am';
    }

    /**
     * The hour and the minutes of a time said beside a whole hour, or null: "half past seven", "quarter to eight",
     * "ten past nine", "twenty minutes to six", "siete y media", "ocho menos cuarto". Each language puts the hour and
     * the minutes in its own order, in the lists time_after_hour and time_before_hour. TimerWords reads it for an alarm.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function besideHour(string $t): ?array
    {
        $w = self::lists();
        // "Vinte e uma" is the hour 21, not 20 hours and one minute.
        if ($w->number('time_numbers', $t) !== null) {
            return null;
        }
        // An hour of the table is read whole first: "vinte e uma e trinta" is 21:30.
        $hour = ['hour' => ['time_numbers', '\d{1,2}']];
        foreach (['time_after_hour' => true, 'time_before_hour' => false] as $list => $after) {
            foreach ([...$w->matches($list, $t, $hour), ...$w->matches($list, $t)] as $m) {
                $isHalf = $w->is('time_half', $m['minutes']);
                $min = match (true) {
                    $isHalf => 30,
                    $w->is('time_quarter', $m['minutes']) => 15,
                    default => self::clockNumber(explode(' ', $m['minutes'])),
                };
                $h = self::clockNumber(explode(' ', $m['hour']));
                if ($min === null || $h === null || $h > 23 || $min < 1 || $min > 59 || ($isHalf && ! $after)) {
                    continue;
                }

                return $after ? [$h, $min] : [$h === 0 ? 23 : $h - 1, 60 - $min];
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
        $lists = self::lists();
        if ($minutes && count($words) === 2 && $lists->is('time_oh', $words[0])) {
            $n = self::clockNumber([$words[1]]);

            return $n !== null && $n <= 9 ? $n : null;
        }
        // A number of several words that stands in the list as a whole: "treinta y cinco".
        if (count($words) > 1 && ($n = $lists->number('time_numbers', implode(' ', $words))) !== null) {
            return $n;
        }
        if (count($words) === 1) {
            $w = $words[0];
            if (preg_match('/^\d{1,2}$/', $w)) {
                return (int) $w <= 59 ? (int) $w : null;
            }

            return $lists->number('time_numbers', $w);
        }
        if (count($words) === 2 && in_array($tens = $lists->number('time_numbers', $words[0]), [20, 30, 40, 50], true)) {
            $unit = $lists->number('time_numbers', $words[1]) ?? (preg_match('/^\d$/', $words[1]) ? (int) $words[1] : null);

            return $unit !== null && $unit >= 1 && $unit <= 9 ? $tens + $unit : null;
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
        $small = $dropSmall ? self::lists()->words('answer_small') : [];
        foreach (explode(' ', $norm) as $w) {
            if ($w === '' || ($dropSmall && in_array($w, $small, true))) {
                continue;
            }
            $out[] = mb_strlen($w) > 3 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') ? mb_substr($w, 0, -1) : $w;
        }

        return array_values(array_unique($out));
    }
}
