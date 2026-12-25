<?php

namespace Tests\Feature\Flows;

use App\Models\ChamberVote;
use App\Services\ChamberVoteService;
use App\Services\Flows\Civic\EmergencyPowersGuide;
use App\Services\Flows\Civic\SpeakerSessionFlow;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\SessionService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Lane GF9: the guided flow `emergency-powers` (a member declares an emergency; the chamber votes;
 * the power is renewed or ends by itself).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end in the sample chamber: a ten-day power for a natural disaster files through
 *     the real form (F-LEG-024), the chamber adopts it by two thirds of all serving members (F-LEG-004),
 *     and it is renewed (F-LEG-025) by a second vote. Then nothing stays;
 *   - practice: a sixty-day power cannot be renewed yet, and the engine says why;
 *   - real mode: a person with no seat in the chamber is told so, and the engine refuses the
 *     declaration with the reason;
 *   - a member who holds a real seat still practises, and the practice adds nothing;
 *   - lane Q2: in a two-chamber legislature the guides state each chamber's own numbers, read from
 *     the owners the real vote and the real session use (ChamberVoteService::lanesFor,
 *     SessionService::quorumPlan), never one number for the whole legislature.
 */
class EmergencyPowersFlowTest extends TestCase
{
    use MoreFlowSupport;

    private const P = '?mode=practice';

    private const DRAFT = ['label' => 'River flood', 'methods' => 'Close the river roads. Open the school as a shelter.'];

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
        $def = app(FlowRegistry::class)->get('emergency-powers');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(EmergencyPowersGuide::KEYS);
    }

    public function test_practice_declares_adopts_and_renews_a_ten_day_power_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('emergency-powers', self::P, [
            'cause' => ['value' => 'natural-disaster'],
            'draft' => self::DRAFT + ['days' => 10],
            'stance' => ['value' => 'yes'],
            'next' => ['value' => 'renew'],
            'extend' => ['days' => 20],
            'renew-stance' => ['value' => 'yes'],
            'check' => $this->checks('emergency-powers'),
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $chamber = $walk['reads']['chamber'];
        $this->assertTrue($chamber['may_act'], json_encode($chamber));
        $this->assertSame(['need' => 4, 'count' => 4, 'n' => 5], $this->line($chamber, 'em_need')['args']);
        foreach (['declare' => 'F-LEG-024', 'vote' => 'F-LEG-004', 'renew' => 'F-LEG-025', 'renew-vote' => 'F-LEG-004'] as $step => $form) {
            $act = $walk['acts'][$step];
            $this->assertSame('accepted', $act['status'], $step.' '.$this->told($act));
            $this->assertSame($form, $act['form']);
            $this->assertTrue($act['practice']);
        }
        $this->assertContains('em_power', $this->keys($walk['reads']['result']), json_encode($walk['reads']['result']));
        $this->assertContains('em_power_renew_any', $this->keys($walk['reads']['result']));
        $this->assertContains('em_renewed', $this->keys($walk['reads']['renewed']), json_encode($walk['reads']['renewed']));
        $this->postJson('/api/flows/emergency-powers/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('emergency_powers')->count());
    }

    /** Ruling 2026-12-19 (`emergency-renewal-window`): a renewal is filed at any time while the power is in force. */
    public function test_practice_a_sixty_day_power_is_renewed_on_its_first_day(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();

        $walk = $this->walkMore('emergency-powers', self::P, [
            'cause' => ['value' => 'actual-invasion'],
            'draft' => self::DRAFT + ['days' => 60],
            'stance' => ['value' => 'no'],
            'next' => ['value' => 'renew'],
            'extend' => ['days' => 20],
            'renew-stance' => ['value' => 'yes'],
        ], 'end');
        $this->assertSame('accepted', $walk['acts']['vote']['status'], $this->told($walk['acts']['vote']));
        $this->assertContains('em_power_renew_any', $this->keys($walk['reads']['result']), json_encode($walk['reads']['result']));
        $renew = $walk['acts']['renew'];
        $this->assertSame('accepted', $renew['status'], $this->told($renew));
        $this->assertSame('F-LEG-025', $renew['form']);
        $this->assertSame('accepted', $walk['acts']['renew-vote']['status'], $this->told($walk['acts']['renew-vote']));
        $this->assertContains('em_renewed', $this->keys($walk['reads']['renewed']), json_encode($walk['reads']['renewed']));
        $this->assertSame($before, $this->everything());
    }

    /**
     * Work row W-0882: a power that is not renewed. The practice moves to the end date of the sample
     * power, the clock job CLK-03 ends it there, and the step shows the power as ended on that date.
     */
    public function test_practice_moves_to_the_end_date_of_a_power_that_was_not_renewed_and_shows_it_ended(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $today = now()->toDateString();
        $endDate = now()->addDays(10)->toDateString();

        $walk = $this->walkMore('emergency-powers', self::P, [
            'cause' => ['value' => 'natural-disaster'],
            'draft' => self::DRAFT + ['days' => 10],
            'stance' => ['value' => 'yes'],
            'next' => ['value' => 'end'],
            'check' => $this->checks('emergency-powers'),
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        // In force after the vote, with its end date ten days on.
        $result = $walk['reads']['result'];
        $this->assertTrue($result['active'], json_encode($result));
        $this->assertSame(['date' => $endDate], $this->line($result, 'em_power_ends')['args']);
        // No step of the renewal showed.
        foreach (['extend', 'renew', 'renew-stance', 'renew-vote', 'renewed'] as $step) {
            $this->assertArrayNotHasKey($step, $walk['acts'] + $walk['reads'], $step);
        }
        // The practice moved to the end date and the clock ended the power there.
        $lapse = $walk['acts']['lapse'];
        $this->assertSame('accepted', $lapse['status'], $this->told($lapse));
        $this->assertTrue($lapse['practice']);
        $this->assertSame($endDate, $lapse['ended_on']);
        $this->assertSame('CLK-03', $lapse['via_clock']);
        // The step shows the power as ended, on its end date, with no renewal.
        $ended = $walk['reads']['ended'];
        $this->assertFalse($ended['active'], json_encode($ended));
        $this->assertTrue($ended['ended']);
        $this->assertSame('expired', $ended['power_status']);
        $this->assertFalse($ended['renewed']);
        $this->assertSame($endDate, $ended['ended_on']);
        $this->assertNotSame($today, $ended['ended_on']);
        $this->assertSame(['date' => $endDate], $this->line($ended, 'em_power_ended')['args']);
        $this->assertContains('em_power_not_renewed', $this->keys($ended));
        $this->assertNotContains('em_power_ends', $this->keys($ended));
        $this->postJson('/api/flows/emergency-powers/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        // The clock of the box is as it was, and nothing stays.
        $this->assertSame($today, now()->toDateString());
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('emergency_powers')->count());
    }

    /** Work row W-0882: the move to the end date is a practice move. A real run has no such step, and the service refuses outside a practice. */
    public function test_the_move_to_the_end_date_is_refused_outside_a_practice_and_a_real_run_has_no_such_step(): void
    {
        $ann = $this->person('Ann');
        [$legislature] = $this->realChamber([$ann, $this->person('Bo')]);
        $out = app(EmergencyPowersGuide::class)->run('em.lapse', FlowHolder::person($ann), ['legislature_id' => $legislature]);
        $this->assertSame('refused', $out['status']);
        $def = app(FlowRegistry::class)->get('emergency-powers');
        $answers = ['next' => ['value' => 'end']];
        $this->assertNotContains('lapse', \App\Services\Flows\FlowPath::path($def, $answers, ['mode' => 'real']));
        $this->assertContains('ended', \App\Services\Flows\FlowPath::path($def, $answers, ['mode' => 'real']));
        $this->assertContains('lapse', \App\Services\Flows\FlowPath::path($def, $answers, ['mode' => 'practice']));
        $this->assertNotContains('renew', \App\Services\Flows\FlowPath::path($def, $answers, ['mode' => 'practice']));
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [$legislature] = $this->realChamber([$this->person('Ann'), $this->person('Cy')]);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=legislature.emergency-powers.declare&subject=legislature:'.$legislature)->assertOk()->json('flows.0');
        $this->assertSame('emergency-powers', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('emergency-powers', '?subject=legislature:'.$legislature, [
            'cause' => ['value' => 'natural-disaster'],
            'draft' => self::DRAFT + ['days' => 10],
        ], 'result');
        $this->assertContains('em_you_no_seat', $this->keys($walk['reads']['chamber']));
        $act = $walk['acts']['declare'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('chamber_vote_proposals')->count());
    }

    public function test_a_member_with_a_real_seat_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$legislature] = $this->realChamber([$ann, $this->person('Bo')]);
        $this->actingAs($ann);
        $before = $this->everything();

        $walk = $this->walkMore('emergency-powers', self::P, [
            'cause' => ['value' => 'natural-disaster'],
            'draft' => self::DRAFT + ['days' => 10],
            'stance' => ['value' => 'yes'],
        ], 'next');
        $this->assertNotSame($legislature, $walk['reads']['chamber']['legislature_id'], 'practice declares in the sample chamber');
        $this->assertSame('accepted', $walk['acts']['declare']['status'], $this->told($walk['acts']['declare']));
        $this->assertSame('accepted', $walk['acts']['vote']['status'], $this->told($walk['acts']['vote']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }

    public function test_a_two_chamber_legislature_is_told_each_chambers_own_numbers_from_the_owners_of_the_count(): void
    {
        $people = array_map(fn (string $n) => $this->person($n), ['Ann', 'Bo', 'Cy', 'Di', 'Ed', 'Fay', 'Gus']);
        [$legislature] = $this->realChamber($people);
        DB::table('legislatures')->where('id', $legislature)->update(['type_a_seats' => 5, 'type_b_seats' => 2]);
        DB::table('legislature_members')->where('legislature_id', $legislature)->whereIn('user_id', [$people[5]->id, $people[6]->id])
            ->update(['seat_type' => 'b']);
        $holder = FlowHolder::person($people[0]);
        $args = fn (array $read, string $key) => array_values(array_map(fn ($l) => (array) $l['args'],
            array_filter($read['lines'], fn ($l) => $l['key'] === $key)));

        // The declaration vote: each chamber against its own serving members (5 and 2), as the vote opens.
        $lanes = app(ChamberVoteService::class)->lanesFor(ChamberVote::BODY_LEGISLATURE, $legislature, 'emergency_invoke');
        $this->assertSame(['type_a', 'type_b'], array_keys($lanes));
        $this->assertSame([4, 2], [$lanes['type_a']['required_yes'], $lanes['type_b']['required_yes']], 'two thirds of 5; both of 2');
        $chamber = app(EmergencyPowersGuide::class)->run('em.chamber', $holder, ['legislature_id' => $legislature]);
        $this->assertSame([['need' => 4, 'count' => 4, 'n' => 5], ['need' => 2, 'count' => 2, 'n' => 2]], $args($chamber, 'em_need'));
        foreach (['em_lane_a', 'em_lane_b', 'em_two'] as $key) {
            $this->assertContains($key, $this->keys($chamber));
        }

        // The quorum of a session: a majority of each chamber, as SessionService opens it.
        $plan = SessionService::quorumPlan(\App\Models\Legislature::query()->findOrFail($legislature));
        $this->assertSame(['type_a' => 3, 'type_b' => 2], $plan['quorum_required_by_kind']);
        $speaker = app(SpeakerSessionFlow::class)->run('speaker.chamber', $holder, ['legislature_id' => $legislature]);
        $this->assertSame([['q' => 3, 'n' => 5], ['q' => 2, 'n' => 2]], $args($speaker, 'sp_quorum_rule'));
        foreach (['sp_lane_a', 'sp_lane_b', 'sp_two'] as $key) {
            $this->assertContains($key, $this->keys($speaker));
        }
        $this->assertKeysHaveWords(['em_lane_a', 'em_lane_b', 'em_two', 'gv_lane_a', 'gv_lane_b', 'gv_two']);
    }
}
