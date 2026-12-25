<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CourtCase;
use App\Services\ConstitutionalValidator;
use App\Services\SettingsResolver;
use Illuminate\Support\Carbon;

/**
 * Operator ruling 2026-12-19 (rubric appeal-time-limit, row W-0982): "the appeals rules would be
 * something to have a setting about instead of an arbitrary number."
 *
 * The time to appeal a closed case is the amendable setting `appeal_period_days`. The code holds
 * no number of days. With no value in force (empty, or 0) there is no limit: that is the default.
 * A legislature sets a limit, or takes it away again with 0, through the setting-change act; the
 * range is ConstitutionalValidator::SETTING_BOUNDS.
 *
 * Operator ruling 2026-12-19, night (rubric appeal-period-shortest, row W-1006): no limit stays
 * the default, and a limit that is set is 7 days or more. The validator refuses 1 to 6. A value
 * of 1 to 6 that a place set before the ruling reads as the shortest period.
 *
 * The period counts from the day the case closed (cases.closed_at). A decided or sentenced case
 * that is not closed yet has no last day: its court has not finished. The last day is derived at
 * read time; no case row holds it.
 */
class AppealPeriod
{
    public const SETTING = 'appeal_period_days';

    public function __construct(private readonly SettingsResolver $settings) {}

    /** The shortest limit a legislature can set, in days. The number lives in the bounds. */
    public static function shortestDays(): int
    {
        return (int) ConstitutionalValidator::SETTING_BOUNDS[self::SETTING]['shortest'];
    }

    /** The days in force for the place of the case, or null when there is no limit. */
    public function daysFor(CourtCase $case): ?int
    {
        $value = $this->settings->resolve((string) $case->jurisdiction_id, self::SETTING);
        $days = $value === null ? 0 : (int) $value;

        return $days > 0 ? max($days, self::shortestDays()) : null;
    }

    /** The last day a party may appeal this case, or null when no limit applies to it. */
    public function lastDay(CourtCase $case): ?Carbon
    {
        if ($case->status !== CourtCase::STATUS_CLOSED || $case->closed_at === null) {
            return null;
        }

        $days = $this->daysFor($case);

        return $days === null ? null : Carbon::parse($case->closed_at)->copy()->addDays($days)->endOfDay();
    }

    /** True when the last day to appeal this case has passed. */
    public function hasEnded(CourtCase $case): bool
    {
        $last = $this->lastDay($case);

        return $last !== null && now()->greaterThan($last);
    }

    /** Refuses an appeal filed after the last day, with the value in force. */
    public function assertOpen(CourtCase $case): void
    {
        if (! $this->hasEnded($case)) {
            return;
        }

        throw new ConstitutionalViolation(
            trans_choice('{1} The time to appeal this case has ended. The appeal period in force is :days day from the day the case closed. The last day was :date.|[2,*] The time to appeal this case has ended. The appeal period in force is :days days from the day the case closed. The last day was :date.', (int) $this->daysFor($case), [
                'days' => (int) $this->daysFor($case),
                'date' => $this->lastDay($case)->toDateString(),
            ]),
            'Art. II §8'
        );
    }
}
