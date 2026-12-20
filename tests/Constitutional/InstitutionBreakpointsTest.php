<?php

namespace Tests\Constitutional;

use App\Services\ConstitutionalValidator;
use App\Services\Institutions\InstitutionBreakpoints as B;
use PHPUnit\Framework\TestCase;

/**
 * Operator ruling 2026-12-19, night (rubric box-settings-constitutional): "Institutions start at
 * once and scale with the real population; branches come online at population breakpoints."
 * The pure part: which institutions a place of N confirmed residents has. No database.
 */
class InstitutionBreakpointsTest extends TestCase
{
    public function test_a_place_with_no_resident_has_no_institution_and_one_resident_has_the_council(): void
    {
        $this->assertSame([], B::due(0));
        $this->assertSame([B::COUNCIL], B::due(1));
        $this->assertSame([B::COUNCIL], B::due(15));
        $this->assertSame([B::COUNCIL], B::due(3499));
    }

    public function test_each_institution_opens_at_its_default_breakpoint_in_the_order_of_opening(): void
    {
        $this->assertSame([B::COUNCIL, B::COMMITTEES], B::due(3500));
        $this->assertSame([B::COUNCIL, B::COMMITTEES, B::EXECUTIVE, B::COURT], B::due(5000));
        $this->assertSame([B::COUNCIL, B::COMMITTEES, B::EXECUTIVE, B::COURT, B::DEPARTMENTS], B::due(8000));
        $this->assertSame(B::ORDER, B::due(20000));
        $this->assertSame(B::ORDER, B::due(8_000_000_000));
    }

    public function test_a_changed_breakpoint_changes_the_outcome_and_the_executive_is_before_the_departments(): void
    {
        $this->assertSame([B::COUNCIL, B::EXECUTIVE], B::due(10, [B::EXECUTIVE => 10]));
        $this->assertSame([B::COUNCIL, B::EXECUTIVE, B::DEPARTMENTS], B::due(10, [B::DEPARTMENTS => 2, B::EXECUTIVE => 10]));
        // A value below 1 reads as 1: no breakpoint opens an institution in a place with no resident.
        $this->assertSame([], B::due(0, [B::COURT => 0]));
        $this->assertContains(B::COURT, B::due(1, [B::COURT => 0]));
    }

    public function test_every_breakpoint_is_an_amendable_setting_with_bounds_that_hold_its_default(): void
    {
        foreach (B::SETTINGS as $institution => $key) {
            $bounds = ConstitutionalValidator::SETTING_BOUNDS[$key];
            $this->assertSame(1, $bounds['min']);
            $this->assertGreaterThanOrEqual(B::DEFAULTS[$institution], $bounds['max']);
        }
        $board = ConstitutionalValidator::SETTING_BOUNDS[B::BOARD_MIN_SETTING];
        $this->assertSame(3, $board['min']);
        $this->assertSame(3, B::BOARD_MIN_DEFAULT);
        $this->assertSame(array_keys(B::SETTINGS), array_keys(B::DEFAULTS));
    }
}
