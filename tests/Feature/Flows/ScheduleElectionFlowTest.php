<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\ElectionScheduleGuide;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane GF14: the guided flow `schedule-election` (a seated member of an election board sets the four
 * dates of an election, F-ELB-001, inside the rules of the place and the chamber's term).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample election: the order files through the real form and its
 *     gates and the election holds the dates. Then nothing stays;
 *   - real mode: a person with no seat on the board is told so, and the engine refuses with the reason;
 *   - a member of a real board still practises, and the practice adds nothing.
 */
class ScheduleElectionFlowTest extends TestCase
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
        $this->assertSoundFlow('schedule-election', ElectionScheduleGuide::WHO, ElectionScheduleGuide::KEYS);
    }

    public function test_practice_sets_the_dates_of_the_sample_election_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('schedule-election', self::P, $this->proofAnswers('schedule-election') + ['check' => $this->checks('schedule-election')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $election = $walk['reads']['election'];
        $this->assertTrue($election['may_act'], json_encode($election));
        $this->assertContains('es_no_dates', $this->keys($election));
        $this->assertSame(['approval' => 30, 'count' => 30, 'window' => 14], $this->line($election, 'es_rules')['args']);
        $act = $walk['acts']['order'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-ELB-001', $act['form']);
        $this->assertTrue($act['practice']);
        $dates = $walk['reads']['dates'];
        $args = $this->line($dates, 'es_dates_now')['args'];
        $this->assertSame(now()->addDays(30)->toDateString(), $args['cutoff'], json_encode($dates));
        $this->assertSame(now()->addDays(44)->toDateString(), $args['closes']);
        $this->postJson('/api/flows/schedule-election/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('elections')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [$board, $election] = $this->realBoard(null);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=elections.board&subject=election_board:'.$board)->assertOk()->json('flows');
        $card = collect($card)->firstWhere('id', 'schedule-election');
        $this->assertNotNull($card);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('schedule-election', '?subject=election_board:'.$board, $this->proofAnswers('schedule-election'), 'dates');
        $this->assertContains('es_you_not', $this->keys($walk['reads']['election']));
        $act = $walk['acts']['order'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertNull(DB::table('elections')->where('id', $election)->value('finalist_cutoff_at'));
    }

    public function test_a_member_of_a_real_board_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$board, $election] = $this->realBoard($ann);
        $this->actingAs($ann);
        $card = collect($this->getJson('/api/flows?surface=elections.board&subject=election_board:'.$board)->assertOk()->json('flows'))
            ->firstWhere('id', 'schedule-election');
        $this->assertTrue($card['may_act'], json_encode($card));
        $before = $this->everything();

        $walk = $this->walkMore('schedule-election', self::P, $this->proofAnswers('schedule-election'), 'check');
        $this->assertNotSame($election, $walk['reads']['election']['election_id'], 'practice sets the dates of the sample election');
        $this->assertSame('accepted', $walk['acts']['order']['status'], $this->told($walk['acts']['order']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
