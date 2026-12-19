<?php

namespace Tests\Constitutional;

use App\Services\Judiciary\DoubleJeopardyClaims;
use App\Services\Judiciary\JudgmentVotes;
use App\Services\Judiciary\PanelService;
use App\Services\Judiciary\PanelSizing;
use Tests\TestCase;

/**
 * CONSTITUTIONAL PIN, Art. IV §4. Operator ruling 2026-12-19, typed (rubric panel-odd): a panel
 * is always odd in number and holds at least three judges. An even panel never votes.
 *
 * Two parts, both without a database:
 *   1. the size of a panel, for each severity, over courts of 5 to 12 seated judges;
 *   2. each vote of a panel (the judgment, a double jeopardy claim) first makes the panel full
 *      through PanelService::assertFull. That method fills an open seat from the other judges of
 *      the court, or it refuses the vote. The behaviour is tested in
 *      Tests\Unit\CourtEveningRulingsTest.
 */
class PanelAlwaysOddTest extends TestCase
{
    public function test_a_panel_is_odd_and_at_least_three_for_each_severity_over_courts_of_five_to_twelve(): void
    {
        foreach (range(5, 12) as $seated) {
            foreach (['minor', 'moderate', 'serious', 'constitutional_major'] as $severity) {
                $got = PanelSizing::sizeFor($severity, $seated);

                $this->assertSame(1, $got['size'] % 2, "A panel for a {$severity} case over {$seated} judges is odd.");
                $this->assertGreaterThanOrEqual(3, $got['size'], "A panel for a {$severity} case over {$seated} judges holds at least three.");
                $this->assertLessThanOrEqual($seated, $got['size']);
            }

            // The full court: every judge when the court is odd, one fewer when it is even.
            $full = PanelSizing::sizeFor('constitutional_major', $seated);
            $this->assertTrue($full['en_banc']);
            $this->assertSame($seated % 2 === 1 ? $seated : $seated - 1, $full['size'], "The full court of {$seated} judges sits as an odd panel.");
        }
    }

    public function test_each_vote_of_a_panel_first_makes_the_panel_full(): void
    {
        foreach ([JudgmentVotes::class, DoubleJeopardyClaims::class] as $class) {
            $cast = new \ReflectionMethod($class, 'cast');
            $lines = array_slice(file((string) $cast->getFileName()), $cast->getStartLine() - 1, $cast->getEndLine() - $cast->getStartLine() + 1);
            $body = implode('', $lines);

            $full = strpos($body, 'assertFull($case)');
            $write = strpos($body, '::create(');
            $this->assertNotFalse($full, "{$class}::cast makes the panel full.");
            $this->assertNotFalse($write);
            $this->assertLessThan($write, $full, "{$class}::cast makes the panel full before it records a vote.");
        }

        $this->assertTrue(method_exists(PanelService::class, 'assertFull'));
        $this->assertTrue(method_exists(PanelService::class, 'fillVacancies'));
    }
}
