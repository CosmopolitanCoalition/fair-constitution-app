<?php

namespace App\Services\Flows;

/**
 * Lane F29-W1: a time of day in a guided flow. One owner for the `time` field of an input step
 * (FlowRuns), for the services that take a time (Home\RoutineGuide, Home\CalendarGuide) and for a
 * time said by voice (Spoken\SpokenAnswers::time). The kept form is HH:MM on a 24 hour clock, the
 * value of a native time field.
 */
final class FlowClock
{
    /** A typed time ("7:30 am", "19:05", "7 pm", "07:30"), as HH:MM, or null. */
    public static function parse(string $typed): ?string
    {
        $t = strtolower(trim(preg_replace('/\s+/', ' ', $typed) ?? ''));
        if (! preg_match('/^(\d{1,2})(?:[:.](\d{2}))?(?::\d{2})?\s*(am|pm|a\.m\.|p\.m\.|a m|p m)?$/', $t, $m)) {
            return null;
        }

        return self::of((int) $m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0, str_starts_with($m[3] ?? '', 'p') ? 'pm' : (str_starts_with($m[3] ?? '', 'a') ? 'am' : ''));
    }

    /** An hour, a minute and 'am', 'pm' or '' as HH:MM, or null when they are not a time of day. */
    public static function of(int $h, int $min, string $half = ''): ?string
    {
        if ($min < 0 || $min > 59 || $h < 0 || ($half === '' && $h > 23) || ($half !== '' && ($h < 1 || $h > 12))) {
            return null;
        }
        if ($half === 'pm' && $h < 12) {
            $h += 12;
        } elseif ($half === 'am' && $h === 12) {
            $h = 0;
        }

        return sprintf('%02d:%02d', $h, $min);
    }
}
