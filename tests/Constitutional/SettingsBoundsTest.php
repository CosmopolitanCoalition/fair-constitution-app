<?php

namespace Tests\Constitutional;

use App\Domain\Engine\ConstitutionalViolation;
use App\Services\ConstitutionalValidator;
use Tests\TestCase;

/**
 * CONSTITUTIONAL PIN — the hardened bounds registry
 * (ConstitutionalValidator::SETTING_BOUNDS) and the F-LEG-031 setting-change
 * check: in-range values pass, out-of-range and non-amendable keys are
 * rejected PRE-COMMIT with their constitutional citation.
 *
 * DB-free (established posture) — checkSettingChange is pure validation.
 * The rejected=true chain entry for engine rejections is exercised by the
 * live-stack audit verification, not here.
 *
 * If an edit to ConstitutionalValidator breaks these tests, that edit is a
 * constitutional violation — fix the edit, never the test.
 */
class SettingsBoundsTest extends TestCase
{
    private ConstitutionalValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new ConstitutionalValidator();
    }

    private function change(string $key, mixed $value, array $extra = []): void
    {
        $this->validator->checkSettingChange(array_merge([
            'setting_key' => $key,
            'value'       => $value,
        ], $extra));
    }

    // ─── Registry shape ──────────────────────────────────────────────────

    public function test_every_amendable_setting_from_the_constitution_is_bounded(): void
    {
        // The CLAUDE.md amendable-settings table, pinned. Growing this list
        // requires constitutional review; shrinking it never happens.
        $expected = [
            'election_interval_months',
            'voting_method',
            'special_election_min_days',
            'special_election_max_days',
            'legislature_min_seats',
            'legislature_max_seats',
            'legislature_sizing_law',
            'supermajority_numerator',
            'supermajority_denominator',
            'max_days_between_meetings',
            // Operator ruling floor-vote-closing (2026-12-19): a floor vote closes at a set
            // time, which the legislature may change in its rules.
            'floor_vote_hours',
            'emergency_powers_max_days',
            'civil_appointment_years',
            'judicial_appointment_years',
            'judiciary_min_judges_per_race',
            'judiciary_is_elected',
            'worker_rep_min_employees',
            'worker_rep_parity_employees',
            // Wave 6 item 7 (commit 563c48996, 2026-09-06, built under the
            // operator rulings of 2026-09-05; commit text: "settings keys
            // registered (type_b_seats_per_child, critical_population_threshold,
            // activation_tier_*)"). The Type B key is the setting the operator's
            // Bicameral Support ruling of 2026-07-26 names in CLAUDE.md
            // ("setting `type_b_seats_per_child`, default 5"; the ladder steps
            // 5 to 2, so the floor is 2). The other six are the activation
            // keys the same wave made reachable by F-LEG-031. The pin was not
            // extended in that commit; it is extended here (2026-12-18), with
            // the bounds asserted in the test below.
            'type_b_seats_per_child',
            'critical_population_threshold',
            'activation_tier_enabled',
            'activation_tier_k',
            'activation_tier_exponent',
            'activation_tier_floor',
            'activation_tier_cap',
            'residency_confirmation_days',
            // Work row W-1069 (desk, 2026-12-20, rubric residency-who-verifies): the verified residents
            // who vouch for a person before the person is verified. 1 to 20, default 2.
            'residency_vouchers_required',
            // Operator ruling mesh-handback-unreachable (2026-12-19, night): the wait for a node
            // that does not answer. A standing government of the community sets it for its place.
            'mesh_unreachable_wait_days',
            'initiative_petition_threshold_pct',
            // Phase B (WI-B4) — open-ballot phase settings (migration B-12):
            'finalist_multiplier',
            'ranked_window_days',
            'approval_min_days',
            // Operator ruling 2026-12-19 (rubric bill-readings): "add that" (readings in the
            // flow of a bill). The number of readings is amendable, 1 to 3, default 3.
            'bill_readings',
            // Operator ruling 2026-12-19 (rubric appeal-time-limit): "the appeals rules would be
            // something to have a setting about instead of an arbitrary number." 0 = no limit.
            'appeal_period_days',
            // Operator rulings 2026-12-19, night. vote-closing-committee-board: "you have to eventually
            // end the vote at some point." speaker-early-close: "A legislature may vote to change that
            // power." waiting-question-timer: a set number of days, and a significant minority.
            'body_vote_hours',
            'speaker_open_vote_power',
            'waiting_question_days',
            'waiting_question_minority_pct',
            // Work row W-1059 (desk, 2026-12-20): a jury with no time from the judge takes a default
            // number of days, so a silent juror always has a time. 1 to 365, default 7.
            'jury_vote_default_days',
            // Operator ruling 2026-12-19, night (rubric box-settings-constitutional): "All four are
            // constitutional questions. Institutions start at once and scale with the real population;
            // branches come online at population breakpoints." The five breakpoints and the smallest
            // election board are amendable settings.
            'breakpoint_committees',
            'breakpoint_executive',
            'breakpoint_court',
            'breakpoint_departments',
            'breakpoint_election_board',
            'election_board_min_members',
            // Phase L (slice L-1) — the monetary levers, added under
            // constitutional review per this test's own instruction.
            // Rationale: the nine economy columns setup-wizard-v2 shipped were
            // collected at founding and then unreachable — absent from these
            // bounds, so checkSettingChange rejected any F-LEG-031 bill
            // targeting them; absent from DUAL_DOOR_KEYS; and absent from the
            // settings register, so no screen showed them after setup. A
            // founder authored a currency and a stipend that no legislature
            // could ever amend. These entries make monetary policy a
            // legislative lever, which is what Art. V §5 requires of it.
            // All are [POLICY] — the Template mandates no stipend and sets no
            // rate; the citations record the clause that AUTHORISES the lever
            // (Art. II §9 Treasury, Art. V §5 currency), never one that
            // requires the payment.
            'stipend_enabled',
            'stipend_funding_source',
            'civic_stipend_floor',
            'stipend_bump_cap',
            'pay_node_operator',
            'pay_social_moderator',
            'pay_office_holder',
            'stipend_interval',
            'stipend_period_days',
            'issuance_rate_bps',
            'inflation_target_bps',
        ];

        $this->assertSame($expected, array_keys(ConstitutionalValidator::SETTING_BOUNDS));
    }

    public function test_every_bound_carries_its_constitutional_citation(): void
    {
        foreach (ConstitutionalValidator::SETTING_BOUNDS as $key => $bounds) {
            $this->assertArrayHasKey('citation', $bounds, "{$key} has no citation");
            $this->assertNotSame('', $bounds['citation'], "{$key} has an empty citation");
            $this->assertTrue(
                isset($bounds['allowed']) || (isset($bounds['min']) && isset($bounds['max'])),
                "{$key} has neither a whitelist nor min/max bounds"
            );
        }
    }

    // ─── In-range accepted ───────────────────────────────────────────────

    public function test_in_range_values_are_accepted(): void
    {
        $this->change('residency_confirmation_days', 30);
        $this->change('election_interval_months', 60);
        $this->change('legislature_min_seats', 5);
        $this->change('legislature_max_seats', 9);
        $this->change('emergency_powers_max_days', 90);
        $this->change('max_days_between_meetings', 90);
        $this->change('voting_method', 'stv_droop');
        // judiciary_is_elected is a DUAL_DOOR_KEYS setting (Art. IV §3 — Phase E
        // lands the constituent-consent gate the validator reserved): it passes
        // the bounds check only WITH the constituent-consent flag (Door 2a).
        $this->change('judiciary_is_elected', false, ['requires_constituent_consent' => true]);
        $this->change('initiative_petition_threshold_pct', 5.00);
        // Phase B defaults (B-12) are in range by construction.
        $this->change('finalist_multiplier', 3);
        $this->change('ranked_window_days', 14);
        $this->change('approval_min_days', 30);

        $this->expectNotToPerformAssertions();
    }

    /** Operator rulings 2026-12-19, night: the four settings of votes and bodies, each inside its range. */
    public function test_the_settings_of_votes_and_bodies_are_bounded(): void
    {
        $this->assertSame(72, \App\Services\ChamberVoteService::BODY_CLOSING_DEFAULT_HOURS);
        $this->assertSame(30, \App\Services\SessionService::WAITING_DEFAULT_DAYS);
        $this->assertSame(20, \App\Services\SessionService::WAITING_DEFAULT_MINORITY_PCT);
        $ranges = ['body_vote_hours' => [1, 720], 'speaker_open_vote_power' => [0, 2], 'waiting_question_days' => [1, 365], 'waiting_question_minority_pct' => [1, 50]];

        foreach ($ranges as $key => [$min, $max]) {
            $this->change($key, $min);
            $this->change($key, $max);
            foreach ([$min - 1, $max + 1] as $value) {
                try {
                    $this->change($key, $value);
                    $this->fail("{$key}={$value} was accepted");
                } catch (ConstitutionalViolation $e) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    /** Work row W-1069: the vouchers that verify a resident, one to twenty, default two. */
    public function test_the_number_of_vouchers_is_bounded(): void
    {
        $this->assertSame(2, \App\Services\Residency\ResidentVerification::DEFAULT_VOUCHERS);
        $this->change('residency_vouchers_required', 1);
        $this->change('residency_vouchers_required', 20);

        foreach ([0, 21] as $value) {
            try {
                $this->change('residency_vouchers_required', $value);
                $this->fail("residency_vouchers_required={$value} was accepted");
            } catch (ConstitutionalViolation $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Work row W-1059: the default days for the vote of a jury, one day to one year, default seven. */
    public function test_the_default_time_of_a_jury_is_bounded(): void
    {
        $this->assertSame(7, \App\Services\Judiciary\JuryVotes::DEFAULT_DAYS);
        $this->change('jury_vote_default_days', 1);
        $this->change('jury_vote_default_days', 365);

        foreach ([0, 366] as $value) {
            try {
                $this->change('jury_vote_default_days', $value);
                $this->fail("jury_vote_default_days={$value} was accepted");
            } catch (ConstitutionalViolation $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Operator ruling 2026-12-19, night (rubric box-settings-constitutional): the breakpoints and the smallest board. */
    public function test_the_institution_breakpoints_and_the_smallest_election_board_are_bounded(): void
    {
        $this->assertSame(3, \App\Services\Institutions\InstitutionBreakpoints::BOARD_MIN_DEFAULT);
        foreach (\App\Services\Institutions\InstitutionBreakpoints::SETTINGS as $institution => $key) {
            $default = \App\Services\Institutions\InstitutionBreakpoints::DEFAULTS[$institution];
            $this->change($key, 1);
            $this->change($key, $default);
            $this->change($key, 1000000);
            foreach ([0, 1000001] as $value) {
                try {
                    $this->change($key, $value);
                    $this->fail("{$key}={$value} was accepted");
                } catch (ConstitutionalViolation $e) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        $this->change('election_board_min_members', 3);
        $this->change('election_board_min_members', 5);
        $this->change('election_board_min_members', 99);
        foreach ([2, 100] as $value) {
            try {
                $this->change('election_board_min_members', $value);
                $this->fail("election_board_min_members={$value} was accepted");
            } catch (ConstitutionalViolation $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Operator ruling 2026-12-19 (rubric bill-readings): one to three readings, default three. */
    public function test_the_number_of_bill_readings_is_bounded(): void
    {
        $this->assertSame(3, \App\Services\Legislature\BillReadings::DEFAULT);
        $this->change('bill_readings', 1);
        $this->change('bill_readings', 3);

        foreach ([0, 4] as $value) {
            try {
                $this->change('bill_readings', $value);
                $this->fail("bill_readings={$value} was accepted");
            } catch (ConstitutionalViolation $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Operator ruling 2026-12-19 (rubric appeal-time-limit): no limit (0) up to ten years.
     * Operator ruling 2026-12-19, night (rubric appeal-period-shortest, row W-1006): a limit
     * that is set is 7 days or more; 0 (no limit) stays lawful.
     */
    public function test_the_time_to_appeal_is_bounded(): void
    {
        $this->change('appeal_period_days', 0);
        $this->change('appeal_period_days', 7);
        $this->change('appeal_period_days', 30);
        $this->change('appeal_period_days', 3650);
        self::assertSame(7, ConstitutionalValidator::SETTING_BOUNDS['appeal_period_days']['shortest']);

        try {
            $this->change('appeal_period_days', 6);
            $this->fail('appeal_period_days=6 was accepted');
        } catch (ConstitutionalViolation $e) {
            self::assertStringContainsString('too short', $e->getMessage());
            self::assertStringContainsString('from 7 to 3650', $e->getMessage());
        }

        foreach ([-1, 1, 6, 3651] as $value) {
            try {
                $this->change('appeal_period_days', $value);
                $this->fail("appeal_period_days={$value} was accepted");
            } catch (ConstitutionalViolation $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_wave_6_structural_settings_are_bounded(): void
    {
        // The Type B ladder steps 5 to 2 and never below 2; 9 is the hardened ceiling.
        $this->change('type_b_seats_per_child', 2);
        $this->change('type_b_seats_per_child', 9);

        foreach ([
            ['type_b_seats_per_child', 1],
            ['type_b_seats_per_child', 10],
            ['critical_population_threshold', 0],
            ['activation_tier_enabled', 2],
            ['activation_tier_k', 0],
            ['activation_tier_exponent', 11],
            ['activation_tier_floor', 0],
            ['activation_tier_cap', 0],
        ] as [$key, $value]) {
            try {
                $this->change($key, $value);
                $this->fail("{$key}={$value} was accepted");
            } catch (ConstitutionalViolation $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_phase_b_election_settings_are_bounded(): void
    {
        foreach ([
            ['finalist_multiplier', 0],   // X must be ≥ seats (multiplier ≥ 1)
            ['finalist_multiplier', 11],
            ['ranked_window_days', 0],
            ['ranked_window_days', 61],
            ['approval_min_days', 0],
            ['approval_min_days', 366],
        ] as [$key, $value]) {
            try {
                $this->change($key, $value);
                $this->fail("{$key} = {$value} must be rejected");
            } catch (ConstitutionalViolation $e) {
                $this->assertSame('Art. II §2 · as implemented', $e->citation);
            }
        }
    }

    // ─── Hardened ceilings/floors rejected with citation ─────────────────

    public function test_legislature_seat_band_is_hardened_at_5_and_9(): void
    {
        foreach ([
            ['legislature_min_seats', 4],   // below the constitutional floor
            ['legislature_min_seats', 10],
            ['legislature_max_seats', 10],  // above the constitutional ceiling
            ['legislature_max_seats', 4],
        ] as [$key, $value]) {
            try {
                $this->change($key, $value);
                $this->fail("{$key} = {$value} must be rejected (Art. II §2)");
            } catch (ConstitutionalViolation $e) {
                $this->assertSame('Art. II §2', $e->citation);
            }
        }
    }

    public function test_emergency_powers_ceiling_is_90_days(): void
    {
        try {
            $this->change('emergency_powers_max_days', 91);
            $this->fail('91 emergency days must be rejected (Art. II §7)');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. II §7', $e->citation);
        }
    }

    public function test_meeting_interval_ceiling_is_90_days(): void
    {
        $this->expectException(ConstitutionalViolation::class);
        $this->change('max_days_between_meetings', 91);
    }

    public function test_voting_method_ratchet_rejects_less_proportional_methods(): void
    {
        foreach (['fptp', 'plurality', 'borda', ''] as $method) {
            try {
                $this->change('voting_method', $method);
                $this->fail("voting_method '{$method}' must be rejected (Art. II §2)");
            } catch (ConstitutionalViolation $e) {
                $this->assertSame('Art. II §2', $e->citation);
            }
        }
    }

    // ─── Phase L — the monetary levers ───────────────────────────────────

    /**
     * Art. V §5 · the anti-self-dealing rail. Every monetary lever is
     * dual-door: the people who receive a stipend overlap the legislators who
     * set it, so Door 1 alone would let a chamber vote itself a raise.
     */
    public function test_every_monetary_lever_is_dual_door(): void
    {
        foreach (ConstitutionalValidator::MONETARY_KEYS as $key) {
            $this->assertContains(
                $key,
                ConstitutionalValidator::DUAL_DOOR_KEYS,
                "{$key} is a monetary lever and must require constituent consent"
            );
            $this->assertArrayHasKey(
                $key,
                ConstitutionalValidator::SETTING_BOUNDS,
                "{$key} must be bounded, or checkSettingChange rejects it as non-amendable"
            );
        }
    }

    public function test_a_monetary_lever_cannot_be_amended_by_one_chamber_alone(): void
    {
        try {
            $this->change('civic_stipend_floor', 75);
            $this->fail('a monetary lever must not pass through Door 1 alone (Art. IV §3)');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. IV §3', $e->citation);
        }

        // With the constituent door flagged, the same change is lawful.
        $this->change('civic_stipend_floor', 75, ['requires_constituent_consent' => true]);
    }

    /**
     * The cross-field rule the setup wizard never had: the field it labels
     * "max stacked" bounded nothing, so a founder could set a cap of 20 and a
     * per-role pay of 500.
     */
    public function test_a_role_differential_may_not_exceed_the_stipend_bump_cap(): void
    {
        $consent = ['requires_constituent_consent' => true];

        // Raising one role above the cap is rejected.
        try {
            $this->change('pay_office_holder', 500, $consent + ['stipend_bump_cap' => 20]);
            $this->fail('a role differential above the cap must be rejected');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('stipend bump cap', $e->getMessage());
        }

        // Lowering the cap below a standing differential is rejected from the
        // other side — the rule is symmetric, not a one-way check.
        try {
            $this->change('stipend_bump_cap', 3, $consent);
            $this->fail('a cap below a standing differential must be rejected');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('stipend bump cap', $e->getMessage());
        }

        // At or under the cap is lawful.
        $this->change('pay_office_holder', 20, $consent + ['stipend_bump_cap' => 20]);
        $this->change('stipend_bump_cap', 50, $consent);
    }

    public function test_monetary_bounds_reject_out_of_range_values(): void
    {
        $consent = ['requires_constituent_consent' => true];

        foreach ([
            ['civic_stipend_floor', -1],
            ['stipend_period_days', 0],
            ['stipend_period_days', 366],
            ['issuance_rate_bps', 10001],
            ['inflation_target_bps', -1],
        ] as [$key, $value]) {
            try {
                $this->change($key, $value, $consent);
                $this->fail("{$key} = {$value} must be out of range");
            } catch (ConstitutionalViolation $e) {
                $this->assertNotSame('', $e->citation);
            }
        }

        foreach ([
            ['stipend_funding_source', 'borrowed'],
            ['stipend_interval', 'hourly'],
        ] as [$key, $value]) {
            try {
                $this->change($key, $value, $consent);
                $this->fail("{$key} = {$value} must not be permitted");
            } catch (ConstitutionalViolation $e) {
                $this->assertNotSame('', $e->citation);
            }
        }

        // The two funding sources the design ships are both lawful.
        $this->change('stipend_funding_source', 'minted', $consent);
        $this->change('stipend_funding_source', 'treasury_draw', $consent);
    }

    /**
     * The currency's IDENTITY is not a lever — it changes through F-LEG-040
     * (root-only), never F-LEG-031. Free text has neither a whitelist nor a
     * numeric range, and every bounded key must carry one.
     */
    public function test_currency_identity_is_not_an_amendable_setting(): void
    {
        foreach (['currency_name', 'currency_code', 'currency_symbol'] as $key) {
            try {
                $this->change($key, 'Doubloon', ['requires_constituent_consent' => true]);
                $this->fail("{$key} must not be amendable through F-LEG-031");
            } catch (ConstitutionalViolation $e) {
                $this->assertSame('Art. VII', $e->citation);
            }
        }
    }

    // ─── Non-amendable keys rejected outright ────────────────────────────

    public function test_unknown_or_hardened_keys_are_not_amendable(): void
    {
        foreach (['ballot_secrecy', 'cgc_intellectual_property', 'quorum_formula', 'nonsense_key'] as $key) {
            try {
                $this->change($key, 1);
                $this->fail("{$key} must not be amendable");
            } catch (ConstitutionalViolation $e) {
                $this->assertSame('Art. VII', $e->citation);
            }
        }
    }

    public function test_missing_setting_key_is_rejected(): void
    {
        $this->expectException(ConstitutionalViolation::class);
        $this->validator->checkSettingChange(['value' => 30]);
    }

    public function test_non_numeric_value_for_numeric_bound_is_rejected(): void
    {
        $this->expectException(ConstitutionalViolation::class);
        $this->change('residency_confirmation_days', 'thirty');
    }

    // ─── Supermajority fraction guard (Art. VII) ─────────────────────────

    public function test_supermajority_fraction_must_exceed_one_half(): void
    {
        // 1/2 exactly: not a supermajority.
        try {
            $this->change('supermajority_numerator', 1, ['supermajority_denominator' => 2]);
            $this->fail('1/2 must be rejected (Art. VII)');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. VII', $e->citation);
        }

        // Greater than 1: impossible fraction.
        $this->expectException(ConstitutionalViolation::class);
        $this->change('supermajority_numerator', 4, ['supermajority_denominator' => 3]);
    }

    public function test_constitutional_two_thirds_fraction_is_accepted(): void
    {
        $this->change('supermajority_numerator', 2, ['supermajority_denominator' => 3]);
        $this->change('supermajority_denominator', 3, ['supermajority_numerator' => 2]);
        // 3/4 — stricter than 2/3 is permissible.
        $this->change('supermajority_numerator', 3, ['supermajority_denominator' => 4]);

        $this->expectNotToPerformAssertions();
    }
}
