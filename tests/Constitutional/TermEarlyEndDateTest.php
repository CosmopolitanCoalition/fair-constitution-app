<?php

namespace Tests\Constitutional;

use App\Services\CertificationService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Operator ruling 2026-12-19 (rubric term-early-end-date): "Yes, it is for the remainder of
 * the term. And then that term would reset with the rest of the terms."
 *
 *   1. A term that ends early keeps its planned end date. Each writer that ends a term early
 *      (a vacated legislature seat, a removed judge, a removed governor, a dissolved court, a
 *      closed account) moves the STATUS of the term row and writes no end date.
 *   2. The replacement in a legislature seat serves the remainder: its term ends on the planned
 *      end date of the seat it fills, whatever the day it is seated. The next general election
 *      then gives every seat one new window (TermLockstepTest holds the window math).
 *
 * The seated case on real rows is in tests/Feature/MemberWinsSecondSeatTest.php (the ended term
 * keeps 2030-06-01; the new term ends 2030-06-01).
 */
class TermEarlyEndDateTest extends TestCase
{
    /** file => the term status it writes when a term ends early */
    private const EARLY_END_WRITERS = [
        'app/Services/VacancyService.php' => 'Term::STATUS_VACATED',                     // legislature seat
        'app/Services/Legislature/OversightService.php' => 'Term::STATUS_REMOVED',       // judicial seat, removal
        'app/Services/Judiciary/CourtDissolutionService.php' => 'Term::STATUS_VACATED',  // judicial seat, court dissolved
        'app/Services/Executive/BoardGovernorService.php' => 'Term::STATUS_REMOVED',     // board seat, governor removed
        'app/Services/Account/AccountClose.php' => 'Term::STATUS_VACATED',               // board seat, account closed
    ];

    private function source(string $relative): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/'.$relative);
    }

    public function test_every_early_end_moves_the_status_and_keeps_the_planned_end_date(): void
    {
        foreach (self::EARLY_END_WRITERS as $file => $status) {
            $source = $this->source($file);
            $this->assertStringContainsString($status, $source, $file.' ends a term early by its status');
            // The write-shaped key of the end date is in none of them: they hold no way to change it.
            $this->assertSame(0, preg_match('/[\'"]ends_on[\'"]\s*=>/', $source), $file.' writes an end date');
            $this->assertSame(0, preg_match('/->\s*ends_on\s*=[^=>]/', $source), $file.' assigns an end date');
        }
    }

    public function test_the_replacement_of_a_legislature_seat_serves_the_remainder(): void
    {
        $planned = CarbonImmutable::parse('2030-06-01');
        foreach (['2026-01-15', '2028-09-30', '2030-05-31'] as $seatedOn) {
            $window = CertificationService::inheritedWindow(CarbonImmutable::parse($seatedOn), $planned);
            $this->assertSame($seatedOn, $window['starts_on']->toDateString());
            $this->assertSame('2030-06-01', $window['ends_on']->toDateString(), 'the remainder, never a new full term');
        }

        // Both replacement paths (countback, special election) take the window from the planned
        // end of the vacated seat (CertificationService::originalExpiry reads the term row first).
        $service = $this->source('app/Services/CertificationService.php');
        $this->assertSame(3, substr_count($service, 'self::inheritedWindow('));
        $this->assertSame(2, substr_count($service, '$this->originalExpiry($vacatedSeat, $legislature)'));
        $this->assertStringContainsString("Term::query()->whereKey(\$vacatedSeat->term_id)->value('ends_on')", $service);
    }
}
