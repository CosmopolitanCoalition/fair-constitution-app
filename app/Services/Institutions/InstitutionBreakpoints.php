<?php

namespace App\Services\Institutions;

use App\Services\SettingsResolver;

/**
 * The population breakpoints of the institutions of a place (operator ruling 2026-12-19, night,
 * rubric box-settings-constitutional: "Institutions start at once and scale with the real
 * population; branches come online at population breakpoints").
 *
 * A place with one confirmed resident has its first body, the council. Each further institution
 * opens when the count of confirmed residents of the place reaches its breakpoint. The count is
 * the count of active residency confirmations of the place, not the map population.
 *
 * Each breakpoint is an amendable constitutional setting (ConstitutionalValidator::SETTING_BOUNDS),
 * changed only by a valid act. The defaults below are the first numbers of
 * docs/architecture/INSTITUTION_BREAKPOINTS.md, which gives the source of each.
 *
 * This class never gates a right. The vote and candidacy follow from residency alone (Art. I).
 * A legislature can create an institution earlier by an act; a breakpoint is the latest moment.
 * Nothing closes when the count falls: the count is read only to open.
 *
 * The first part is pure (no database), so the constitutional suite pins it without a schema.
 */
final class InstitutionBreakpoints
{
    public const COUNCIL = 'council';
    public const COMMITTEES = 'committees';
    public const EXECUTIVE = 'executive';
    public const COURT = 'court';
    public const DEPARTMENTS = 'departments';
    public const ELECTION_BOARD = 'election_board';

    /** The order of opening. Departments need the executive, so the executive is before them. */
    public const ORDER = [self::COUNCIL, self::COMMITTEES, self::EXECUTIVE, self::COURT, self::DEPARTMENTS, self::ELECTION_BOARD];

    /** The setting of each breakpoint. The council has none: it starts with the first resident. */
    public const SETTINGS = [
        self::COMMITTEES => 'breakpoint_committees',
        self::EXECUTIVE => 'breakpoint_executive',
        self::COURT => 'breakpoint_court',
        self::DEPARTMENTS => 'breakpoint_departments',
        self::ELECTION_BOARD => 'breakpoint_election_board',
    ];

    /** The first numbers (confirmed residents). Sources: docs/architecture/INSTITUTION_BREAKPOINTS.md. */
    public const DEFAULTS = [
        self::COMMITTEES => 3500,
        self::EXECUTIVE => 5000,
        self::COURT => 5000,
        self::DEPARTMENTS => 8000,
        self::ELECTION_BOARD => 20000,
    ];

    /** The council starts with the first confirmed resident. No setting moves this number. */
    public const COUNCIL_FROM = 1;

    /** The smallest election board that takes over from the first board (W-1017). */
    public const BOARD_MIN_SETTING = 'election_board_min_members';
    public const BOARD_MIN_DEFAULT = 3;

    private function __construct() {}

    /**
     * The institutions a place of $residents confirmed residents has, in the order of opening.
     *
     * @param  array<string, int>  $breakpoints  institution => breakpoint; a missing one reads the default
     * @return list<string>
     */
    public static function due(int $residents, array $breakpoints = []): array
    {
        if ($residents < self::COUNCIL_FROM) {
            return [];
        }
        $out = [self::COUNCIL];
        foreach (self::SETTINGS as $institution => $_setting) {
            $at = max(1, (int) ($breakpoints[$institution] ?? self::DEFAULTS[$institution]));
            if ($residents >= $at) {
                $out[] = $institution;
            }
        }

        return array_values(array_intersect(self::ORDER, $out));
    }

    /**
     * The breakpoints of one place, read through the settings of the place and of its parents.
     *
     * @return array<string, int>
     */
    public static function of(string $jurisdictionId, SettingsResolver $settings): array
    {
        $settings->warm($jurisdictionId, array_values(self::SETTINGS));
        $out = [];
        foreach (self::SETTINGS as $institution => $setting) {
            $out[$institution] = max(1, $settings->resolveInt($jurisdictionId, $setting, self::DEFAULTS[$institution]));
        }

        return $out;
    }

    /** The smallest election board of one place. */
    public static function boardMinimum(string $jurisdictionId, SettingsResolver $settings): int
    {
        return max(1, $settings->resolveInt($jurisdictionId, self::BOARD_MIN_SETTING, self::BOARD_MIN_DEFAULT));
    }
}
