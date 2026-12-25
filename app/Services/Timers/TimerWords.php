<?php

namespace App\Services\Timers;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenScript;
use Illuminate\Support\Carbon;

/**
 * Lane timers (W-0623): reads a length of time and a time of day from spoken words, and says a
 * length of time back. The words come in lower case with no punctuation, the same shape the voice
 * loop gives a command ("ten minutes", "1 hour and a half", "7 30 pm"). No model is used.
 */
class TimerWords
{
    /**
     * Seconds in a spoken length of time, or null when the words are not one.
     * "ten minutes", "a minute", "1 hour 30 minutes", "an hour and a half", "half an hour", "two and a half minutes".
     */
    public static function duration(string $words): ?int
    {
        // A unit or a small word may touch the digits: "30분", "5min". The words are read as they stand first.
        return self::lengthOf($words) ?? (($apart = SpokenAnswers::digitsApart($words)) === $words ? null : self::lengthOf($apart));
    }

    private static function lengthOf(string $words): ?int
    {
        $lex = CommandWords::current();
        $rest = trim($words);
        if ($rest === '') {
            return null;
        }
        $total = 0.0;
        $unit = null;
        while ($rest !== '') {
            if (($m = $lex->after('length_and', $rest)) !== null) {
                $rest = $m['rest'];

                continue;
            }
            // A length with a name of its own: "a quarter of an hour", "डेढ़ घंटा", "anderthalb stunden", "полчаса".
            if (($whole = self::first('length_whole', $rest)) !== null) {
                $total += $whole[0];
                [$unit, $rest] = [null, $whole[1]];

                continue;
            }
            // "half an hour", "half a minute"
            if (($m = $lex->after('length_half_of', $rest, ['unit' => 'length_units'])) !== null) {
                $total += 0.5 * (int) $lex->number('length_units', $m['unit']);
                $rest = $m['rest'];

                continue;
            }
            $num = self::read($rest, true);
            if ($num === null) {
                // Some languages say the unit first: "dakika tano" is five minutes.
                $first = self::first('length_units', $rest);
                $num = $first === null ? null : self::read($first[1], false);
                if ($num === null) {
                    return null;
                }
                $total += $num[0] * $first[0];
                [$unit, $rest] = [$first[0], $num[1]];

                continue;
            }
            [$value, $rest] = $num;
            $before = $unit;
            [$unit, $rest] = self::first('length_units', $rest) ?? [null, $rest];
            if ($unit === null && $rest === '' && $before >= 60 && $before % 60 === 0 && $before <= 3600 && $value < 60) {
                // "une heure vingt", "un'ora e venti": a number with no unit after the hours is minutes, and after the minutes seconds.
                $unit = $before === 3600 ? 60 : ($before === 60 ? 1 : null);
            }
            if ($unit === null) {
                return null;
            }
            $total += $value * $unit;
            // "an hour and a half"
            if (($m = $lex->after('length_and_half', $rest)) !== null) {
                $total += 0.5 * $unit;
                $rest = $m['rest'];
            } elseif (($m = $lex->after('length_and_quarter', $rest)) !== null) {
                // "an hour and a quarter"
                $total += 0.25 * $unit;
                $rest = $m['rest'];
            }
        }
        $seconds = (int) round($total);

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * A number that starts at word $i, and the index after it. "a" and "an" are one when $article is
     * true. "twenty five" is 25. "two and a half" is 2.5. Digits are read as they are.
     *
     * @param  list<string>  $w
     * @return array{0: float, 1: int}|null
     */
    public static function number(array $w, int $i, bool $article = false): ?array
    {
        $rest = implode(' ', array_slice($w, $i));
        $got = self::read($rest, $article);

        return $got === null ? null : [$got[0], count($w) - ($got[1] === '' ? 0 : count(explode(' ', $got[1])))];
    }

    /**
     * The number at the start of a sentence with a value, and the words after it: "80 ms" and "80毫秒" are 80 and the unit.
     *
     * @return array{0: float, 1: string}|null
     */
    public static function start(string $words): ?array
    {
        return self::read(SpokenAnswers::digitsApart(trim($words)), false);
    }

    /**
     * The number at the start of the words, and the words after it.
     *
     * @return array{0: float, 1: string}|null
     */
    private static function read(string $words, bool $article): ?array
    {
        $lex = CommandWords::current();
        // "Two and a half hours", "साढ़े तीन घंटे", "dreieinhalb stunden", "两个半小时": the half has its own place in each language.
        $number = ['number' => [null, implode('|', array_filter([$lex->anyOf('length_ones'), '\d{1,3}']))]];
        if (($m = $lex->after('length_number_half', $words, $number)) !== null && self::first('length_units', $m['rest']) !== null
            && ($n = ctype_digit($m['number'] ?? '') ? (int) $m['number'] : $lex->number('length_ones', $m['number'] ?? '')) !== null) {
            return [$n + 0.5, $m['rest']];
        }
        if (($got = self::first('length_ones', $words, true)) !== null) {
            // A row of the table that starts with digits ("7時"): it is read before the digits alone.
        } elseif (preg_match('/^(\d{1,5})(?:(?: |(?=['.SpokenLexicon::NO_SPACE.']))(.*))?$/u', $words, $m)) {
            $got = [(int) $m[1], $m[2] ?? ''];
        } elseif ($article && ($m = $lex->after('length_couple', $words)) !== null) {
            // "a couple of minutes"
            $got = [2, $m['rest']];
        } elseif ($article && ($m = $lex->after('length_a', $words)) !== null) {
            $got = [1, $m['rest']];
        } else {
            $got = self::first('length_ones', $words);
            $tens = self::first('length_tens', $words);
            // "九十" is ninety, and not nine with more words: the table that reads more of the words is right.
            if ($tens !== null && ($got === null || strlen($tens[1]) < strlen($got[1]))) {
                $got = $tens;
                $one = $got[0] < 100 ? self::first('length_ones', $got[1]) : null;
                if ($one !== null && $one[0] > 0 && $one[0] < 10) {
                    $got = [$got[0] + $one[0], $one[1]];
                }
            }
        }
        if ($got === null) {
            return null;
        }
        // "two and a half minutes"
        if (($m = $lex->after('length_and_half', $got[1])) !== null && self::first('length_units', $m['rest']) !== null) {
            return [$got[0] + 0.5, $m['rest']];
        }

        return [(float) $got[0], $got[1]];
    }

    /** @return array{0: int, 1: string}|null the number of the entry of a table at the start of the words, and the words after it */
    private static function first(string $table, string $words, bool $digits = false): ?array
    {
        if ($digits && (! preg_match('/^\d/', $words) || ! preg_match('/[^\x00-\x7F]/', $words))) {
            return null;
        }
        $lex = CommandWords::current();
        // The longest entry that stands there: "treinta y cinco" before "treinta". Five words, or in a script with no
        // spaces the letters of a word, are the most an entry holds.
        foreach (SpokenScript::cuts($words) as [$start, $rest]) {
            if (substr_count($start, ' ') > 4 || mb_strlen($start) > 40 || ($digits && ctype_digit($start))) {
                continue;
            }
            if (($value = $lex->number($table, $start)) !== null) {
                return [$value, $rest];
            }
        }

        return null;
    }

    /**
     * The next moment a spoken time of day comes, in the person's time zone, or null when the words
     * are not a time. "7 am", "7 30 pm", "seven thirty", "19 00", "730", "noon", "6 in the morning",
     * "7 tomorrow". With no am or pm, the sooner of the morning and the evening hour is taken.
     */
    public static function clock(string $words, string $tz, ?Carbon $now = null): ?Carbon
    {
        return self::clockOf($words, $tz, $now) ?? (($apart = SpokenAnswers::digitsApart($words)) === $words ? null : self::clockOf($apart, $tz, $now));
    }

    private static function clockOf(string $words, string $tz, ?Carbon $now): ?Carbon
    {
        $now = ($now ?? now())->copy()->setTimezone($tz);
        $lex = CommandWords::current();
        $said = SpokenAnswers::hoursApart(trim($words));
        // "Doce de la noche" is midnight, so the names of noon and midnight are read before the half of the day.
        $name = $lex->withoutLead('time_lead', $lex->swap('day_today', $lex->swap('day_tomorrow', $said)));
        $midnight = $lex->is('time_midnight', $name);
        // The half of the day comes off first: in Spanish "de la mañana" is "in the morning" and "mañana" is "tomorrow".
        $half = $lex->swap('time_pm', $lex->swap('time_am', $said, '#am'), '#pm');
        $t = $lex->swap('day_tomorrow', $half);
        $tomorrow = $t !== $half;
        $t = $lex->swap('day_today', $t);
        // The half of the day may stand before the hour: "mañana por la mañana a las siete".
        $half = preg_match('/#([ap])m/', $t, $p) ? $p[1].'m' : null;
        $bare = fn (string $x): string => $lex->withoutLead('time_lead', trim((string) preg_replace(['/#[ap]m/', '/ +/'], ['', ' '], $x)));
        // A word of the hour may stand inside the time ("三点半", "সাতটা বেজে দশ মিনিট"): the time beside an hour is read with it first.
        $whole = $bare($t);
        $t = $bare($lex->swap('clock_oclock', $t));
        // Words of the night stand in both lists ("undici di notte"): the hour says which half it is.
        $half = SpokenAnswers::atNight($t, $half, $half === 'am' && $lex->swap('time_pm', $said, '#pm') !== $said);
        if ($t === '' && ! $midnight) {
            return null;
        }
        if ($midnight) {
            [$h, $m, $half] = [0, 0, 'am'];
        } elseif ($lex->is('time_noon', $t)) {
            [$h, $m, $half] = [12, 0, 'pm'];
        } elseif (($beside = SpokenAnswers::besideHour($t) ?? ($whole === $t ? null : SpokenAnswers::besideHour($whole))) !== null) {
            [$h, $m] = $beside;
            // "Quarter to one" is 12:45 or 0:45. The hour before one is twelve on a clock of twelve hours.
            // "Minuit et demi" names the hour 0 itself: it is 0:30 only.
            $twelve = $h === 0 && ($beside[2] ?? null) !== 0;
            $h = $twelve && $half !== null ? 12 : $h;
        } else {
            if (preg_match('/^(\d{1,2})(\d{2})$/', $t, $p)) {
                // "730" or "1930"
                [$h, $m, $rest] = [(int) $p[1], (int) $p[2], ''];
            } else {
                $num = self::first('clock_hours', $t) ?? self::read($t, false);
                if ($num === null) {
                    return null;
                }
                [$h, $rest] = [(int) $num[0], $num[1]];
                $m = 0;
                $oh = $lex->after('time_oh', $rest);
                $one = $oh === null ? null : self::first('length_ones', $oh['rest']);
                if ($one !== null) {
                    [$m, $rest] = $one;
                } elseif ($rest !== '') {
                    $mm = self::read($rest, false);
                    if ($mm === null) {
                        return null;
                    }
                    [$m, $rest] = [(int) $mm[0], $mm[1]];
                }
            }
            if ($rest !== '') {
                return null;
            }
        }
        // "15 uhr nachmittags" and "下午15点" hold the half of the day already.
        $half = $half === 'pm' && $h > 12 && SpokenAnswers::halfBesideLateHour() ? null : $half;
        if ($m < 0 || $m > 59 || $h < 0 || $h > 23 || ($half !== null && ($h < 1 || $h > 12) && ! ($h === 0 && $half === 'am'))) {
            return null;
        }
        $hours = $half === null
            ? ($h >= 1 && $h < 12 ? [$h, $h + 12] : ($twelve ?? false ? [0, 12] : [$h % 24]))
            : [$half === 'pm' ? ($h % 12) + 12 : $h % 12];
        $best = null;
        foreach ($hours as $hour) {
            $at = $now->copy()->setTime($hour, $m, 0);
            if ($tomorrow) {
                $at = $now->copy()->addDay()->setTime($hour, $m, 0);
            } elseif ($at->lessThanOrEqualTo($now)) {
                $at = $at->addDay();
            }
            if ($best === null || $at->lessThan($best)) {
                $best = $at;
            }
            if ($tomorrow) {
                // "7 tomorrow" means the morning hour as said.
                break;
            }
        }

        return $best?->utc();
    }

    /** A length of time as words to say: "1 hour and 5 minutes", "45 seconds". */
    public static function say(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        $parts = [];
        if ($h > 0) {
            $parts[] = trans_choice('{1} :count hour|[2,*] :count hours', $h, ['count' => $h]);
        }
        if ($m > 0) {
            $parts[] = trans_choice('{1} :count minute|[2,*] :count minutes', $m, ['count' => $m]);
        }
        // Seconds are said only when less than ten minutes are left, so a long timer is read in a short sentence.
        if ($s > 0 && $seconds < 600) {
            $parts[] = trans_choice('{1} :count second|[2,*] :count seconds', $s, ['count' => $s]);
        }
        if ($parts === []) {
            return __('no time');
        }

        // Never three parts: seconds are said only below ten minutes.
        return count($parts) === 1 ? $parts[0] : __(':first and :last', ['first' => $parts[0], 'last' => $parts[1]]);
    }

    /** The length of a timer as a name: "10 minute", "1 hour 30 minute". */
    public static function label(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        $parts = [];
        if ($h > 0) {
            $parts[] = trans_choice('{1} :count hour|[2,*] :count hour', $h, ['count' => $h]);
        }
        if ($m > 0) {
            $parts[] = trans_choice('{1} :count minute|[2,*] :count minute', $m, ['count' => $m]);
        }
        if ($s > 0 || $parts === []) {
            $parts[] = trans_choice('{1} :count second|[2,*] :count second', $s, ['count' => $s]);
        }

        return implode(' ', $parts);
    }
}
