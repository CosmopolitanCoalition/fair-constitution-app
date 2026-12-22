<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\Flows\Offers\FlowProgress;
use App\Services\Flows\Offers\LessonPractice;
use App\Services\Flows\Offers\OfferFacts;
use App\Services\Flows\Offers\OfferRules;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane xf-gaps: an offer for a role names the place where the person holds the role.
 *
 * OfferFacts::readRole had no case for R-18, so the department-report offer named no place.
 * The read is now total. Every role RoleService derives has a case in readRole, or a line in
 * OfferFacts::NO_PLACE with the reason. The first test fails for a role in neither, so a new
 * role cannot be forgotten.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class OfferRolePlaceTest extends TestCase
{
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        // The department table, and the tables the open-work reads of an offer look at.
        $this->bootCivic(['departments', 'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'committee_meetings', 'cases', 'case_parties',
            'petitions', 'petition_signatures', 'election_races', 'ballot_envelopes']);
        // The table of the offers (FlowOffers::available), as FlowOffersTest makes it.
        Schema::dropIfExists('flow_offer_marks');
        (require base_path('database/migrations/2027_01_14_100000_create_flow_offer_marks_table.php'))->up();
        (require base_path('database/migrations/2027_01_14_100100_add_first_try_to_flow_completions.php'))->up();
        OfferFacts::reset();
        FlowProgress::reset();
        LessonPractice::reset();
        app(RoleService::class)->flush();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('flow_offer_marks');
        $this->dropCivic();
        OfferFacts::reset();
        parent::tearDown();
    }

    /** @return list<string> every role id RoleService can derive, read from its own code */
    private function derivedRoles(): array
    {
        $code = (string) file_get_contents((new \ReflectionClass(RoleService::class))->getFileName());
        preg_match_all('/\$roles(?:\[\])?\s*=\s*\[?\'(R-\d{2})\'/', $code, $m);
        $roles = array_values(array_unique($m[1]));
        sort($roles);

        return $roles;
    }

    /** @return list<string> every role id that has a case in OfferFacts::readRole */
    private function placedRoles(): array
    {
        $method = new \ReflectionMethod(OfferFacts::class, 'readRole');
        $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        preg_match_all('/\'(R-\d{2})\'(?=\s*(?:,\s*\'R-\d{2}\'\s*)*=>)/', implode('', $lines), $m);
        $roles = array_values(array_unique($m[1]));
        sort($roles);

        return $roles;
    }

    public function test_every_role_has_a_place_or_a_reason_for_none(): void
    {
        $derived = $this->derivedRoles();
        $placed = $this->placedRoles();
        $none = array_keys(OfferFacts::NO_PLACE);

        $this->assertGreaterThanOrEqual(30, count($derived), 'The role ids were not read from RoleService.');
        $this->assertContains('R-18', $placed);
        foreach ($derived as $role) {
            $answers = (int) in_array($role, $placed, true) + (int) in_array($role, $none, true);
            $this->assertSame(1, $answers, $answers === 0
                ? "{$role} has no place. Add a case for it to OfferFacts::readRole, or add it to OfferFacts::NO_PLACE with the reason."
                : "{$role} has a case in OfferFacts::readRole and a line in OfferFacts::NO_PLACE. Keep one.");
        }
        foreach (array_merge($placed, $none) as $role) {
            $this->assertContains($role, $derived, "{$role} is in OfferFacts but RoleService derives no such role.");
        }
        foreach (OfferFacts::NO_PLACE as $role => $reason) {
            $this->assertNotSame('', trim($reason), "{$role} is in NO_PLACE with no reason.");
        }
    }

    /** Work row W-0868: every office has a flow with an offer rule on its role, or a recorded reason for none. */
    public function test_every_office_has_an_offered_guide_or_a_reason_for_none(): void
    {
        $offered = [];
        foreach (app(\App\Services\Flows\FlowRegistry::class)->all() as $id => $def) {
            if (! \App\Services\Flows\Offers\FlowOffers::offerable($def)) {
                continue;
            }
            foreach (OfferRules::of($def) as $rule) {
                if ($rule['kind'] === 'role') {
                    $offered[$rule['value']][] = (string) $id;
                }
            }
        }
        foreach (['R-11', 'R-17', 'R-28', 'R-29', 'R-30'] as $role) {
            $this->assertSame(1, (int) isset($offered[$role]) + (int) isset(OfferRules::NO_GUIDE[$role]), "{$role} has one flow with an offer rule, or a line in OfferRules::NO_GUIDE. Never both.");
        }
        $this->assertSame(['committee-meeting'], $offered['R-11']);
        $this->assertSame(['sitting-clerk'], $offered['R-29']);
        foreach (OfferRules::NO_GUIDE as $role => $reason) {
            $this->assertArrayNotHasKey($role, $offered);
            $this->assertNotSame('', trim($reason));
            // The reason says no form: it holds only while no form of the registry names the role.
            foreach (\App\Domain\Forms\FormRegistry::ids() as $form) {
                $this->assertNotContains($role, (array) (\App\Domain\Forms\FormRegistry::meta($form)['roles'] ?? []), "{$form} names {$role}. The office now has an act: give it a guide.");
            }
        }
    }

    public function test_a_role_with_no_place_answers_no_place_and_reports_nothing(): void
    {
        $ann = $this->person('Ann');
        foreach (array_keys(OfferFacts::NO_PLACE) as $role) {
            $this->assertSame(['place' => null, 'since' => null], app(OfferFacts::class)->roleDetail((string) $ann->id, $role));
        }
        $this->assertSame([], $this->reported);
    }

    public function test_a_seat_on_a_department_board_names_the_department_and_the_offer_says_it(): void
    {
        $now = now();
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        $executive = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1, 'status' => 'delegated',
            'delegated_member_count' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $department = (string) Str::uuid();
        $board = (string) Str::uuid();
        DB::table('departments')->insert(['id' => $department, 'jurisdiction_id' => $place, 'executive_id' => $executive, 'kind' => 'other',
            'name' => 'Riverton Water Department', 'charter_law_id' => (string) Str::uuid(), 'board_id' => $board, 'status' => 'operating',
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'departments', 'boardable_id' => $department, 'owner_seats' => 3,
            'worker_seats' => 0, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $gov = $this->person('Gov');
        // The first check keeps the roles a person holds. A role gained after it is offered.
        $this->actingAs($gov);
        $this->assertArrayNotHasKey('department-report', collect($this->getJson('/api/flows/offers')->assertOk()->json('offers'))->keyBy('flow')->all());
        DB::table('board_seats')->insert(['id' => (string) Str::uuid(), 'board_id' => $board, 'seat_class' => 'governor', 'seat_no' => 1,
            'holder_user_id' => $gov->id, 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        app(RoleService::class)->flush();

        $this->assertContains('R-18', app(RoleService::class)->rolesFor(User::query()->findOrFail($gov->id)));
        $detail = app(OfferFacts::class)->roleDetail((string) $gov->id, 'R-18');
        $this->assertSame('Riverton Water Department', $detail['place'], json_encode($this->reported));

        app(RoleService::class)->flush();
        $offer = collect($this->getJson('/api/flows/offers')->assertOk()->json('offers'))->keyBy('flow')->get('department-report');
        $this->assertSame('R-18', $offer['fact'] ?? null, json_encode($this->reported));
        $this->assertSame('Riverton Water Department', $offer['place']);
        $this->assertSame('You hold a seat on the board of Riverton Water Department. This guide helps you file its report.', $offer['reason_text']);

        // A person with no such seat gets no place and no error.
        $ann = $this->person('Ann');
        $this->assertSame(['place' => null, 'since' => null], app(OfferFacts::class)->roleDetail((string) $ann->id, 'R-18'));
        $this->assertSame([], $this->reported);
    }

    public function test_the_other_roles_that_had_no_case_name_their_place(): void
    {
        $now = now();
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        $facts = fn () => tap(app(OfferFacts::class), fn (OfferFacts $f) => $f->forget());

        // R-17: a seated advisor of the executive of a place.
        $executive = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'type' => 'individual', 'term_number' => 1, 'status' => 'elected',
            'created_at' => $now, 'updated_at' => $now]);
        $adv = $this->person('Adv');
        DB::table('executive_members')->insert(['id' => (string) Str::uuid(), 'executive_id' => $executive, 'user_id' => $adv->id, 'role' => 'advisor',
            'rank' => 1, 'joined_at' => $now->toDateString(), 'selection' => 'advisor_derivation', 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame('Riverton', $facts()->roleDetail((string) $adv->id, 'R-17')['place'], json_encode($this->reported));

        // R-23, R-24, R-25 and R-31: the organization is the place.
        $org = (string) Str::uuid();
        $agent = $this->person('Agent');
        DB::table('organizations')->insert(['id' => $org, 'jurisdiction_id' => $place, 'type' => 'business', 'name' => 'Riverton Mill',
            'slug' => 'riverton-mill-'.Str::random(4), 'agent_user_id' => $agent->id, 'is_active' => true, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame('Riverton Mill', $facts()->roleDetail((string) $agent->id, 'R-23')['place'], json_encode($this->reported));

        $member = $this->person('Member');
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $member->id, 'kind' => 'member',
            'status' => 'active', 'applied_at' => $now, 'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame('Riverton Mill', $facts()->roleDetail((string) $member->id, 'R-24')['place'], json_encode($this->reported));

        $worker = $this->person('Worker');
        DB::table('org_workers')->insert(['id' => (string) Str::uuid(), 'employer_type' => 'organizations', 'employer_id' => $org, 'user_id' => $worker->id,
            'status' => 'active', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame('Riverton Mill', $facts()->roleDetail((string) $worker->id, 'R-25')['place'], json_encode($this->reported));

        $staff = $this->person('Staff');
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => 'records',
            'status' => 'active', 'granted_by_user_id' => $agent->id, 'granted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame('Riverton Mill', $facts()->roleDetail((string) $staff->id, 'R-31')['place'], json_encode($this->reported));

        // R-02: a person with an active residency claim.
        $res = $this->person('Res');
        DB::table('residency_claims')->insert(['id' => (string) Str::uuid(), 'user_id' => $res->id, 'jurisdiction_id' => $place, 'status' => 'active',
            'declared_at' => $now, 'ping_consent_at' => $now, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame('Riverton', $facts()->roleDetail((string) $res->id, 'R-02')['place'], json_encode($this->reported));

        $this->assertSame([], $this->reported);
    }
}
