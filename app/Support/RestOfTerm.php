<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The replacement serves the rest of the term (operator ruling 2026-12-19, rubric
 * replacement-term). One owner of the rule for judges, governors and board members.
 *
 * A seat that reopens after its holder left before the end of the term carries the end date
 * of that term (`rest_of_term_ends_on` on judicial_seats and board_seats). The seating reads
 * the carried date. A seat that reopens after a term ran to its end carries nothing, and the
 * seating gives a full term.
 */
final class RestOfTerm
{
    /**
     * The end date a reopened seat carries. Null when the term ran to its end (or has no end):
     * the next holder then takes a full term.
     */
    public static function carry(mixed $endsOn, ?CarbonImmutable $today = null): ?string
    {
        if ($endsOn === null || $endsOn === '') {
            return null;
        }
        $today ??= CarbonImmutable::now('UTC')->startOfDay();
        $end = CarbonImmutable::parse($endsOn instanceof \DateTimeInterface ? $endsOn->format('Y-m-d') : (string) $endsOn, 'UTC')->startOfDay();

        return $end->greaterThan($today) ? $end->toDateString() : null;
    }

    /** The end of the term of the person now seated: the carried date when it is ahead, else the full term. */
    public static function end(CarbonImmutable $starts, mixed $carried, CarbonImmutable $full): CarbonImmutable
    {
        $date = self::carry($carried, $starts->startOfDay());

        return $date === null ? $full : CarbonImmutable::parse($date, 'UTC')->startOfDay();
    }
}
