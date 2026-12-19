<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\GovernorGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Lane GF9: the guided flow `department-governors` (a principal of the executive nominates a resident
 * to a department's board of governors; the legislature consents; the governor is seated for the
 * civil appointment term).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample department: the nomination files through the real form
 *     (F-EXE-001) and its gates, the sample chamber and the person consent (F-LEG-004), and the
 *     nominee is seated. Then nothing stays;
 *   - real mode: a person with no seat in the executive or the legislature is told so, and the
 *     engine refuses the nomination with the reason;
 *   - a principal of a real department still practises, and the practice adds nothing.
 */
class DepartmentGovernorsFlowTest extends TestCase
{
    use MoreFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('department-governors');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertSame(GovernorGuide::WHO, $def['audience']);
        $this->assertKeysHaveWords(GovernorGuide::KEYS);
    }

    public function test_practice_nominates_a_sample_resident_the_chamber_consents_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('department-governors', self::P, [
            'nominee' => fn (array $reads) => array_intersect_key($reads['nominee']['items'][0], array_flip(['id', 'name'])),
            'stance' => ['value' => 'yes'],
            'check' => $this->checks('department-governors'),
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $board = $walk['reads']['board'];
        $this->assertTrue($board['may_act'], json_encode($board));
        $this->assertContains('gv_you_principal', $this->keys($board));
        $this->assertSame(['all' => 3, 'vacant' => 3, 'nominated' => 0, 'seated' => 0], $this->line($board, 'gv_seats')['args']);
        $this->assertCount(3, $walk['reads']['nominee']['items']);
        $this->assertStringStartsWith('Sample resident', $walk['reads']['nominee']['items'][0]['name']);
        foreach (['nominate' => 'F-EXE-001', 'vote' => 'F-LEG-004'] as $step => $form) {
            $act = $walk['acts'][$step];
            $this->assertSame('accepted', $act['status'], $step.' '.$this->told($act));
            $this->assertSame($form, $act['form']);
            $this->assertTrue($act['practice']);
        }
        $seated = $walk['reads']['seated'];
        $this->assertContains('gv_nom_seated', $this->keys($seated), json_encode($seated));
        $this->postJson('/api/flows/department-governors/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('appointments')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        $cy = $this->person('Cy');
        [$department, $place] = $this->realDepartment($ann, [$ann, $this->person('Di')]);
        $this->resident($cy, $place);
        $residency = (string) DB::table('residency_confirmations')->where('user_id', $cy->id)->value('id');
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=executive.department.governors&subject=department:'.$department)->assertOk()->json('flows.0');
        $this->assertSame('department-governors', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('department-governors', '?subject=department:'.$department, [
            'nominee' => ['id' => $residency, 'name' => 'Cy'],
            'stance' => ['value' => 'yes'],
        ], 'seated');
        $this->assertContains('gv_you_neither', $this->keys($walk['reads']['board']));
        $act = $walk['acts']['nominate'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('appointments')->count());
    }

    public function test_a_principal_of_a_real_department_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$department] = $this->realDepartment($ann, [$ann, $this->person('Di')]);
        $this->actingAs($ann);
        $before = $this->everything();

        $walk = $this->walkMore('department-governors', self::P, [
            'nominee' => fn (array $reads) => array_intersect_key($reads['nominee']['items'][0], array_flip(['id', 'name'])),
            'stance' => ['value' => 'yes'],
        ], 'term');
        $this->assertNotSame($department, $walk['reads']['board']['department_id'], 'practice nominates on the sample board');
        $this->assertSame('accepted', $walk['acts']['nominate']['status'], $this->told($walk['acts']['nominate']));
        $this->assertSame('accepted', $walk['acts']['vote']['status'], $this->told($walk['acts']['vote']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
