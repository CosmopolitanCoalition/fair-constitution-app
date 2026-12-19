<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\DepartmentReportGuide;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane GF14: the guided flow `department-report` (a seated member of a department's board files its
 * report, F-BOG-002; the next periodic report falls due one interval later).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample department: the due report is filed through the real form
 *     and its gates, it is a public record, the next one is due. Then nothing stays;
 *   - real mode: a person with no seat on the board is told so, and the engine refuses with the reason;
 *   - a governor of a real department still practises, and the practice adds nothing.
 */
class DepartmentReportFlowTest extends TestCase
{
    use RoleFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRole();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $this->assertSoundFlow('department-report', DepartmentReportGuide::WHO, DepartmentReportGuide::KEYS);
    }

    public function test_practice_files_the_due_report_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('department-report', self::P, $this->proofAnswers('department-report') + ['check' => $this->checks('department-report')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $dept = $walk['reads']['department'];
        $this->assertTrue($dept['may_act'], json_encode($dept));
        $this->assertContains('dr_due', $this->keys($dept));
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-BOG-002', $act['form']);
        $this->assertTrue($act['practice']);
        $filed = $walk['reads']['filed'];
        $this->assertSame(['dr_filed', 'dr_filed_record', 'dr_next'], $this->keys($filed), json_encode($filed));
        $this->postJson('/api/flows/department-report/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('department_reports')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        [$department] = $this->realDepartment($ann, [$ann, $this->person('Di')]);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=executive.department.report&subject=department:'.$department)->assertOk()->json('flows.0');
        $this->assertSame('department-report', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('department-report', '?subject=department:'.$department, $this->proofAnswers('department-report'), 'filed');
        $this->assertContains('dr_you_not', $this->keys($walk['reads']['department']));
        $act = $walk['acts']['file'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('department_reports')->count());
    }

    public function test_a_governor_of_a_real_department_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$department] = $this->realDepartment($ann, [$ann, $this->person('Di')]);
        $board = (string) DB::table('departments')->where('id', $department)->value('board_id');
        DB::table('board_seats')->where('board_id', $board)->where('seat_no', 1)->update(['holder_user_id' => $ann->id, 'status' => 'seated']);
        $this->actingAs($ann);
        $card = $this->getJson('/api/flows?surface=executive.department.report&subject=department:'.$department)->assertOk()->json('flows.0');
        $this->assertTrue($card['may_act'], json_encode($card));
        $before = $this->everything();

        $walk = $this->walkMore('department-report', self::P, $this->proofAnswers('department-report'), 'check');
        $this->assertNotSame($department, $walk['reads']['department']['department_id'], 'practice reports for the sample department');
        $this->assertSame('accepted', $walk['acts']['file']['status'], $this->told($walk['acts']['file']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
