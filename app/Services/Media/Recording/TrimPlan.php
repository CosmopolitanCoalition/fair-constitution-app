<?php

namespace App\Services\Media\Recording;

/**
 * Lane raw-recording (W-0635). The parts of a recording a trimmed master keeps, and the times of
 * the transcript lines on that master.
 *
 * A removed line takes with it the pause after it, up to the start of the next line and at most
 * PAUSE seconds. The kept parts are what is left of the recording, in order. A time on the
 * recording moves to the trimmed master by the length of the removed parts before it.
 */
final class TrimPlan
{
    /** The longest pause after a removed line that is removed with it, in seconds. */
    public const PAUSE = 2.0;

    /** A kept part or a caption shorter than this is dropped, in seconds. */
    public const SHORTEST = 0.05;

    /**
     * The removed parts of the recording, merged, in time order.
     *
     * @param  list<array{i?: int, start: float, end: float, text?: string}>  $segments  in time order
     * @param  list<int>  $removals  the numbers of the lines to remove
     * @return list<array{0: float, 1: float}>
     */
    public static function removedSpans(array $segments, array $removals): array
    {
        $segments = array_values($segments);
        $gone = array_flip(array_map('intval', $removals));
        $spans = [];
        foreach ($segments as $at => $s) {
            if (! isset($gone[(int) ($s['i'] ?? $at)])) {
                continue;
            }
            $start = (float) $s['start'];
            $end = (float) $s['end'];
            $next = $segments[$at + 1]['start'] ?? null;
            if ($next !== null && (float) $next > $end) {
                $end = min((float) $next, $end + self::PAUSE);
            }
            $spans[] = [$start, $end];
        }
        usort($spans, fn ($x, $y) => $x[0] <=> $y[0]);
        $merged = [];
        foreach ($spans as $span) {
            $last = count($merged) - 1;
            if ($last >= 0 && $span[0] <= $merged[$last][1] + 0.001) {
                $merged[$last][1] = max($merged[$last][1], $span[1]);
            } else {
                $merged[] = $span;
            }
        }

        return $merged;
    }

    /**
     * The kept parts of a recording of $seconds seconds, in time order.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function keptRanges(array $segments, array $removals, float $seconds): array
    {
        $kept = [];
        $at = 0.0;
        foreach (self::removedSpans($segments, $removals) as [$start, $end]) {
            if ($start - $at >= self::SHORTEST) {
                $kept[] = [round($at, 3), round(min($start, $seconds), 3)];
            }
            $at = max($at, $end);
            if ($at >= $seconds) {
                break;
            }
        }
        if ($seconds - $at >= self::SHORTEST) {
            $kept[] = [round($at, 3), round($seconds, 3)];
        }

        return $kept;
    }

    /**
     * The kept parts cut into pieces of at most $piece seconds, one piece for each step.
     *
     * @param  list<array{0: float, 1: float}>  $kept
     * @return list<array{0: float, 1: float}> start and length of each piece
     */
    public static function pieces(array $kept, int $piece): array
    {
        $piece = max(1, $piece);
        $out = [];
        foreach ($kept as [$start, $end]) {
            for ($at = (float) $start; $end - $at >= self::SHORTEST; $at += $piece) {
                $out[] = [round($at, 3), round(min((float) $piece, $end - $at), 3)];
            }
        }

        return $out;
    }

    /**
     * Where a time on the recording falls on the trimmed master. A time inside a removed part
     * moves to the start of the next kept part.
     *
     * @param  list<array{0: float, 1: float}>  $kept
     */
    public static function mapTime(float $t, array $kept): float
    {
        $offset = 0.0;
        foreach ($kept as [$start, $end]) {
            if ($t < $start) {
                return round($offset, 3);
            }
            if ($t <= $end) {
                return round($offset + $t - $start, 3);
            }
            $offset += $end - $start;
        }

        return round($offset, 3);
    }

    /**
     * The caption lines: every line that was not removed, with its times on the trimmed master.
     * With $kept null, the times stay as they are on the recording.
     *
     * @param  list<array{i?: int, start: float, end: float, text: string}>  $segments
     * @param  list<int>  $removals
     * @param  list<array{0: float, 1: float}>|null  $kept
     * @return list<array{start: float, end: float, text: string}>
     */
    public static function cues(array $segments, array $removals, ?array $kept): array
    {
        $gone = array_flip(array_map('intval', $removals));
        $out = [];
        $floor = 0.0;
        foreach (array_values($segments) as $at => $s) {
            if (isset($gone[(int) ($s['i'] ?? $at)])) {
                continue;
            }
            $start = $kept === null ? (float) $s['start'] : self::mapTime((float) $s['start'], $kept);
            $end = $kept === null ? (float) $s['end'] : self::mapTime((float) $s['end'], $kept);
            $start = max($start, $floor);
            if ($end - $start < self::SHORTEST) {
                continue;
            }
            $out[] = ['start' => round($start, 3), 'end' => round($end, 3), 'text' => (string) $s['text']];
            $floor = $start;
        }

        return $out;
    }
}
