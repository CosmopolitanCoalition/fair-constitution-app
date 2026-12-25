<?php

namespace App\Services\Transcripts;

/**
 * Work row W-1119, lane 4: the same words heard by two devices of one meeting.
 *
 * Two devices in one room hear one person. Their pieces start and end at different moments, and speech to text
 * writes small differences. So this class compares the order of the words. It works for languages with no space
 * between words too: there each sign counts as a word, and more of them must be the same.
 */
final class EchoWords
{
    /** The fewest words that must be the same before anything counts as heard twice. */
    public const WORDS = 4;

    /** The share of a line that must be in the other line before the whole line counts as heard twice. */
    public const SHARE = 0.75;

    /** The words of a line that are compared. */
    private const MOST = 400;

    private const SIGNS = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

    /** True when the line is, but for small differences, in the other line. */
    public static function within(string $line, string $other, int $words = self::WORDS): bool
    {
        [$a, , $signs] = self::words($line);
        [$b] = self::words($other);
        $need = $signs && $words > 1 ? 2 * $words : $words;
        if (count($a) < $need || $b === []) {
            return false;
        }
        $same = self::common($a, $b);

        return $same >= $need && $same / count($a) >= self::SHARE;
    }

    /** The line with no words that the other device heard at its start or its end. An empty text when nothing is left. */
    public static function without(string $line, string $other, int $words = self::WORDS): string
    {
        if (self::within($line, $other, $words)) {
            return '';
        }
        [$a, $at, $signs] = self::words($line);
        [$b] = self::words($other);
        $need = max(self::WORDS - 1, $words) * ($signs ? 2 : 1);
        [$run, $from] = self::run($a, $b);
        if ($run < $need) {
            return $line;
        }
        if ($run >= count($a) - 1) {
            return '';
        }
        // The pieces of two devices overlap at their ends. The same words in the middle of a line are the speaker's own.
        if ($from <= 1) {
            $line = substr($line, $at[$from + $run][0]);
        } elseif ($from + $run >= count($a) - 1) {
            $line = substr($line, 0, $at[$from - 1][1]);
        }

        return trim($line);
    }

    /** @return array{0: list<string>, 1: list<array{0: int, 1: int}>, 2: bool} the words, their places in bytes, and whether most are single signs */
    private static function words(string $text): array
    {
        preg_match_all('/['.self::SIGNS.']\p{M}*|[\p{L}\p{N}](?:(?!['.self::SIGNS.'])[\p{L}\p{M}\p{N}\'\x{2019}])*/u', $text, $m, PREG_OFFSET_CAPTURE);
        $words = $at = [];
        $signs = 0;
        foreach (array_slice($m[0], 0, self::MOST) as [$word, $start]) {
            $words[] = str_replace(['\'', "\u{2019}"], '', mb_strtolower($word));
            $at[] = [$start, $start + strlen($word)];
            $signs += preg_match('/^['.self::SIGNS.']/u', $word);
        }

        return [$words, $at, $signs * 2 > count($words)];
    }

    /** The number of words two lists have in common, in the same order. */
    private static function common(array $a, array $b): int
    {
        $row = array_fill(0, count($b) + 1, 0);
        foreach ($a as $x) {
            $before = 0;
            foreach ($b as $j => $y) {
                $kept = $row[$j + 1];
                $row[$j + 1] = $x === $y ? $before + 1 : max($row[$j + 1], $row[$j]);
                $before = $kept;
            }
        }

        return (int) end($row);
    }

    /** @return array{0: int, 1: int} the longest run of words of the first list that is in the second, and where it starts */
    private static function run(array $a, array $b): array
    {
        $best = [0, 0];
        $row = array_fill(0, count($b) + 1, 0);
        foreach ($a as $i => $x) {
            $next = array_fill(0, count($b) + 1, 0);
            foreach ($b as $j => $y) {
                if ($x === $y) {
                    $next[$j + 1] = $row[$j] + 1;
                    if ($next[$j + 1] > $best[0]) {
                        $best = [$next[$j + 1], $i - $next[$j + 1] + 1];
                    }
                }
            }
            $row = $next;
        }

        return $best;
    }
}
