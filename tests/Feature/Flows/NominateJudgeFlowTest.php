<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\JudgeNominationGuide;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane GF14: the guided flow `nominate-judge` (a member of the chamber of a place below a court
 * proposes a resident for a vacant seat of that place, F-LEG-037; the chamber authorizes it by a
 * majority of all serving members; the chamber that created the court consents; the judge sits).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample bench: the proposal, the two votes and the seating run
 *     through the real forms and their gates. Then nothing stays;
 *   - real mode: a person with no seat in the town's chamber is told so, and the engine refuses;
 *   - a member of a real town chamber still practises, and the practice adds nothing.
 */
class NominateJudgeFlowTest extends TestCase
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

    private function answers(): array
    {
        return ['nominee' => fn (array $reads) => array_intersect_key($reads['nominee']['items'][0], array_flip(['id', 'name']))]
            + $this->proofAnswers('nominate-judge');
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $this->assertSoundFlow('nominate-judge', JudgeNominationGuide::WHO, JudgeNominationGuide::KEYS);
    }

    public function test_practice_proposes_authorizes_and_consents_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('nominate-judge', self::P, $this->answers() + ['check' => $this->checks('nominate-judge')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $court = $walk['reads']['court'];
        $this->assertTrue($court['may_act'], json_encode($court));
        $this->assertSame(['n' => 1], $this->line($court, 'jn_vacant')['args']);
        $this->assertCount(2, $walk['reads']['nominee']['items']);
        $this->assertStringStartsWith('Sample resident', $walk['reads']['nominee']['items'][0]['name']);
        foreach (['propose' => 'F-LEG-037', 'vote' => 'F-LEG-004'] as $step => $form) {
            $act = $walk['acts'][$step];
            $this->assertSame('accepted', $act['status'], $step.' '.$this->told($act));
            $this->assertSame($form, $act['form']);
            $this->assertTrue($act['practice']);
        }
        $this->assertContains('jn_nom_seated', $this->keys($walk['reads']['seated']), json_encode($walk['reads']['seated']));
        $this->postJson('/api/flows/nominate-judge/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('judicial_nominations')->count());
        $this->assertSame(0, DB::table('appointments')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [$court, , $region] = $this->realBench([$this->person('Ann'), $this->person('Di')]);
        $cy = $this->person('Cy');
        $this->resident($cy, $region);
        $residency = (string) DB::table('residency_confirmations')->where('user_id', $cy->id)->value('id');
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=judiciary.home.nominate&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertSame('nominate-judge', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('nominate-judge', '?subject=judiciary:'.$court, [
            'nominee' => ['id' => $residency, 'name' => 'Cy'],
            'statement' => $this->proofAnswers('nominate-judge')['statement'],
        ], 'stance');
        $this->assertContains('jn_you_not', $this->keys($walk['reads']['court']));
        $act = $walk['acts']['propose'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('chamber_vote_proposals')->count());
    }

    public function test_a_member_of_a_real_town_chamber_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$court] = $this->realBench([$ann, $this->person('Di')]);
        $this->actingAs($ann);
        $card = $this->getJson('/api/flows?surface=judiciary.home.nominate&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertTrue($card['may_act'], json_encode($card));
        $before = $this->everything();

        $walk = $this->walkMore('nominate-judge', self::P, $this->answers(), 'consent');
        $this->assertNotSame($court, $walk['reads']['court']['judiciary_id'], 'practice nominates to the sample court');
        $this->assertSame('accepted', $walk['acts']['vote']['status'], $this->told($walk['acts']['vote']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
