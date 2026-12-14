<?php

namespace App\Services\Media\Cuts;

/**
 * Lane cuts-formats (W-0636). The plain rules of a cut: the times of its range, the shapes it
 * can take, and the crop box that gives a shape without a stretch.
 *
 *   original   the picture as the master has it
 *   vertical   9 wide to 16 high
 *   square     1 wide to 1 high
 *
 * A shaped cut keeps the full height (or the full width) of the master and cuts the rest away.
 * The crop position says where the kept part sits: left, centre, right, or a number from 0 to
 * 100 (0 is the left edge, 100 the right edge). When the master is taller than the shape, the
 * same position works from the top (left, 0) to the bottom (right, 100).
 */
final class CutRange
{
    /** A short is at most this many seconds long. */
    public const SHORT_MAX_SECONDS = 60;

    /** A cut is at least this many seconds long. */
    public const MIN_SECONDS = 0.5;

    /** How far past the end of the master a range may reach, for the rounding of the length. */
    public const SLACK_SECONDS = 0.05;

    public const ORIGINAL = 'original';

    public const VERTICAL = 'vertical';

    public const SQUARE = 'square';

    public const SHAPES = [self::ORIGINAL, self::VERTICAL, self::SQUARE];

    /** The width and the height of each shape that cuts the picture. */
    public const RATIOS = [self::VERTICAL => [9, 16], self::SQUARE => [1, 1]];

    public const POSITIONS = ['left' => 0.0, 'centre' => 0.5, 'right' => 1.0];

    /**
     * A time as seconds, or null when it cannot be read. A time is a number of seconds ("83.5"),
     * minutes and seconds ("1:23.5") or hours, minutes and seconds ("1:02:03"). A comma may stand
     * for the decimal point.
     */
    public static function seconds(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $s = (float) $value;

            return is_finite($s) && $s >= 0 ? round($s, 3) : null;
        }
        if (! is_string($value)) {
            return null;
        }
        $text = str_replace(',', '.', trim($value));
        if (! preg_match('/^(?:(\d{1,3}):)?(?:(\d{1,2}):)?(\d{1,6}(?:\.\d{1,3})?)$/', $text, $m)) {
            return null;
        }
        $first = ($m[1] ?? '') !== '' ? (int) $m[1] : null;
        $second = ($m[2] ?? '') !== '' ? (int) $m[2] : null;
        $sec = (float) $m[3];
        if ($first === null && $second === null) {
            return round($sec, 3);
        }
        if ($sec >= 60) {
            return null;
        }
        if ($second === null) {
            // One colon: minutes and seconds.
            return round($first * 60 + $sec, 3);
        }
        if ($second >= 60) {
            return null;
        }

        return round($first * 3600 + $second * 60 + $sec, 3);
    }

    /** A time for a person to read: "1:05", "1:05.5" or "1:02:03". */
    public static function label(float $seconds): string
    {
        $ms = (int) round(max(0, $seconds) * 1000);
        $h = intdiv($ms, 3_600_000);
        $m = intdiv($ms % 3_600_000, 60_000);
        $s = ($ms % 60_000) / 1000;
        $sec = fmod($s, 1.0) === 0.0 ? sprintf('%02d', (int) $s) : rtrim(rtrim(sprintf('%06.3f', $s), '0'), '.');

        return $h > 0 ? sprintf('%d:%02d:%s', $h, $m, $sec) : sprintf('%d:%s', $m, $sec);
    }

    /** A time for a file name: "1m05s" or "1m05.5s". No colon, which a file name may not hold. */
    public static function nameLabel(float $seconds): string
    {
        $ms = (int) round(max(0, $seconds) * 1000);
        $m = intdiv($ms, 60_000);
        $s = ($ms % 60_000) / 1000;
        $sec = fmod($s, 1.0) === 0.0 ? sprintf('%02d', (int) $s) : rtrim(rtrim(sprintf('%06.3f', $s), '0'), '.');

        return $m.'m'.$sec.'s';
    }

    /**
     * The crop position as stored: 'left', 'centre' or 'right', or a number from 0 to 100.
     * "center" is read as "centre". Null when the value is none of these.
     */
    public static function position(mixed $value): string|float|null
    {
        if (is_string($value)) {
            $word = strtolower(trim($value));
            if ($word === 'center') {
                $word = 'centre';
            }
            if (isset(self::POSITIONS[$word])) {
                return $word;
            }
            if (! is_numeric($word)) {
                return null;
            }
            $value = (float) $word;
        }
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $n = (float) $value;

        return is_finite($n) && $n >= 0 && $n <= 100 ? round($n, 2) : null;
    }

    /** The share of the spare picture that lies before the kept part: 0 to 1. */
    public static function factor(string|float|int $position): float
    {
        if (is_string($position)) {
            return self::POSITIONS[$position] ?? 0.5;
        }

        return max(0.0, min(1.0, ((float) $position) / 100));
    }

    /**
     * The crop box of one shape inside a picture of $w by $h: the largest box of that shape that
     * fits, with even sides, placed by the position. No part of the picture is stretched.
     *
     * @return array{w: int, h: int, x: int, y: int}
     */
    public static function crop(int $w, int $h, int $ratioW, int $ratioH, string|float|int $position): array
    {
        $f = self::factor($position);
        if ($w * $ratioH > $h * $ratioW) {
            // The picture is wider than the shape: the sides are cut away.
            $cw = intdiv($h * $ratioW, $ratioH);
            $ch = $h;
        } else {
            // The picture is taller than the shape: the top and the bottom are cut away.
            $cw = $w;
            $ch = intdiv($w * $ratioH, $ratioW);
        }
        $cw = max(2, $cw - $cw % 2);
        $ch = max(2, $ch - $ch % 2);
        $sideways = $w * $ratioH > $h * $ratioW;
        $x = $sideways ? (int) floor(($w - $cw) * $f) : intdiv($w - $cw, 2);
        $y = $sideways ? intdiv($h - $ch, 2) : (int) floor(($h - $ch) * $f);

        return ['w' => $cw, 'h' => $ch, 'x' => max(0, $x), 'y' => max(0, $y)];
    }

    /** The video filter of a crop box. The pixels stay square, so nothing is stretched. */
    public static function filter(array $box): string
    {
        return sprintf('crop=%d:%d:%d:%d,setsar=1', $box['w'], $box['h'], $box['x'], $box['y']);
    }

    /** A number of seconds as one argument of a program: always three decimals, a point. */
    public static function arg(float $seconds): string
    {
        return number_format(max(0, $seconds), 3, '.', '');
    }
}
