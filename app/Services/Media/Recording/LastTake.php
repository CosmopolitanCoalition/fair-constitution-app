<?php

namespace App\Services\Media\Recording;

/**
 * Lane raw-recording (W-0635). Finds the lines a speaker said again, and keeps the last take.
 *
 * The method is plain and reads only the transcript text and times:
 *   1. Each line is made into words: lower case, letters and numbers only.
 *   2. A line is a repeat when a later line starts within the window (seconds after the line
 *      ends) and says the same thing: the same words, or the line is the start of the later line
 *      (a false start), or the two lines are nearly the same (at least SIMILAR percent alike and
 *      about the same length).
 *   3. A line with fewer than $minWords words is never a repeat. Short words such as "yes" or
 *      "okay" are often said twice on purpose.
 *   4. The earlier take is proposed for removal. When a line is said three times, the first two
 *      are proposed and the last one is kept.
 *
 * The result is a proposal. The owner accepts it or changes it before any cut is made.
 */
final class LastTake
{
    /** How alike two lines must be, in percent, to count as the same line said again. */
    public const SIMILAR = 80.0;

    /** The fewest words a line needs before it can be a repeat. */
    public const MIN_WORDS = 3;

    /**
     * The words of a line, for comparing.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $plain = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text));

        return array_values(array_filter(preg_split('/\s+/u', $plain) ?: [], fn ($w) => $w !== ''));
    }

    /**
     * Does the earlier line $a say the same as the later line $b?
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public static function same(array $a, array $b, int $minWords = self::MIN_WORDS): bool
    {
        if (count($a) < $minWords || count($b) < $minWords) {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        // A false start: the earlier line is the start of the later one.
        if (count($a) < count($b) && array_slice($b, 0, count($a)) === $a) {
            return true;
        }
        $longer = max(count($a), count($b));
        if (abs(count($a) - count($b)) > max(1, (int) floor($longer / 5))) {
            return false;
        }
        similar_text(implode(' ', $a), implode(' ', $b), $percent);

        return $percent >= self::SIMILAR;
    }

    /**
     * The lines proposed for removal: index of the earlier take => index of the next take of the
     * same line. A line that is not said again is not in the result.
     *
     * @param  list<array{i?: int, start: float, end: float, text: string}>  $segments  in time order
     * @return array<int, int>
     */
    public static function propose(array $segments, float $window, int $minWords = self::MIN_WORDS): array
    {
        $segments = array_values($segments);
        $words = array_map(fn ($s) => self::words((string) $s['text']), $segments);
        $n = count($segments);
        $removed = [];
        for ($i = 0; $i < $n; $i++) {
            $end = (float) $segments[$i]['end'];
            for ($j = $i + 1; $j < $n; $j++) {
                if ((float) $segments[$j]['start'] - $end > $window) {
                    break;
                }
                if (self::same($words[$i], $words[$j], $minWords)) {
                    $removed[self::index($segments, $i)] = self::index($segments, $j);
                    break;
                }
            }
        }

        return $removed;
    }

    /** The number of a line: its "i" when it has one, else its place in the list. */
    private static function index(array $segments, int $at): int
    {
        return (int) ($segments[$at]['i'] ?? $at);
    }
}
