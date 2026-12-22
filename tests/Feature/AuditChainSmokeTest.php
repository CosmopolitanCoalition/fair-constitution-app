<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\FormRegistry;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use Tests\TestCase;

/**
 * WI-2 smoke test — pure-logic coverage of the audit chain + engine
 * skeleton. Deliberately touches NO database:
 *
 * The phpunit 'testing' connection is sqlite :memory:, but the audit_log
 * migration is Postgres-only by design (BIGSERIAL, jsonb, plpgsql
 * append-only triggers) and the dev Postgres holds ~951k live
 * jurisdictions (RefreshDatabase is forbidden). The DB-backed paths
 * (append → verify → reject → trigger raise) are exercised against the
 * live dev database via tinker — see the WI-2 verification checklist in
 * the work-item report. What this suite pins:
 *
 *  - canonical_json determinism (recursive key sort, list order kept)
 *  - chain hash construction hash(n) = sha256(hash(n-1) || payload(n))
 *    including a simulated 5-link chain with a tampered middle link
 *  - FormRegistry: 104 canonical IDs, alias resolution, drift safety
 *  - ConstitutionalValidator: supermajority/quorum math, settings bounds
 *    (out-of-range → ConstitutionalViolation citing Art. II §2),
 *    rights.automatic guard
 */
class AuditChainSmokeTest extends TestCase
{
    // -------------------------------------------------------------------------
    // canonical_json + chain hashing
    // -------------------------------------------------------------------------

    public function test_canonical_json_sorts_keys_recursively_and_preserves_list_order(): void
    {
        $a = AuditService::canonicalJson([
            'zulu'  => ['b' => 2, 'a' => 1],
            'alpha' => [3, 1, 2], // list — order must be preserved
        ]);
        $b = AuditService::canonicalJson([
            'alpha' => [3, 1, 2],
            'zulu'  => ['a' => 1, 'b' => 2],
        ]);

        $this->assertSame($a, $b);
        $this->assertSame('{"alpha":[3,1,2],"zulu":{"a":1,"b":2}}', $a);
    }

    public function test_chain_hash_matches_reference_construction(): void
    {
        $prev      = str_repeat('0', 64);
        $canonical = AuditService::canonicalJson(['genesis' => true]);

        $this->assertSame(
            hash('sha256', $prev . $canonical),
            AuditService::chainHash($prev, $canonical)
        );
    }

    public function test_simulated_chain_breaks_at_exactly_the_tampered_link(): void
    {
        // Build a 5-link in-memory chain with the production helpers.
        $payloads = [
            ['genesis' => true],
            ['event' => 'individual.registered', 'name' => 'Ada'],
            ['event' => 'residency.declared', 'jurisdiction' => 'earth'],
            ['event' => 'setting.change_filed', 'value' => 8],
            ['event' => 'residency.verified', 'days' => 30],
        ];

        $chain = [];
        $prev  = str_repeat('0', 64);
        foreach ($payloads as $i => $payload) {
            $canonical = AuditService::canonicalJson($payload);
            $hash      = AuditService::chainHash($prev, $canonical);
            $chain[]   = ['seq' => $i + 1, 'payload' => $payload, 'prev_hash' => $prev, 'hash' => $hash];
            $prev      = $hash;
        }

        $verify = function (array $chain): true|int {
            $expectedPrev = str_repeat('0', 64);
            foreach ($chain as $row) {
                if ($row['prev_hash'] !== $expectedPrev) {
                    return $row['seq'];
                }
                $canonical = AuditService::canonicalJson($row['payload']);
                if (AuditService::chainHash($row['prev_hash'], $canonical) !== $row['hash']) {
                    return $row['seq'];
                }
                $expectedPrev = $row['hash'];
            }

            return true;
        };

        $this->assertTrue($verify($chain));

        // Tamper with link 3's payload — verification must report seq 3.
        $tampered = $chain;
        $tampered[2]['payload']['jurisdiction'] = 'mars';
        $this->assertSame(3, $verify($tampered));

        // Rejected entries are ordinary links: flipping payload content used
        // for a rejection entry breaks the chain identically.
        $tampered2 = $chain;
        $tampered2[3]['payload']['value'] = 12;
        $this->assertSame(4, $verify($tampered2));
    }

    // -------------------------------------------------------------------------
    // FormRegistry
    // -------------------------------------------------------------------------

    public function test_registry_holds_exactly_148_canonical_forms(): void
    {
        // 103 Template forms + F-ELB-008 (Manual District Draw, Phase H) + the
        // Phase K-1 civic-commons trio F-SOC-001/002/003 (public square / halls
        // testimony / carve-out removal) + the Phase K-3 F-SOC-004 (M-5 physical-law
        // legal-compliance removal, operator-plane) + the Phase M economy write
        // path F-IND-022/023/024 (marketplace list-order-settle, funds transfer,
        // asset register-transfer) — the doors that made the built economy
        // reachable, added 2026-07-26 (72fdd95) — + F-IND-019 (Work
        // Application, Wave 2 item 2): the labor board's citizen door, the id
        // ECONOMY_ENGINE_PLAN §5.2 reserved, minted with the request-detail
        // page because a bare POST→service would have been a second write path
        // — + F-ORG-009 (Internal Restructuring, Wave 2 item 6b): the OWNERS'
        // per-holder consent act, deliberately not an F-ORG-001 agent action —
        // + the Phase K-2 education pair F-EDU-001/002 (Wave 3 engine build,
        // operator ruling 6: training completion IS a constitutional form —
        // it ties to achievements and the one-time stipend, so it files
        // through the engine; F-EDU-002 is the Δ4 publication act under the
        // Art. III §5 dedication). The §2 answer-key rail landed FIRST
        // (SENSITIVE_KEYS + EducationAnswerKeySecrecyTest), per plan.
        // + F-ORG-008 (Organization Market Participation, Design Round 2 build
        // piece 4): the org economy's ACTS door — first action issue_shares,
        // equity on the named ownership plane (Art. III §5), never a currency.
        // + F-IND-020 (Resident Agreement, Design Round 2 build pieces 5+6):
        // the citizen consent-plane door — person-to-person / N-party
        // agreements AND clause-redline actions (Art. I, freedom to contract).
        // + F-IND-021 (Share Trade, Wave 4 ② build): holder-to-holder secondary
        // share RESALE on the exchange (offer/buy/cancel) — an INDIVIDUAL act
        // (R-01), units on the named ownership plane, money on the account plane.
        // + F-CHR-005/006 (Committee Meeting Open / Adjournment, Wave 5 ① build):
        // the durable meeting state machine the keystone hearing runs through —
        // scheduled→open (gavel in) and open→adjourned+minutes. Before these the
        // meeting lifecycle had no scheduled→open→adjourned transition via any
        // form/route/handler; the W4 exit-walk force-wrote those states.
        //
        // WHY THIS PIN EARNS ITS KEEP: it is an EXACT count, so adding a form
        // without meaning to fails here loudly. Raising the number is the
        // deliberate half of adding one — if you are editing this line, check
        // that you meant to add a form, not that the test is in your way.
        // + F-ORG-010: the seated member's joint board-chair ballot (WF-ORG-05).
        // + F-LEG-037/038: judicial nomination proposal + judicial committee
        //   designation (operator ruling 2026-09-13; F-LEG-021 stays consent).
        // + F-IND-025/026 (EO-5): a resident's own public endorsement of a
        //   candidacy and its withdrawal — distinct from the secret approval
        //   vote and from the organization endorsement handshake.
        // + F-JDG-011/012/013/014 (IO-1, operator ruling 2026-09-13,
        //   case-lifecycle-controls-shape A): hearing order, deliberation
        //   order, dismissal order and motion/evidence ruling. The VERDICT
        //   (deliberation → decided) stays a CaseService transition behind a
        //   judge-only route — it is NOT a form and is NOT counted here.
        // + F-IND-027 (IO-2, operator ruling 2026-09-13, appeals-workflow-rules
        //   = B): Appeal Filing. A party appeals a decided/sentenced judgement;
        //   the appeal is a NEW linked case at the parent court (or the same
        //   court en banc) and the appellate outcome rides on the appeal
        //   panel's F-JDG-003 opinion (affirm/reverse/remand; criminal
        //   affirm/vacate only — no re-trial, Art. II §8).
        // + F-ORG-011 (IO-5, operator ruling 2026-09-13, org-staff-delegation-
        //   model = A): Staff Delegation. The organization agent grants/revokes
        //   a coarse task bucket to a named person; the delegate derives R-31
        //   and holds no constitutional office. Grant and revoke are audited
        //   acts, so the count rises to 131 deliberately.
        // Fleet 14 (2026-12-14) adds sixteen forms, so the count rises to 148 deliberately:
        //   middle-layer (W-0710): F-LEG-048 Middle Layer Closing Step, F-JDG-021 Case Venue Order.
        //   public-finance (W-0703): F-TRE-005 finance act schedule, F-IND-018 tax return,
        //     F-TRE-006 borrowing, F-TRE-007 grant application, F-TRE-008 grant programme and decision.
        //   court-paths (W-0687): F-LEG-044 Judiciary Dissolution Act.
        //   exec-articles (W-0714): F-LEG-040 Additional Article Act.
        //   powers-age (W-0715, W-0716): F-LEG-045 Declaration of War, F-LEG-046 Military Resource
        //     Allocation, F-LEG-047 Age of Consent and Majority Act.
        //   minutes-rooms (W-0696): F-SPK-010 Standing Room Arrangement.
        //   org-proceedings (W-0699): F-ORG-012/013/014 internal motion, meeting and dispute.
        // lane authority-handover: +2 (W-0690): F-LEG-049 Authority Handover Act, F-LEG-050 Authority
        //   Handover Board Decision. The count rises to 150 deliberately.
        // + F-LEG-051 Executive Order Strike (operator ruling 2026-12-19, rubric
        //   `legislature-answers-order`: a legislature may strike an executive order).
        //   The count rises to 151 deliberately.
        // Operator ruling speaker-puts-question (2026-12-19): +2, F-SPK-011 Question Put to the Vote and
        //   F-SPK-012 Vote Closing. The count rises to 153 deliberately.
        // Operator ruling 2026-12-19 (rubric bill-readings): +1, F-LEG-052 Bill Reading. A reading
        //   is read, moved past or objected to. The count rises to 154 deliberately.
        // Operator ruling 2026-12-19 (rubric panel-votes-per-judge): each judge of a panel records a vote on the judgment. The count rises to 155 deliberately.
        // Operator ruling 2026-12-19 (rubric advocate-files-on-any-case): an advocate joins a case by request or by invitation. The count rises to 157 deliberately (F-ADV-005 and F-IND-028).
        // Operator ruling 2026-12-19 (rubric jury-remaining-steps): a judge of the panel clears or excuses each juror and seats the jury. The count rises to 158 deliberately.
        // Operator ruling 2026-12-19 (rubric witness-testimony-record): testimony given in a hearing is kept on the docket of the case. The count rises to 159 deliberately.
        // Operator rulings 2026-12-19, typed (rubric double-jeopardy-claim, jury-not-agree): F-IND-029 Double Jeopardy Claim, F-JDG-018 Jury Disagreement Order, F-JDG-019 Double Jeopardy Claim Vote. The count rises to 162 deliberately.
        // Operator ruling 2026-12-19, night (rubric waiting-question-timer): +2, F-LEG-053 Demand That a
        //   Question Be Put (a significant minority requires that a waiting question be put) and F-SPK-013
        //   Waiting Questions Arrangement (the Speaker joins similar waiting questions and sets their order).
        //   The count rises to 164 deliberately.
        // Work row W-1069 (rubric residency-who-verifies): F-IND-030 Resident Verification, F-IND-031 Residency Vouch,
        //   F-IND-032 Residency Vouch Withdrawal. The count rises to 167 deliberately.
        // Work row W-1076: F-CHR-007 Transcript Power Decision (a committee, a court and a public board decide
        //   on the power to stop their transcript). The count rises to 168 deliberately.
        // Work row W-0711 (ruling subject-courts): F-LEG-054 Institution Map Act, F-ORG-015 Organization Map.
        //   The count rises to 170 deliberately.
        $this->assertCount(170, FormRegistry::FORMS);
        $this->assertCount(170, FormRegistry::ids());
    }

    public function test_pure_aliases_resolve_to_canonical_ids(): void
    {
        $this->assertSame('F-CHR-001', FormRegistry::canonical('F-COM-001'));
        $this->assertSame('F-CHR-004', FormRegistry::canonical('F-COM-004'));
        $this->assertSame('F-BOG-002', FormRegistry::canonical('F-GOV-002'));
        $this->assertSame('F-BOG-001', FormRegistry::canonical('f-gov-001')); // case-tolerant
    }

    public function test_canonical_ids_are_never_rewritten_by_catalog_drift(): void
    {
        // Each of these is a real canonical form AND a stale catalog
        // reference to a different form. canonical() must return them
        // unchanged — auto-rewriting would misfile one form as another
        // (and the F-LEG-022→023→024→025 drift chain would collapse).
        foreach (['F-IND-004', 'F-IND-005', 'F-IND-013', 'F-LEG-022', 'F-LEG-023', 'F-LEG-024', 'F-LEG-030', 'F-LEG-034'] as $id) {
            $this->assertSame($id, FormRegistry::canonical($id));
        }

        // The drift is still documented and surfaced for display.
        $meta = FormRegistry::meta('F-LEG-036');
        $this->assertArrayHasKey('F-LEG-030', $meta['catalog_drift']);

        $meta = FormRegistry::meta('F-IND-016');
        $this->assertArrayHasKey('F-IND-013', $meta['catalog_drift']);
    }

    public function test_unknown_form_id_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FormRegistry::canonical('F-XYZ-999');
    }

    public function test_meta_exposes_name_roles_and_handler(): void
    {
        $meta = FormRegistry::meta('F-IND-001');

        $this->assertSame('Individual Registration', $meta['name']);
        $this->assertSame(['R-01'], $meta['roles']);
        $this->assertSame(\App\Domain\Forms\Handlers\IndividualRegistration::class, $meta['handler']);

        // Alias input resolves to the canonical form's metadata.
        $this->assertSame('Committee Meeting Call', FormRegistry::meta('F-COM-001')['name']);
        $this->assertContains('F-COM-001', FormRegistry::meta('F-CHR-001')['aliases']);
    }

    // -------------------------------------------------------------------------
    // ConstitutionalValidator — hardened math
    // -------------------------------------------------------------------------

    public function test_supermajority_formula_with_majority_plus_one_floor(): void
    {
        // ceil(n × 2/3) over ALL serving members…
        $this->assertSame(6, ConstitutionalValidator::supermajority(8));
        $this->assertSame(6, ConstitutionalValidator::supermajority(9));
        $this->assertSame(4, ConstitutionalValidator::supermajority(5));
        $this->assertSame(1334, ConstitutionalValidator::supermajority(2000));

        // …but never below majority + 1 (Art. VII): for n=6, ceil(4) would
        // equal the bare majority of 4, so the floor lifts it to 5.
        $this->assertSame(5, ConstitutionalValidator::supermajority(6));
    }

    public function test_quorum_is_majority_of_all_serving(): void
    {
        $this->assertSame(5, ConstitutionalValidator::quorum(9));
        $this->assertSame(5, ConstitutionalValidator::quorum(8));
        $this->assertSame(3, ConstitutionalValidator::quorum(5));
    }

    public function test_seats_range_guard(): void
    {
        $validator = new ConstitutionalValidator();

        $validator->assertSeatsInRange(5);
        $validator->assertSeatsInRange(9);

        $this->expectException(ConstitutionalViolation::class);
        $validator->assertSeatsInRange(10);
    }

    // -------------------------------------------------------------------------
    // ConstitutionalValidator — settings bounds (F-LEG-031)
    // -------------------------------------------------------------------------

    public function test_out_of_range_setting_change_is_rejected_with_citation(): void
    {
        $validator = new ConstitutionalValidator();

        try {
            $validator->check('F-LEG-031', ['setting_key' => 'legislature_max_seats', 'value' => 12]);
            $this->fail('Expected ConstitutionalViolation for legislature_max_seats = 12.');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. II §2', $e->citation);
        }
    }

    public function test_in_range_setting_change_passes_validation(): void
    {
        $validator = new ConstitutionalValidator();

        $validator->check('F-LEG-031', ['setting_key' => 'legislature_max_seats', 'value' => 8]);
        $validator->check('F-LEG-031', ['setting_key' => 'emergency_powers_max_days', 'value' => 30]);

        $this->assertTrue(true); // no exception = pass
    }

    public function test_hardened_voting_method_cannot_regress(): void
    {
        $validator = new ConstitutionalValidator();

        try {
            $validator->check('F-LEG-031', ['setting_key' => 'voting_method', 'value' => 'fptp']);
            $this->fail('Expected ConstitutionalViolation for voting_method = fptp.');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. II §2', $e->citation);
        }
    }

    public function test_non_amendable_key_is_rejected(): void
    {
        $this->expectException(ConstitutionalViolation::class);

        (new ConstitutionalValidator())->check('F-LEG-031', ['setting_key' => 'ballot_secrecy', 'value' => false]);
    }

    public function test_supermajority_fraction_must_exceed_one_half(): void
    {
        $validator = new ConstitutionalValidator();

        try {
            $validator->check('F-LEG-031', [
                'setting_key'               => 'supermajority_numerator',
                'value'                     => 1,
                'supermajority_denominator' => 2,
            ]);
            $this->fail('Expected ConstitutionalViolation for 1/2 supermajority.');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. VII', $e->citation);
        }

        // 3/4 is fine.
        $validator->check('F-LEG-031', [
            'setting_key'               => 'supermajority_numerator',
            'value'                     => 3,
            'supermajority_denominator' => 4,
        ]);
    }

    // -------------------------------------------------------------------------
    // rights.automatic guard
    // -------------------------------------------------------------------------

    public function test_residency_forms_may_never_carry_eligibility_conditions(): void
    {
        $validator = new ConstitutionalValidator();

        try {
            $validator->check('F-IND-003', [
                'jurisdiction_id' => '00000000-0000-0000-0000-000000000000',
                'ping_consent'    => true,
                'qualifications'  => ['property_owner'],
            ]);
            $this->fail('Expected ConstitutionalViolation for eligibility condition on F-IND-003.');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. I', $e->citation);
        }
    }
}
