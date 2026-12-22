<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\OrganizationFoundingGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\ExoFlowSupport;
use Tests\TestCase;

/**
 * Lane GF6-B: the guided flow `start-organization` (a resident founds an organization and its
 * first board).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end in the sample town: a worker-owned business is registered through the
 *     real form (F-IND-012), its board is made with three empty owner seats (F-ORG-003), and the two
 *     worker thresholds are read from the settings of the place. Then nothing stays;
 *   - real mode: a person with no residency is told so, the card offers practice only, and the engine
 *     refuses the registration with the reason and the roles that may file it.
 *   - work row W-0894: the flow has a staff delegation step (F-ORG-011). In practice the founder gives
 *     one kind of task to a sample person and nothing stays. In real mode a resident founds a real
 *     organization through the flow: it is registered, its board is provisioned with empty owner
 *     seats, and one person holds one active task for it. A founder who names no helper now passes
 *     the helper steps.
 */
class StartOrganizationFlowTest extends TestCase
{
    use ExoFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootExo();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_exo.json')), true);
        $def = app(FlowRegistry::class)->get('start-organization');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        foreach (OrganizationFoundingGuide::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_exo.'.$key);
        }
    }

    public function test_practice_founds_a_business_and_its_board_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walk('start-organization', self::P, [
            'kind' => ['value' => 'business'],
            'structure' => ['value' => 'worker-owned'],
            'name' => ['name' => 'Bicycle workshop', 'purpose' => 'It mends bicycles.'],
            'seats' => ['owner_seats' => 3],
            'helper' => ['value' => 'yes'],
            'helper-find' => ['name' => 'Sample'],
            'helper-who' => fn (array $reads) => ['id' => $reads['helper-who']['items'][0]['id'], 'name' => $reads['helper-who']['items'][0]['name']],
            'helper-task' => ['value' => 'membership'],
            'check' => ['values' => ['need' => 'residency', 'board' => 'vacant', 'workers' => 'settings', 'cgc' => 'chamber']],
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertTrue($walk['reads']['place']['may_act'], json_encode($walk['reads']['place']));
        $this->assertSame('accepted', $walk['acts']['found']['status'], $this->told($walk['acts']['found']));
        $this->assertSame('F-IND-012', $walk['acts']['found']['form']);
        $this->assertSame(['name' => 'Bicycle workshop', 'place' => 'Sample town'], $this->line($walk['reads']['made'], 'org_made')['args']);
        $this->assertSame('accepted', $walk['acts']['board']['status'], $this->told($walk['acts']['board']));
        $this->assertSame('F-ORG-003', $walk['acts']['board']['form']);
        // Work row W-0894: the sample helper is the only person practice offers; the task goes through F-ORG-011.
        $this->assertSame(['Sample helper'], array_column($walk['reads']['helper-who']['items'], 'name'));
        $this->assertSame('accepted', $walk['acts']['delegate']['status'], $this->told($walk['acts']['delegate']));
        $this->assertSame('F-ORG-011', $walk['acts']['delegate']['form']);
        $one = $this->line($walk['reads']['staff'], 'org_staff_one');
        $this->assertSame(['name' => 'Sample helper', 'org' => 'Bicycle workshop'], $one['args'], json_encode($walk['reads']['staff']));
        $this->assertSame(['task' => 'org_task_membership'], $one['keys']);
        $codet = $walk['reads']['codet'];
        $this->assertSame(['n' => 3, 'vacant' => 3], $this->line($codet, 'org_board_seats')['args'], json_encode($codet));
        // The thresholds come from the settings of the place (the fixture's resolver answers each default).
        $this->assertSame(['min' => 100], $this->line($codet, 'org_codet_first')['args']);
        $this->assertSame(['par' => 2000], $this->line($codet, 'org_codet_parity')['args']);
        $this->postJson('/api/flows/start-organization/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertSame(0, DB::table('org_staff_grants')->count());
    }

    public function test_the_flow_has_a_staff_delegation_step_that_files_f_org_011(): void
    {
        $def = app(FlowRegistry::class)->get('start-organization');
        $step = collect($def['steps'])->firstWhere('id', 'delegate');
        $this->assertSame('act', $step['kind'] ?? null);
        $this->assertSame('org.delegate', $step['act']['service'] ?? null);
        $this->assertSame(['F-ORG-011'], \App\Services\Flows\FlowActs::SERVICES['org.delegate']['forms']);
        // Every kind of task the form may give is a choice of the step before it, and each has its words.
        $tasks = array_column(collect($def['steps'])->firstWhere('id', 'helper-task')['options'], 'value');
        $this->assertEqualsCanonicalizing(\App\Domain\Organizations\StaffTask::BUCKETS, $tasks);
    }

    public function test_a_resident_founds_a_real_organization_through_the_flow_with_its_board_and_one_delegate(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $place = $this->home($ann, 'Riverton');
        $this->actingAs($ann);

        $walk = $this->walk('start-organization', '', [
            'kind' => ['value' => 'business'],
            'structure' => ['value' => 'member-owned'],
            'name' => ['name' => 'Riverton Bakery', 'purpose' => 'It bakes bread.'],
            'seats' => ['owner_seats' => 3],
            'helper' => ['value' => 'yes'],
            'helper-find' => ['name' => 'bo'],
            'helper-who' => fn (array $reads) => ['id' => $reads['helper-who']['items'][0]['id'], 'name' => $reads['helper-who']['items'][0]['name']],
            'helper-task' => ['value' => 'hiring'],
        ], 'check');
        $this->assertSame('check', $walk['at']);
        $this->assertSame('accepted', $walk['acts']['found']['status'], $this->told($walk['acts']['found']));
        $this->assertSame('accepted', $walk['acts']['board']['status'], $this->told($walk['acts']['board']));
        $this->assertSame([(string) $bo->id], array_column($walk['reads']['helper-who']['items'], 'id'), 'the founder is never offered as their own helper');
        $this->assertSame('accepted', $walk['acts']['delegate']['status'], $this->told($walk['acts']['delegate']));

        // The real organization: registered in the founder's home place, the founder its agent.
        $org = DB::table('organizations')->where('name', 'Riverton Bakery')->first();
        $this->assertNotNull($org);
        $this->assertSame([$place, (string) $ann->id, 'active'], [(string) $org->jurisdiction_id, (string) $org->agent_user_id, (string) $org->status]);
        // Its board: provisioned with three owner seats, each empty.
        $this->assertNotNull($org->board_id);
        $this->assertSame(3, (int) DB::table('boards')->where('id', $org->board_id)->value('owner_seats'));
        $this->assertSame(3, DB::table('board_seats')->where('board_id', $org->board_id)->where('status', 'vacant')->count());
        // One delegate: Bo holds one active task for it, given by the agent.
        $grants = DB::table('org_staff_grants')->where('organization_id', $org->id)->get();
        $this->assertCount(1, $grants);
        $this->assertSame([(string) $bo->id, 'hiring', 'active', (string) $ann->id],
            [(string) $grants[0]->grantee_user_id, (string) $grants[0]->task, (string) $grants[0]->status, (string) $grants[0]->granted_by_user_id]);
        $this->assertTrue(app(\App\Services\Organizations\OrgDelegationService::class)->mayPerform((string) $org->id, $bo, 'hiring'));
        $this->assertFalse(app(\App\Services\Organizations\OrgDelegationService::class)->mayPerform((string) $org->id, $bo, 'membership'));
        $this->assertSame(['name' => 'Bo', 'org' => 'Riverton Bakery'], $this->line($walk['reads']['staff'], 'org_staff_one')['args']);
        // Each of the three acts is on the record, accepted, and none was refused.
        foreach (['F-IND-012', 'F-ORG-003', 'F-ORG-011'] as $form) {
            $this->assertGreaterThanOrEqual(1, DB::table('audit_log')->where('ref', $form)->where('rejected', false)->count(), $form);
            $this->assertSame(0, DB::table('audit_log')->where('ref', $form)->where('rejected', true)->count(), $form);
        }
        $this->assertSame([], $this->reported);
    }

    public function test_a_founder_who_names_no_helper_now_passes_the_helper_steps(): void
    {
        $ann = $this->person('Ann');
        $this->home($ann, 'Riverton');
        $this->actingAs($ann);
        $walk = $this->walk('start-organization', '', [
            'kind' => ['value' => 'informal'],
            'name' => ['name' => 'Reading club'],
            'seats' => ['owner_seats' => 1],
            'helper' => ['value' => 'later'],
        ], 'check');
        $this->assertSame('check', $walk['at']);
        $this->assertArrayNotHasKey('delegate', $walk['acts']);
        $this->assertArrayNotHasKey('staff', $walk['reads']);
        $this->assertSame(1, DB::table('organizations')->count());
        $this->assertSame(0, DB::table('org_staff_grants')->count());
    }

    /** A real place where the person holds an active residency. */
    private function home(\App\Models\User $user, string $name): string
    {
        $place = (string) \Illuminate\Support\Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => $name, 'slug' => \Illuminate\Support\Str::slug($name).'-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('residency_confirmations')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $user->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true,
            'is_active' => true, 'depth' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return $place;
    }

    public function test_real_mode_tells_a_person_with_no_residency_and_the_engine_refuses_with_the_reason(): void
    {
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=organizations.start')->assertOk()->json('flows.0');
        $this->assertSame('start-organization', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('not_resident', $card['why']);

        $walk = $this->walk('start-organization', '', [
            'kind' => ['value' => 'nonprofit'],
            'name' => ['name' => 'Reading club', 'purpose' => 'It reads books.'],
        ], 'codet'); // a refused founding skips the steps of a registered organization
        $this->assertContains('org_no_place', $this->keys($walk['reads']['place']));
        $act = $walk['acts']['found'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-03', $act['who']);
        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-012')->where('rejected', true)->count());
    }
}
