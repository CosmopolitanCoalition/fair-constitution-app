<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CaseFilingGuide;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane GF14: the guided flow `file-case` (a resident files a civil or administrative case before a
 * court, F-IND-017).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample court: the case files through the real form and its gates
 *     and lands on the docket. Then nothing stays;
 *   - real mode: a person who is no resident is told so, and the engine refuses the filing with the reason;
 *   - a resident of a real place with a real court still practises, and the practice adds nothing.
 */
class FileCaseFlowTest extends TestCase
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
        $this->assertSoundFlow('file-case', CaseFilingGuide::WHO, CaseFilingGuide::KEYS);
    }

    public function test_practice_files_a_case_on_the_sample_court_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('file-case', self::P, $this->proofAnswers('file-case') + ['check' => $this->checks('file-case')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $court = $walk['reads']['court'];
        $this->assertTrue($court['may_act'], json_encode($court));
        $this->assertContains('fc_resident', $this->keys($court));
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-017', $act['form']);
        $this->assertTrue($act['practice']);
        $this->assertContains('fc_doc_filed', $this->keys($walk['reads']['docket']), json_encode($walk['reads']['docket']));
        $this->postJson('/api/flows/file-case/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('cases')->count());
    }

    public function test_real_mode_tells_a_person_who_is_no_resident_and_the_engine_refuses_with_the_reason(): void
    {
        $place = $this->realPlace('Riverton');
        $court = $this->realCourtOf($place);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=judiciary.docket.file&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertSame('file-case', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('not_resident', $card['why']);

        $walk = $this->walkMore('file-case', '?subject=judiciary:'.$court, $this->proofAnswers('file-case'), 'after');
        $this->assertContains('fc_not_resident', $this->keys($walk['reads']['court']));
        $act = $walk['acts']['file'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('cases')->count());
    }

    public function test_a_resident_with_a_real_court_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $court = $this->realCourtOf($place);
        $this->actingAs($ann);
        $card = $this->getJson('/api/flows?surface=judiciary.docket.file&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertTrue($card['may_act'], json_encode($card));
        $before = $this->everything();

        $walk = $this->walkMore('file-case', self::P, $this->proofAnswers('file-case'), 'after');
        $this->assertNotSame($court, $walk['reads']['court']['judiciary_id'], 'practice files before the sample court');
        $this->assertSame('accepted', $walk['acts']['file']['status'], $this->told($walk['acts']['file']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
