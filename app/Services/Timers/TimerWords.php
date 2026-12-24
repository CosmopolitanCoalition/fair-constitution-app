<?php

namespace App\Services\Timers;

use Illuminate\Support\Carbon;

/**
 * Lane timers (W-0623): reads a length of time and a time of day from spoken words, and says a
 * length of time back. The words come in lower case with no punctuation, the same shape the voice
 * loop gives a command ("ten minutes", "1 hour and a half", "7 30 pm"). No model is used.
 */
class TimerWords
{
    private const UNITS = ['zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
        'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19];

    private const TENS = ['twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90];

    private const SECONDS = ['second' => 1, 'seconds' => 1, 'sec' => 1, 'secs' => 1, 'minute' => 60, 'minutes' => 60, 'min' => 60, 'mins' => 60,
        'hour' => 3600, 'hours' => 3600, 'hr' => 3600, 'hrs' => 3600];

    /**
     * Seconds in a spoken length of time, or null when the words are not one.
     * "ten minutes", "a minute", "1 hour 30 minutes", "an hour and a half", "half an hour", "two and a half minutes".
     */
    public static function duration(string $words): ?int
    {
        $w = array_values(array_filter(explode(' ', trim($words)), fn ($x) => $x !== ''));
        $n = count($w);
        if ($n === 0) {
            return null;
        }
        $total = 0.0;
        $i = 0;
        while ($i < $n) {
            if ($w[$i] === 'and') {
                $i++;

                continue;
            }
            // "half an hour", "half a minute"
            if ($w[$i] === 'half' && in_array($w[$i + 1] ?? '', ['a', 'an'], true) && isset(self::SECONDS[$w[$i + 2] ?? ''])) {
                $total += 0.5 * self::SECONDS[$w[$i + 2]];
                $i += 3;

                continue;
            }
            $num = self::number($w, $i, true);
            if ($num === null) {
                return null;
            }
            [$value, $i] = $num;
            $unit = self::SECONDS[$w[$i] ?? ''] ?? null;
            if ($unit === null) {
                return null;
            }
            $total += $value * $unit;
            $i++;
            // "an hour and a half"
            if (($w[$i] ?? '') === 'and' && ($w[$i + 1] ?? '') === 'a' && ($w[$i + 2] ?? '') === 'half') {
                $total += 0.5 * $unit;
                $i += 3;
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
        $word = $w[$i] ?? '';
        $value = null;
        if (preg_match('/^\d{1,5}$/', $word)) {
            $value = (float) $word;
            $i++;
        } elseif ($article && in_array($word, ['a', 'an'], true)) {
            $value = 1.0;
            $i++;
            // "a couple of minutes"
            if (($w[$i] ?? '') === 'couple' && ($w[$i + 1] ?? '') === 'of') {
                $value = 2.0;
                $i += 2;
            }
        } elseif (isset(self::UNITS[$word])) {
            $value = (float) self::UNITS[$word];
            $i++;
        } elseif (isset(self::TENS[$word])) {
            $value = (float) self::TENS[$word];
            $i++;
            $next = $w[$i] ?? '';
            if (isset(self::UNITS[$next]) && self::UNITS[$next] > 0 && self::UNITS[$next] < 10) {
                $value += self::UNITS[$next];
                $i++;
            }
        } elseif ($word === 'hundred' || ($word === 'one' && ($w[$i + 1] ?? '') === 'hundred')) {
            $value = 100.0;
            $i += $word === 'one' ? 2 : 1;
        }
        if ($value === null) {
            return null;
        }
        if (($w[$i] ?? '') === 'and' && ($w[$i + 1] ?? '') === 'a' && ($w[$i + 2] ?? '') === 'half' && isset(self::SECONDS[$w[$i + 3] ?? ''])) {
            $value += 0.5;
            $i += 3;
        }

        return [$value, $i];
    }

    /**
     * The next moment a spoken time of day comes, in the person's time zone, or null when the words
     * are not a time. "7 am", "7 30 pm", "seven thirty", "19 00", "730", "noon", "6 in the morning",
     * "7 tomorrow". With no am or pm, the sooner of the morning and the evening hour is taken.
     */
    public static function clock(string $words, string $tz, ?Carbon $now = null): ?Carbon
    {
        $now = ($now ?? now())->copy()->setTimezone($tz);
        $t = ' '.trim($words).' ';
        $tomorrow = str_contains($t, ' tomorrow ');
        $t = str_replace([' tomorrow ', ' today ', ' tonight '], [' ', ' ', ' pm '], $t);
        $t = str_replace([' in the morning ', ' a m ', ' this morning '], ' am ', $t);
        $t = str_replace([' in the afternoon ', ' in the evening ', ' at night ', ' p m ', ' this evening '], ' pm ', $t);
        $t = str_replace([' oclock ', ' o clock '], ' ', $t);
        $w = array_values(array_filter(explode(' ', trim($t)), fn ($x) => $x !== ''));
        if ($w === []) {
            return null;
        }
        $half = null;
        if ($w === ['noon'] || $w === ['midday']) {
            [$h, $m, $half] = [12, 0, 'pm'];
        } elseif ($w === ['midnight']) {
            [$h, $m, $half] = [0, 0, 'am'];
        } else {
            if (preg_match('/^(\d{1,2})(\d{2})$/', $w[0], $p) && count($w) <= 2) {
                // "730" or "1930"
                $h = (int) $p[1];
                $m = (int) $p[2];
                $i = 1;
            } else {
                $num = self::number($w, 0);
                if ($num === null) {
                    return null;
                }
                [$h, $i] = $num;
                $h = (int) $h;
                $m = 0;
                if (in_array($w[$i] ?? '', ['oh', 'o'], true) && isset(self::UNITS[$w[$i + 1] ?? ''])) {
                    $m = self::UNITS[$w[$i + 1]];
                    $i += 2;
                } elseif (isset($w[$i]) && ! in_array($w[$i], ['am', 'pm'], true)) {
                    $mm = self::number($w, $i);
                    if ($mm === null) {
                        return null;
                    }
                    [$m, $i] = $mm;
                    $m = (int) $m;
                }
            }
            $half = in_array($w[$i] ?? '', ['am', 'pm'], true) ? $w[$i] : null;
            if ($half !== null) {
                $i++;
            }
            if (isset($w[$i])) {
                return null;
            }
        }
        if ($m < 0 || $m > 59 || $h < 0 || $h > 23 || ($half !== null && ($h < 1 || $h > 12) && ! ($h === 0 && $half === 'am'))) {
            return null;
        }
        $hours = $half === null
            ? ($h >= 1 && $h < 12 ? [$h, $h + 12] : [$h % 24])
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
            $parts[] = __(':count hour', ['count' => $h]);
        }
        if ($m > 0) {
            $parts[] = __(':count minute', ['count' => $m]);
        }
        if ($s > 0 || $parts === []) {
            $parts[] = __(':count second', ['count' => $s]);
        }

        return implode(' ', $parts);
    }
}
