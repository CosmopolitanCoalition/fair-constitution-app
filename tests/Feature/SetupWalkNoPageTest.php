<?php

namespace Tests\Feature;

use App\Support\SetupContext;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use Tests\TestCase;

/**
 * The two-box test of 2026-12-18 found the real walk of a satellite owner led to a 404: S1.5 gave
 * next_url /setup/walk/S2.1, and S2.1, S2.2 and S3.1 are steps of the list with no page of their own.
 * The walk now gives such a step its card at /setup/stage/{id}, the address the Finish setting up
 * card gives it. This test reads the real step list (resources/js/registry/setupSteps.json) and
 * needs no database.
 */
class SetupWalkNoPageTest extends TestCase
{
    public function test_every_link_of_the_real_walk_leads_to_a_page_or_a_card(): void
    {
        foreach (['owner_full', 'satellite', 'invited', 'household_adult'] as $variant) {
            $ctx = SetupContext::forVariant($variant);
            $ids = SetupSteps::visible($ctx, 'setup');
            $this->assertNotSame([], $ids, $variant);
            foreach ($ids as $id) {
                foreach ([SetupRun::REAL, SetupRun::AGAIN] as $mode) {
                    $props = SetupRun::props($mode, $id, $ctx);
                    foreach (['next_url', 'back_url'] as $key) {
                        $url = $props[$key];
                        if ($url === null || $url === SetupRun::DONE_URL) {
                            continue;
                        }
                        $path = strtok((string) $url, '?');
                        if (str_starts_with($path, SetupRun::STEP_PATH)) {
                            $to = substr($path, strlen(SetupRun::STEP_PATH));
                            $this->assertTrue(SetupSteps::hasPage($to), "$variant $mode $id $key leads to $url, a step with no page");
                        } else {
                            $this->assertStringStartsWith(SetupRun::CARD_PATH, $path, "$variant $mode $id $key");
                            $this->assertFalse(SetupSteps::hasPage(substr($path, strlen(SetupRun::CARD_PATH))), "$variant $mode $id $key");
                        }
                    }
                }
            }
        }
    }

    public function test_the_satellite_walk_after_s1_5_opens_the_card_of_s2_1(): void
    {
        $ctx = SetupContext::forVariant('satellite');
        $this->assertNotNull(SetupSteps::find('S2.1'));
        $this->assertFalse(SetupSteps::hasPage('S2.1'));
        $this->assertTrue(SetupSteps::hasPage('S1.5'));
        $this->assertSame('S2.1', SetupSteps::next('S1.5', $ctx));
        $this->assertSame('/setup/stage/S2.1', SetupRun::props(SetupRun::REAL, 'S1.5', $ctx)['next_url']);
    }
}
