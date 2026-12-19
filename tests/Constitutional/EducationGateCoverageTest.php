<?php

namespace Tests\Constitutional;

use App\Domain\Forms\FormRegistry;
use App\Services\Education\TrainingGateService;
use Tests\TestCase;

/**
 * THE GATE LIST IS COMPLETE (operator ruling A5: "acquiring is free, acting asks").
 *
 * The training gate is a list of form ids (config cga.education.gated_forms). A form added
 * later is open to an untrained role holder until somebody adds it. F-LEG-037, F-LEG-038 and
 * F-LEG-039 were open that way. This test closes the hole: every registered form has a recorded
 * answer. The form is gated, or its family is never gated, or the form is in `ungated_forms`
 * with a reason.
 *
 * A new form fails this test until its author decides by the rule in config/cga/education.php.
 * This test checks that an answer exists. It does not weaken a rule: EducationNoGateTest still
 * pins the forms that may never be gated.
 */
class EducationGateCoverageTest extends TestCase
{
    public function test_every_registered_form_is_gated_or_has_a_recorded_reason(): void
    {
        $gated = config('cga.education.gated_forms');
        $families = config('cga.education.ungated_families');
        $ungated = config('cga.education.ungated_forms');
        $this->assertNotEmpty($gated);
        $this->assertNotEmpty($families);
        $this->assertNotEmpty($ungated);

        foreach (array_keys(FormRegistry::FORMS) as $form) {
            $family = substr($form, 0, 5);
            $answers = (int) isset($gated[$form]) + (int) isset($families[$family]) + (int) isset($ungated[$form]);

            $this->assertSame(1, $answers, $answers === 0
                ? "{$form} has no answer for the training gate. Read the rule in config/cga/education.php. "
                    .'Add the form to gated_forms when it is an act of a role. Otherwise add it to ungated_forms with the reason.'
                : "{$form} has more than one answer for the training gate. Keep one.");
        }
    }

    public function test_every_entry_names_a_registered_form_and_a_reason(): void
    {
        foreach (config('cga.education.ungated_forms') as $form => $reason) {
            $this->assertArrayHasKey($form, FormRegistry::FORMS, "{$form} is in ungated_forms but is not a registered form.");
            $this->assertIsString($reason);
            $this->assertNotSame('', trim($reason), "{$form} is in ungated_forms with no reason.");
        }
        foreach (config('cga.education.gated_forms') as $form => $track) {
            $this->assertArrayHasKey($form, FormRegistry::FORMS, "{$form} is in gated_forms but is not a registered form.");
        }
        $prefixes = array_unique(array_map(fn (string $f) => substr($f, 0, 5), array_keys(FormRegistry::FORMS)));
        foreach (config('cga.education.ungated_families') as $family => $reason) {
            $this->assertContains($family, $prefixes, "{$family} is in ungated_families but no registered form has that prefix.");
            $this->assertNotSame('', trim((string) $reason), "{$family} is in ungated_families with no reason.");
        }
    }

    /** A family that is never gated answers "no track" at the service for each of its forms. */
    public function test_no_form_of_an_ungated_family_or_list_resolves_a_track(): void
    {
        $gate = new TrainingGateService;
        $families = config('cga.education.ungated_families');
        $ungated = config('cga.education.ungated_forms');

        foreach (array_keys(FormRegistry::FORMS) as $form) {
            if (isset($families[substr($form, 0, 5)]) || isset($ungated[$form])) {
                $this->assertNull($gate->trackFor($form), "{$form} is recorded as never gated but the gate resolves a track for it.");
            } else {
                $this->assertNotNull($gate->trackFor($form), "{$form} is recorded as gated but the gate resolves no track for it.");
            }
        }
    }

    /** The forms the role guides found open: the nomination pair and the budget act. */
    public function test_the_judicial_nomination_forms_and_the_budget_act_ask_for_the_legislature_training(): void
    {
        $gate = new TrainingGateService;
        foreach (['F-LEG-037', 'F-LEG-038', 'F-LEG-039'] as $form) {
            $this->assertSame('legislature', $gate->trackFor($form));
        }
    }
}
