<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\Flows\Civic\BoardMeetingGuide;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0892: a chair and two members hold one real meeting of the board of an organization,
 * each one seeing their own next step.
 *
 *   - the two flow files are sound and every line key has its words;
 *   - the chair opens the meeting (F-ORG-013), gives the floor, votes and closes; a member raises a
 *     hand, holds the floor within one poll, makes the motion (F-ORG-012) and gives the floor back;
 *     the other member votes. At each point the three reads say three next steps of the same meeting;
 *   - only the members of the board vote on it, though the organization has more members;
 *   - a member does not close another's meeting or give the floor, and a person with no seat sees nothing of it.
 */
class BoardMeetingFlowTest extends TestCase
{
    use OrgFlowSupport;

    private const CH = '/api/flows/board-meeting-chair';

    private const MB = '/api/flows/board-meeting-member';

    private string $q = '';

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

    public function test_the_two_guides_are_sound_and_every_line_key_has_its_words(): void
    {
        foreach (['board-meeting-chair' => ['R-28'], 'board-meeting-member' => ['R-26', 'R-27']] as $flow => $who) {
            $def = app(FlowRegistry::class)->get($flow);
            $this->assertNotNull($def, $flow);
            $this->assertSame([], app(FlowValidator::class)->validate($def), $flow);
            $this->assertSame($who, $def['audience']);
        }
        $this->assertKeysHaveWords(BoardMeetingGuide::KEYS);
        foreach (['bm.chair', 'bm.floor', 'bm.result', 'bm.minutes'] as $svc) {
            $this->assertTrue(FlowActs::SERVICES[$svc]['live']);
            $this->assertFalse(FlowActs::SERVICES[$svc]['writes']);
        }
    }

    public function test_a_chair_and_two_members_hold_a_real_meeting_and_each_sees_their_own_next_step(): void
    {
        [$org, $board, $p] = $this->realBoard();
        $this->q = '?subject=board:'.$board;

        // Each person gets the card of their own place in the meeting.
        $cards = fn (User $u, string $s) => $this->as($u, fn () => array_column((array) $this->getJson('/api/flows?surface=organizations.board.'.$s.'&subject=board:'.$board)->assertOk()->json('flows'), 'id'));
        $this->assertSame([['board-meeting-chair'], []], [$cards($p['ann'], 'chair'), $cards($p['ann'], 'member')]);
        $this->assertSame([[], ['board-meeting-member']], [$cards($p['bo'], 'chair'), $cards($p['bo'], 'member')]);

        // Before the meeting opens.
        $this->assertNext($p, ['bm_next_open', 'bm_next_wait_open', 'bm_next_wait_open']);
        $cyA = $this->as($p['cy'], fn () => $this->poll(self::MB));

        // The chair opens the recorded meeting. One poll: a member's screen follows.
        $this->as($p['ann'], fn () => $this->answer(self::CH, 'plan', ['title' => 'March meeting', 'agenda' => "Opening hours\nNew lamps"]));
        $this->assertSame('F-ORG-013', $this->as($p['ann'], fn () => $this->accept(self::CH, 'open'))['form']);
        $meeting = DB::table('body_meetings')->sole();
        $this->assertSame(['board', $board, 'March meeting', 'open'], [$meeting->body_type, $meeting->body_id, $meeting->title, $meeting->status]);
        $this->assertSame(['Opening hours', 'New lamps'], json_decode($meeting->agenda, true));
        $cyB = $this->as($p['cy'], fn () => $this->poll(self::MB));
        $this->assertNotSame($cyA['live'], $cyB['live']);
        $this->assertNext($p, ['bm_next_close', 'bm_next_hand', 'bm_next_hand']);

        // Bo asks for the floor. The chair is told whose hand it is. The other member keeps an own next step.
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'hand'));
        $this->assertNext($p, ['bm_next_recognize', 'bm_next_wait_floor', 'bm_next_hand']);
        $this->as($p['bo'], fn () => $this->moveTo(self::MB, 'wait'));

        // The chair gives the floor: within one poll Bo's run stands on the floor step.
        $this->as($p['ann'], fn () => $this->accept(self::CH, 'recognize'));
        $this->assertSame('speak', $this->as($p['bo'], fn () => $this->poll(self::MB))['at']);
        $this->assertNext($p, ['bm_next_listen', 'bm_next_speak', 'bm_next_hand']);
        // Cy does not hold the floor and does not give it to anybody.
        $this->assertSame('refused', $this->as($p['cy'], fn () => $this->postJson(self::MB.'/acts/yield'.$this->q)->json('act.status')));
        $this->assertSame('refused', $this->as($p['cy'], fn () => $this->postJson(self::CH.'/acts/recognize'.$this->q)->json('act.status')));

        // Bo makes a motion in the meeting and gives the floor back.
        $this->as($p['bo'], fn () => $this->answer(self::MB, 'do', ['value' => 'propose']));
        $this->as($p['bo'], fn () => $this->answer(self::MB, 'text', ['text' => 'The bakery opens on Sundays.']));
        $this->assertSame('F-ORG-012', $this->as($p['bo'], fn () => $this->accept(self::MB, 'propose'))['form']);
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'yield'));
        $motion = DB::table('body_motions')->sole();
        $this->assertSame([$meeting->id, (string) $p['bo']->id, 3], [$motion->meeting_id, $motion->proposed_by, (int) $motion->serving]);
        $voters = json_decode($motion->voters, true);
        sort($voters);
        $seats = [(string) $p['ann']->id, (string) $p['bo']->id, (string) $p['cy']->id];
        sort($seats);
        $this->assertSame($seats, $voters, 'the people with a seat vote, and no other member of the organization');
        $this->assertNext($p, ['bm_next_vote', 'bm_next_vote', 'bm_next_vote']);

        // Bo and the chair vote. Each one's next step is their own.
        $this->vote($p['bo'], self::MB, 'yes');
        $this->assertNext($p, ['bm_next_vote', 'bm_next_hand', 'bm_next_vote']);
        $this->vote($p['ann'], self::CH, 'no');
        $this->assertNext($p, ['bm_next_wait_votes', 'bm_next_hand', 'bm_next_vote']);
        $this->vote($p['cy'], self::MB, 'yes');
        $this->assertSame('adopted', DB::table('body_motions')->value('status'));
        $this->assertNext($p, ['bm_next_close', 'bm_next_hand', 'bm_next_hand']);
        $done = $this->line($this->as($p['cy'], fn () => $this->read(self::MB, 'result')), 'bm_motion_done');
        $this->assertSame([2, 1, 'bm_result_adopted'], [$done['args']['yes'], $done['args']['no'], $done['keys']['result']]);

        // A member does not close the meeting of the chair. The chair closes it, and the minutes hold the record.
        $this->assertSame('refused', $this->as($p['cy'], fn () => $this->postJson(self::CH.'/acts/close'.$this->q)->json('act.status')));
        $this->as($p['ann'], fn () => $this->accept(self::CH, 'close'));
        $minutes = $this->as($p['ann'], fn () => $this->read(self::CH, 'minutes'));
        $this->assertTrue($minutes['found']);
        $this->assertStringContainsString('The bakery opens on Sundays.', $minutes['minutes']);
        $this->assertNext($p, ['bm_next_open', 'bm_next_wait_open', 'bm_next_wait_open']);

        // Every act went on the record under its form, and no act was a practice.
        $refs = DB::table('audit_log')->where('rejected', false)->whereIn('ref', ['F-ORG-012', 'F-ORG-013'])->pluck('ref')->countBy()->sortKeys()->all();
        $this->assertSame(['F-ORG-012' => 4, 'F-ORG-013' => 2], $refs);
        $this->assertSame([], $this->reported);
    }

    public function test_a_person_with_no_seat_is_told_so_and_learns_nothing_of_a_private_meeting(): void
    {
        [$org, $board, $p] = $this->realBoard();
        $this->q = '?subject=board:'.$board;
        $this->as($p['ann'], fn () => $this->answer(self::CH, 'plan', ['title' => 'Closed talk']));
        $this->as($p['ann'], fn () => $this->accept(self::CH, 'open'));
        $dee = $this->person('Dee');
        $this->member($org, $dee);
        $got = $this->as($dee, fn () => $this->read(self::MB, 'floor'));
        $this->assertSame(['guest', false, 'bm_next_guest'], [$got['role'], $got['may_act'], $got['next']]);
        $this->assertStringNotContainsString('Closed talk', json_encode($got));
        foreach (['hand', 'cast'] as $step) {
            if ($step === 'cast') {
                $this->as($dee, fn () => $this->answer(self::MB, 'value', ['value' => 'yes']));
            }
            $this->assertSame('refused', $this->as($dee, fn () => $this->postJson(self::MB.'/acts/'.$step.$this->q)->assertOk()->json('act.status')), $step);
        }
        $this->assertSame(0, DB::table('body_motion_votes')->count());
        $this->assertSame([], $this->reported);
    }

    // ------------------------------------------------------------------ helpers

    private function as(User $user, \Closure $fn): mixed
    {
        $this->actingAs($user);

        return $fn();
    }

    private function read(string $flow, string $step): array
    {
        return $this->getJson($flow.'/steps/'.$step.$this->q)->assertOk()->json();
    }

    private function poll(string $flow): array
    {
        return $this->getJson($flow.$this->q)->assertOk()->json();
    }

    private function moveTo(string $flow, string $step): void
    {
        $this->putJson($flow.'/position'.$this->q, ['at' => $step])->assertOk()->assertJsonPath('at', $step);
    }

    private function answer(string $flow, string $step, array $answer): void
    {
        $this->putJson($flow.'/answer'.$this->q, ['step' => $step, 'answer' => $answer])->assertOk();
    }

    private function accept(string $flow, string $step): array
    {
        $act = $this->postJson($flow.'/acts/'.$step.$this->q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'] ?? null, $flow.' '.$step.': '.$this->told($act));
        $this->assertArrayNotHasKey('practice', $act);

        return $act;
    }

    private function vote(User $user, string $flow, string $value): void
    {
        $this->as($user, function () use ($flow, $value) {
            $this->answer($flow, 'value', ['value' => $value]);
            $this->accept($flow, 'cast');
        });
    }

    /** The next step the chair and the two members each read now, from the first step of their own guide. */
    private function assertNext(array $p, array $next): void
    {
        $this->assertSame($next, [
            $this->as($p['ann'], fn () => $this->read(self::CH, 'board'))['next'],
            $this->as($p['bo'], fn () => $this->read(self::MB, 'question'))['next'],
            $this->as($p['cy'], fn () => $this->read(self::MB, 'question'))['next'],
        ]);
    }

    /**
     * A real organization with a seated board of three: ann is the chair, bo sits for the owners, cy for the workers.
     *
     * @return array{string, string, array<string, User>}
     */
    private function realBoard(): array
    {
        $p = ['ann' => $this->person('Ann'), 'bo' => $this->person('Bo'), 'cy' => $this->person('Cy')];
        $place = $this->realPlace('Riverton', array_values($p));
        $org = $this->realOrg($place, null, 'member_owned');
        $this->member($org, $this->person('Other owner'));
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'organizations', 'boardable_id' => $org, 'owner_seats' => 2,
            'worker_seats' => 0, 'worker_headcount' => 0, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach (array_values($p) as $i => $user) {
            $seat = (string) Str::uuid();
            DB::table('board_seats')->insert(['id' => $seat, 'board_id' => $board, 'seat_class' => $i < 2 ? 'owner_elected' : 'worker_elected',
                'seat_no' => $i + 1, 'holder_user_id' => $user->id, 'is_chair' => $i === 0, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
            if ($i === 0) {
                DB::table('boards')->where('id', $board)->update(['chair_seat_id' => $seat]);
            }
        }
        DB::table('organizations')->where('id', $org)->update(['board_id' => $board]);

        return [$org, $board, $p];
    }
}
