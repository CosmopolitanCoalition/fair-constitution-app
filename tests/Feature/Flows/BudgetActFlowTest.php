<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\BudgetActGuide;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane GF14: the guided flow `budget-act` (a member drafts a budget and moves it, F-LEG-039; the
 * chamber adopts it by a majority of all serving members, F-LEG-004; each line becomes an
 * appropriation of the executive).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample chamber: draft, move, the sample members and the person
 *     vote, the budget is law and its line is an appropriation. Then nothing stays;
 *   - real mode: a person with no seat is told so, and the engine refuses the draft with the reason;
 *   - a member of a real chamber still practises, and the practice adds nothing.
 */
class BudgetActFlowTest extends TestCase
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
        $this->assertSoundFlow('budget-act', BudgetActGuide::WHO, BudgetActGuide::KEYS);
    }

    public function test_practice_drafts_moves_and_adopts_a_budget_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('budget-act', self::P, $this->proofAnswers('budget-act') + ['check' => $this->checks('budget-act')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $chamber = $walk['reads']['chamber'];
        $this->assertTrue($chamber['may_act'], json_encode($chamber));
        $this->assertContains('bg_you_member', $this->keys($chamber));
        foreach (['draft' => 'F-LEG-039', 'enact' => 'F-LEG-039', 'vote' => 'F-LEG-004'] as $step => $form) {
            $act = $walk['acts'][$step];
            $this->assertSame('accepted', $act['status'], $step.' '.$this->told($act));
            $this->assertSame($form, $act['form']);
            $this->assertTrue($act['practice']);
        }
        $result = $walk['reads']['result'];
        $this->assertContains('bg_res_enacted', $this->keys($result), json_encode($result));
        $this->assertSame(['n' => 1], $this->line($result, 'bg_res_lines')['args']);
        $this->postJson('/api/flows/budget-act/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('budgets')->count());
        $this->assertSame(0, DB::table('appropriations')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [, $place] = $this->realChamber([$this->person('Ann'), $this->person('Di')]);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=finance.budget&subject=jurisdiction:'.$place)->assertOk()->json('flows.0');
        $this->assertSame('budget-act', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('budget-act', '?subject=jurisdiction:'.$place, ['lines' => $this->proofAnswers('budget-act')['lines']], 'enact');
        $this->assertContains('bg_you_not', $this->keys($walk['reads']['chamber']));
        $act = $walk['acts']['draft'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('budgets')->count());
    }

    public function test_a_member_of_a_real_chamber_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$legislature] = $this->realChamber([$ann, $this->person('Di')]);
        $this->actingAs($ann);
        $before = $this->everything();

        $walk = $this->walkMore('budget-act', self::P, $this->proofAnswers('budget-act'), 'spend');
        $this->assertNotSame($legislature, $walk['reads']['chamber']['legislature_id'], 'practice drafts in the sample chamber');
        $this->assertSame('accepted', $walk['acts']['vote']['status'], $this->told($walk['acts']['vote']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
