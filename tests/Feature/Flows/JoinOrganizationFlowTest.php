<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\MembershipGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Lane GF12: the guided flow `join-organization` (a person asks to join an organization as a member
 * or as a worker; the agent says yes).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, both doors, on the sample workshop: the request goes through the real form
 *     (F-IND-013 or F-IND-014), the sample agent accepts (F-ORG-001), the status read says so. Then
 *     nothing stays;
 *   - real mode: a membership request to an organization with no ownership class is refused by the
 *     engine with the reason, and nothing is written;
 *   - a person who asked to join for real still practises, and the practice adds nothing.
 */
class JoinOrganizationFlowTest extends TestCase
{
    use OrgFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOrg();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('join-organization');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(MembershipGuide::KEYS);
    }

    public function test_practice_joins_the_sample_workshop_by_both_doors_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        foreach (['member' => 'jo_status_member_active', 'worker' => 'jo_status_worker_active'] as $door => $status) {
            DB::table('flow_runs')->delete();
            $walk = $this->walkMore('join-organization', self::P, [
                'org' => fn (array $reads) => ['id' => $reads['org']['items'][0]['id'], 'name' => $reads['org']['items'][0]['name']],
                'door' => ['value' => $door],
                'check' => $this->checks('join-organization'),
            ]);
            $this->assertSame('', $walk['at'], $door.': the walk finished');
            $this->assertCount(1, $walk['reads']['org']['items'], 'practice shows the sample workshop only');
            $act = $walk['acts']['apply'];
            $this->assertSame('accepted', $act['status'], $this->told($act));
            $this->assertSame($door === 'member' ? 'F-IND-013' : 'F-IND-014', $act['form']);
            $this->assertTrue($act['practice']);
            $this->assertSame('accepted', $act['others'][0]['status'] ?? null, $this->told($act));
            $this->assertContains($status, $this->keys($walk['reads']['status']));
        }
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
    }

    public function test_real_mode_refuses_a_membership_where_the_organization_has_no_ownership_class(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $party = $this->realOrg($place, $this->person('Bo'), null, 'political_party', 'Riverton Greens');
        $this->actingAs($ann);
        $walk = $this->walkMore('join-organization', '?subject=organization:'.$party, [
            'org' => fn (array $reads) => ['id' => $reads['org']['items'][0]['id'], 'name' => $reads['org']['items'][0]['name']],
            'door' => ['value' => 'member'],
        ], 'status');
        $this->assertContains('jo_org_no_members', array_column($walk['reads']['org']['items'][0]['lines'], 'key'));
        $act = $walk['acts']['apply'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertStringContainsString('no ownership structure', (string) $act['reason']);
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('org_memberships')->count());
    }

    public function test_a_person_who_asked_to_join_for_real_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $coop = $this->realOrg($place, $this->person('Bo'), 'member_owned', 'business', 'Riverton Coop');
        $this->actingAs($ann);
        $real = $this->walkMore('join-organization', '?subject=organization:'.$coop, [
            'org' => fn (array $reads) => ['id' => $reads['org']['items'][0]['id'], 'name' => $reads['org']['items'][0]['name']],
            'door' => ['value' => 'member'],
        ], 'gives');
        $this->assertSame('accepted', $real['acts']['apply']['status'], $this->told($real['acts']['apply']));
        $this->assertContains('jo_status_member_applied', $this->keys($real['reads']['status']));
        $this->assertSame(1, DB::table('org_memberships')->where('user_id', $ann->id)->where('status', 'applied')->count());
        $this->reported = [];

        $before = $this->everything();
        $walk = $this->walkMore('join-organization', self::P, [
            'org' => fn (array $reads) => ['id' => $reads['org']['items'][0]['id'], 'name' => $reads['org']['items'][0]['name']],
            'door' => ['value' => 'member'],
        ], 'gives');
        $this->assertSame('accepted', $walk['acts']['apply']['status'], $this->told($walk['acts']['apply']));
        $this->assertNotSame($coop, $walk['reads']['org']['items'][0]['id'], 'practice joins the sample workshop');
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
