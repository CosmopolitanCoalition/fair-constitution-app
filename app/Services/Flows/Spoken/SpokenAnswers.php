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
     *   time_beside          a table: words with {hour}, and the minutes they add to that hour ("half past {hour}=30",
     *                        German "halb {hour}=-30"); a row with no {hour} is a whole time in minutes ("half past one=90")
     *   clock_hours          a table of the hours alone, for a language that says them in another form than a number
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
        $lex = SpokenLexicon::current();
        $known = function (string $x) use ($lex, $w): ?int {
            // "Twenty one" is a number of its own, not "twenty" and the small word "one".
            $n = preg_match('/^\d{1,3}$/', $x) ? (int) $x : ($lex->number($x) ?? $w->number('command_numbers', $x));

            return $n === 0 && $x !== '0' ? null : $n;
        };
        // In a script with no spaces a small word may be a part of the number word: the whole word is read first.
        if (SpokenScript::unspaced($t) && ($n = $known($t)) !== null) {
            return $n;
        }
        $t = $w->withoutLead('answer_number_before', $w->withoutLead('answer_number_lead', $t), true);
        if (($n = $known($t)) !== null) {
            return $n;
        }

        // "The second one": a last "one" after another word is not the number.
        return $known($w->withoutTail('answer_number_after', $t));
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
        $hit = array_keys(array_filter($norms, fn ($l) => $l !== '' && str_starts_with($l.' ', $t.(SpokenScript::unspaced($t) ? '' : ' '))));
        if (count($hit) === 1) {
            return ['one', array_values($hit)];
        }
        if (count($hit) > 1) {
            return ['many', array_values($hit)];
        }
        // The words. A "not" that no label holds turns the answer round: ask again.
        $words = self::words($t);
        $sets = array_map(fn ($l) => self::words($l, false), $norms);
        if (self::lists()->holds('answer_not', $t) && array_filter($norms, fn ($l) => self::lists()->holds('answer_not', $l)) === []) {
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
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*(?:[,;،؛、，；]|'.CommandWords::BEFORE.self::lists()->part('answer_and').CommandWords::AFTER.')\s*/iu', $said) ?: [])));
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
        $tokens = array_values(array_filter(explode(' ', self::parted(self::norm($said), $names)), fn ($w) => $w !== ''));
        $sets = array_map(fn ($n) => array_values(array_filter(explode(' ', self::norm((string) $n)), fn ($w) => $w !== '')), $names);
        $count = count($names);
        // A word every name holds ("sample", "candidate") tells no name from another.
        $common = $count > 1 ? array_values(array_intersect(...$sets)) : [];
        $owners = function (string $w) use ($sets, $common): array {
            if (in_array($w, $common, true)) {
                return [];
            }

            $hit = array_keys(array_filter($sets, fn ($s) => in_array($w, $s, true)));
            // "山田" is a part of "山田太郎": with no space between the parts of a name two letters of it name the person.
            return $hit !== [] || ! SpokenScript::unspaced($w) || mb_strlen($w) < 2 ? $hit
                : array_keys(array_filter($sets, fn ($s) => array_filter($s, fn ($x) => str_contains($x, $w)) !== []));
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

    /**
     * Words of a script with no spaces, parted at the names, the small words of an order and the numbers
     * that stand in them: "先安娜然后李明" is "先 安娜 然后 李明". Words of every other script are not changed.
     *
     * @param  list<string>  $names
     */
    private static function parted(string $norm, array $names): string
    {
        if (! SpokenScript::unspaced($norm)) {
            return $norm;
        }
        $known = [];
        foreach ($names as $name) {
            $whole = self::norm((string) $name);
            $known[SpokenScript::tight($whole)] = $whole;
            foreach (explode(' ', $whole) as $one) {
                $known[$one] ??= $one;
            }
        }
        foreach ([...self::lists()->words('answer_order_small'), ...SpokenLexicon::current()->numberWords()] as $one) {
            $known[$one] ??= $one;
        }
        unset($known['']);
        $words = array_map('strval', array_keys($known));
        usort($words, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/'.implode('|', array_map(fn ($w) => preg_quote($w, '/'), array_filter($words, [SpokenScript::class, 'unspaced']))).'|\d+/u';

        return trim((string) preg_replace('/ +/', ' ', (string) preg_replace_callback($pattern, fn (array $m) => ' '.($known[$m[0]] ?? $m[0]).' ', $norm)));
    }

    /** A number said for a number field ("12", "twelve", "3.5"), or null. */
    public static function amount(string $said): int|float|null
    {
        // The Arabic marks of a number: "٣٫٥" is 3.5 and "١٬٥٠٠" is 1500.
        $t = trim(str_replace([',', '٫', '٬'], ['.', '.', ''], mb_strtolower(trim(SpokenScript::letters($said)))), " .\t\n");
        if (is_numeric($t)) {
            return $t + 0;
        }

        $t = self::norm($said);

        // A number above the counting words of the guides ("fünfunddreißig") is a row of the numbers of a command, or its tens and ones.
        return SpokenLexicon::current()->cardinal($t) ?? self::lists()->number('command_numbers', $t);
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
        $norm = self::norm($said);

        // A small word may touch the digits: "7시 30분", "7টায়", "7de". It is read whole first.
        return self::clockOf($norm) ?? (($apart = self::digitsApart($norm)) === $norm ? null : self::clockOf($apart));
    }

    /** The digits with a space between them and a letter that touches them. A letter of a script with no spaces needs none. */
    public static function digitsApart(string $t): string
    {
        $letter = '(?!['.SpokenLexicon::NO_SPACE.'])[\p{L}\p{M}]';

        return (string) preg_replace('/(?<=\d)(?='.$letter.')|(?<=[\p{L}\p{M}])(?<!['.SpokenLexicon::NO_SPACE.'])(?=\d)/u', ' ', $t);
    }

    private static function clockOf(string $norm): ?string
    {
        $w = self::lists();
        $t = $w->withoutLead('time_lead', self::hoursApart($norm));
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
        // The half of the day stands after the time, or before it ("下午三点半", "सुबह सात बजे", "am abend um acht").
        foreach (['time_am' => 'am', 'time_pm' => 'pm'] as $list => $which) {
            $rest = $w->withoutTail($list, $t);
            $rest = $rest !== $t ? $rest : $w->withoutLead($list, $t);
            if ($rest !== $t) {
                $night = $which === 'am' && ($w->withoutTail('time_pm', $t) !== $t || $w->withoutLead('time_pm', $t) !== $t);
                [$half, $t] = [$which, $w->withoutLead('time_lead', $rest)];
                break;
            }
        }
        $half = self::atNight($t, $half, $night);
        $of = function (int $h, int $min) use ($half): ?string {
            // "15 uhr nachmittags" holds the half of the day already.
            return FlowClock::of($h, $min, ($half === 'pm' && $h > 12 && self::halfBesideLateHour()) || $h === 0 ? '' : $half);
        };
        if (($said = self::besideHour($t)) !== null) {
            [$h, $min] = $said;

            return $of($h === 0 && $half !== '' ? 12 : $h, $min);
        }
        $t = $w->withoutTail('time_oclock', $t);
        if (preg_match('/^(\d{1,2})(?: (\d{2}))?(?: 00)?$/', $t, $m) && (isset($m[2]) || $w->value('clock_hours', $m[1]) === null)) {
            return $of((int) $m[1], isset($m[2]) ? (int) $m[2] : 0);
        }
        if (preg_match('/^(\d{1,2})(\d{2})$/', $t, $m)) {
            return $of((int) $m[1], (int) $m[2]);
        }
        if (($said = self::besideHour($t)) !== null) {
            [$h, $min] = $said;

            return $of($h === 0 && $half !== '' ? 12 : $h, $min);
        }
        // Words: the hour, then the minutes. The longest hour that leaves good minutes ("twenty one fifteen" is 21:15).
        foreach (SpokenScript::cuts($t) as [$first, $rest]) {
            $h = self::hourNumber($first);
            $min = $rest === '' ? 0 : self::clockNumber(explode(' ', $rest), true);
            if ($h !== null && $min !== null && $h <= 23) {
                return $of($h, $min);
            }
        }

        return null;
    }

    /** True where people say the half of the day beside an hour of the 24 hour clock. In English "thirteen pm" is a word heard wrong. */
    public static function halfBesideLateHour(): bool
    {
        return self::lists()->locale !== 'en';
    }

    /** The hour a word names: a row of clock_hours ("третьего", "السابعة", "saa moja"), else a number, or null. */
    public static function hourNumber(string $words): ?int
    {
        return self::lists()->number('clock_hours', $words) ?? self::clockNumber(explode(' ', $words));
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
        $h = null;
        foreach (SpokenScript::cuts($t) as [$first]) {
            $h = self::hourNumber($first);
            if ($h !== null) {
                break;
            }
        }

        return $h !== null && $h >= 6 && $h < 12 ? 'pm' : 'am';
    }

    /**
     * The hour and the minutes of a time said beside a whole hour, or null: "half past seven", "quarter to eight",
     * "ten past nine", "twenty minutes to six", "siete y media", "ocho menos cuarto". Each language puts the hour and
     * the minutes in its own order, in the lists time_after_hour and time_before_hour. TimerWords reads it for an alarm.
     *
     * @return array{0: int, 1: int, 2?: int}|null the hour, the minutes, and the hour that was named
     */
    public static function besideHour(string $t): ?array
    {
        $w = self::lists();
        // "Vinte e uma" is the hour 21, not 20 hours and one minute.
        if ($w->number('time_numbers', $t) !== null) {
            return null;
        }
        // An hour of the table is read whole first: "vinte e uma e trinta" is 21:30.
        $hour = ['hour' => [null, implode('|', array_filter([$w->anyOf('clock_hours', 'time_numbers'), '\d{1,2}']))]];
        // "Half past {hour}=30", "halb {hour}=-30", "half past one=90": the row says the minutes that are added to the hour.
        foreach ($w->measures('time_beside', $t, $hour) as [$add, $m]) {
            if (! isset($m['hour'])) {
                return $add >= 0 && $add < 1440 ? [intdiv($add, 60), $add % 60] : null;
            }
            $h = self::hourNumber($m['hour']);
            if ($h !== null && $h <= 23 && $add > -60 && $add < 60) {
                return [...self::moved($h, 0, $add), $h];
            }
        }
        foreach (['time_after_hour' => true, 'time_before_hour' => false] as $list => $after) {
            foreach ([...$w->matches($list, $t, $hour), ...$w->matches($list, $t)] as $m) {
                $isHalf = $w->is('time_half', $m['minutes'] ?? '');
                $min = match (true) {
                    ($m['minutes'] ?? '') === '' => null,
                    $isHalf => 30,
                    $w->is('time_quarter', $m['minutes']) => 15,
                    default => self::clockNumber(explode(' ', $m['minutes'])),
                };
                $said = $m['hour'] ?? '';
                if ($min === null || $said === '' || $min < 1 || $min > 59 || ($isHalf && ! $after)) {
                    continue;
                }
                $h = self::hourNumber($said);
                if ($h !== null && $h <= 23) {
                    return [...self::moved($h, 0, $after ? $min : -$min), $h];
                }
                // "Fünf vor halb acht": the minutes are counted from a half hour.
                foreach ($h === null && $said !== $t ? $w->measures('time_beside', $said, $hour) : [] as [$add, $x]) {
                    $base = isset($x['hour']) ? self::hourNumber($x['hour']) : null;
                    if ($base !== null && $base <= 23 && $add > -60 && $add < 60) {
                        return [...self::moved($base, $add, $after ? $min : -$min), $base];
                    }
                }
            }
        }

        return null;
    }

    /** @return array{0: int, 1: int} an hour moved by minutes. The hour before 0 is 23. */
    private static function moved(int $h, int $add, int $more): array
    {
        $all = ($h * 60 + $add + $more + 1440) % 1440;

        return [intdiv($all, 60), $all % 60];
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
        $all = implode(' ', $words);
        if ($minutes && ($rest = $lists->withoutLead('time_oh', $all)) !== $all) {
            // "Seven oh five", "七点零五".
            $n = self::clockNumber(explode(' ', $rest));

            return $n !== null && $n <= 9 ? $n : ($lists->number('time_numbers', $all));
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
        if ($small !== [] && SpokenScript::unspaced($norm)) {
            // With no spaces the small words are taken out where they stand, the longest first.
            $cut = array_values(array_filter($small, [SpokenScript::class, 'unspaced']));
            usort($cut, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $norm = trim($cut === [] ? $norm : (string) preg_replace('/'.implode('|', array_map(fn ($x) => preg_quote($x, '/'), $cut)).'/u', ' ', $norm));
        }
        foreach (SpokenScript::pieces($norm, ! $dropSmall) as $w) {
            if ($w === '' || ($dropSmall && in_array($w, $small, true))) {
                continue;
            }
            $out[] = mb_strlen($w) > 3 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') ? mb_substr($w, 0, -1) : $w;
        }

        return array_values(array_unique($out));
    }
}
