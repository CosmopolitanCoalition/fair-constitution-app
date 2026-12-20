<?php

namespace App\Support;

use App\Models\Term;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The replacement serves the rest of the term (operator ruling 2026-12-19, rubric
 * replacement-term). One owner of the rule for judges, governors and board members.
 *
 * A seat that reopens after its holder left before the end of the term carries the end date
 * of that term (`rest_of_term_ends_on` on judicial_seats and board_seats). The seating reads
 * the carried date. A seat that reopens after a term ran to its end carries nothing, and the
 * seating gives a full term.
 *
 * An election board, an admin office and a department have no seat rows (work row W-1056). For
 * them the carried date is read from the terms of the body: openIn().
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

    /**
     * A body with no seat rows (an election board, an admin office, a department): its offices
     * are the rows the terms point to. The term of this body that was cut short and has no
     * replacement yet, or null. The earliest end date first; ties by the lowest term id.
     *
     * A term that was cut short has the status vacated or removed and an end date ahead. A term
     * that ran to its end has the status completed and is never carried. The replacement names
     * the term it takes over (terms.replaces_term_id), so one cut term gives one replacement.
     *
     * @param  list<string>  $officeIds  the office rows of the body (terms.office_id)
     * @return array{term_id: string, until: string}|null
     */
    public static function openIn(string $officeKind, string $officeType, array $officeIds, ?CarbonImmutable $today = null): ?array
    {
        $today ??= CarbonImmutable::now('UTC')->startOfDay();
        $cut = [];
        $taken = [];

        foreach (array_chunk(array_values(array_unique($officeIds)), 500) as $ids) {
            $rows = DB::table('terms')->where('office_kind', $officeKind)->where('office_type', $officeType)->whereIn('office_id', $ids)
                ->whereNull('deleted_at')->get(['id', 'ends_on', 'status', 'replaces_term_id']);

            foreach ($rows as $row) {
                if ($row->replaces_term_id !== null) {
                    $taken[(string) $row->replaces_term_id] = true;
                }
                if (in_array((string) $row->status, [Term::STATUS_VACATED, Term::STATUS_REMOVED], true)) {
                    $ends = self::carry($row->ends_on, $today);
                    if ($ends !== null) {
                        $cut[(string) $row->id] = $ends;
                    }
                }
            }
        }

        $open = array_diff_key($cut, $taken);
        if ($open === []) {
            return null;
        }
        uksort($open, fn (string $a, string $b) => [$open[$a], $a] <=> [$open[$b], $b]);
        $id = (string) array_key_first($open);

        // The key is `until`: this class reads the end of a term and never writes one (TermLockstepTest).
        return ['term_id' => $id, 'until' => $open[$id]];
    }

    /**
     * The words of a seating record for the length of the term. A full term names its years. The
     * rest of a term names its end date and no number of years.
     */
    public static function length(CarbonImmutable $ends, CarbonImmutable $full, int $years): string
    {
        return $ends->equalTo($full) ? sprintf('%d years', $years) : sprintf('the rest of the term, to %s', $ends->toDateString());
    }
}
