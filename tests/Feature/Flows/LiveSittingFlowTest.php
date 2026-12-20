<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\Flows\Civic\SittingGuide;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowLive;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work rows W-0889 and W-0890: one real sitting of a chamber, seen by each person in it.
 *
 *   - W-0889: two signed-in members and the Speaker each see their own next step for the same
 *     sitting, and a recognition by the Speaker changes the member screens within one poll
 *     (the poll is the page's GET of the run, flows/follow.js; FlowLive answers it);
 *   - W-0890: in one real sitting the Speaker, a member and a clerk each see their own next step;
 *     the member raises a hand and sees the recognition within one poll; the clerk view drafts
 *     the minutes;
 *   - the flow files are sound, every line key has its words, and a practice run has no live room.
 *
 * Runs on the sqlite fixture tables made from the baseline (Concerns/CivicFlowFixture, BaselineTables).
 */
class LiveSittingFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const SP = '/api/flows/speaker-session';

    private const MB = '/api/flows/sitting-member';

    private const CL = '/api/flows/sitting-clerk';

    private string $q = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'clock_timers', 'matrix_identities', 'social_profiles']);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_sitting_guides_are_sound_and_every_line_key_has_its_words(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_leg.json')), true);
        foreach (['sitting-member' => ['R-09'], 'sitting-clerk' => ['R-29', 'R-10'], 'speaker-session' => ['R-10']] as $flow => $who) {
            $def = app(FlowRegistry::class)->get($flow);
            $this->assertNotNull($def, $flow);
            $this->assertSame([], app(FlowValidator::class)->validate($def), $flow);
            $this->assertSame($who, $def['audience']);
        }
        foreach (SittingGuide::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_leg.'.$key);
        }
        // The reads of the sitting are live; the acts of the floor are not reads.
        foreach (['sit.floor', 'sit.chair', 'sit.desk', 'sit.minutes'] as $svc) {
            $this->assertTrue(FlowActs::SERVICES[$svc]['live']);
            $this->assertFalse(FlowActs::SERVICES[$svc]['writes']);
        }
        $member = app(FlowRegistry::class)->get('sitting-member');
        foreach (['floor', 'wait', 'speak'] as $step) {
            $this->assertSame('sit.floor', FlowLive::service(collect($member['steps'])->firstWhere('id', $step)));
        }
        $this->assertNull(FlowLive::service(collect($member['steps'])->firstWhere('id', 'hand')));
        // The Speaker's guide holds the floor steps in a real run and in a practice run.
        $speaker = app(FlowRegistry::class)->get('speaker-session');
        foreach (['real', 'practice'] as $mode) {
            $path = \App\Services\Flows\FlowPath::path($speaker, [], ['mode' => $mode, 'subject' => ['named' => true]]);
            $this->assertSame(['floor', 'recognize'], array_values(array_intersect($path, ['floor', 'recognize'])), $mode);
        }
    }

    /** Work row W-0889. */
    public function test_two_members_and_the_speaker_see_their_own_next_step_and_a_recognition_changes_the_member_screens_within_one_poll(): void
    {
        [$legislature, $p] = $this->realChamber();
        $this->q = '?subject=legislature:'.$legislature;
        $this->openSitting($p['ann']);

        // The same sitting, three people, three next steps.
        $bo = $this->as($p['bo'], fn () => $this->read(self::MB, 'floor'));
        $this->assertSame(['member', 'open', 'sit_next_present'], [$bo['role'], $bo['session'], $bo['next']]);
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'present'));
        $this->as($p['cy'], fn () => $this->accept(self::MB, 'present'));
        $this->as($p['ann'], fn () => $this->accept(self::SP, 'present'));
        $this->as($p['ann'], fn () => $this->accept(self::SP, 'count'));
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'hand'));

        $ann = $this->as($p['ann'], fn () => $this->read(self::SP, 'floor'));
        $bo = $this->as($p['bo'], fn () => $this->read(self::MB, 'wait'));
        $cy = $this->as($p['cy'], fn () => $this->read(self::MB, 'floor'));
        $this->assertSame(['speaker', 'member', 'member'], [$ann['role'], $bo['role'], $cy['role']]);
        $this->assertSame(['sit_next_recognize', 'sit_next_wait_floor', 'sit_next_hand'], [$ann['next'], $bo['next'], $cy['next']]);
        $this->assertSame([1, 1, 1], [$ann['queue'], $bo['queue'], $cy['queue']], 'the three screens read one queue');
        $this->assertSame([3, 3, 3], [$ann['present'], $bo['present'], $cy['present']]);
        $this->assertSame(1, $this->line($bo, 'sit_hand_up')['args']['place']);
        $this->assertTrue($ann['may_act']);

        // The two member pages stand on their steps. Each poll answers the run with the stamp of the sitting.
        $this->as($p['bo'], fn () => $this->moveTo(self::MB, 'wait'));
        $boBefore = $this->as($p['bo'], fn () => $this->poll(self::MB));
        $cyBefore = $this->as($p['cy'], fn () => $this->poll(self::MB));
        $this->assertSame(['wait', 'floor'], [$boBefore['at'], $cyBefore['at']]);
        $this->assertSame($boBefore['live'], $this->as($p['bo'], fn () => $this->poll(self::MB))['live'], 'nothing happened: the same stamp');

        // The Speaker recognises the next hand from the Speaker's guide.
        $this->as($p['ann'], fn () => $this->accept(self::SP, 'recognize'));

        // One poll of each member page.
        $boAfter = $this->as($p['bo'], fn () => $this->poll(self::MB));
        $cyAfter = $this->as($p['cy'], fn () => $this->poll(self::MB));
        // Bo holds the floor: the run stands on the floor step, and its screen says so.
        $this->assertSame('speak', $boAfter['at']);
        $this->assertNotSame($boBefore['live'], $boAfter['live']);
        $bo = $this->as($p['bo'], fn () => $this->read(self::MB, 'speak'));
        $this->assertTrue($bo['on_floor']);
        $this->assertSame(['seconds' => 120], $this->line($bo, 'sit_floor_you')['args']);
        $this->assertSame('sit_next_speak', $bo['next']);
        // Cy stays on the same step. The stamp changed, so the page reads the step again: it names who holds the floor.
        $this->assertSame('floor', $cyAfter['at']);
        $this->assertNotSame($cyBefore['live'], $cyAfter['live']);
        $cy = $this->as($p['cy'], fn () => $this->read(self::MB, 'floor'));
        $this->assertContains('sit_floor_other', $this->keys($cy));
        $this->assertSame(0, $cy['queue']);
        $this->assertFalse($cy['on_floor']);
        // The Speaker's own next step changed too.
        $this->assertSame('sit_next_listen', $this->as($p['ann'], fn () => $this->read(self::SP, 'floor'))['next']);

        // Bo gives the floor back: Cy's screen changes again within one poll.
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'yield'));
        $cyLast = $this->as($p['cy'], fn () => $this->poll(self::MB));
        $this->assertNotSame($cyAfter['live'], $cyLast['live']);
        $this->assertContains('sit_floor_none', $this->keys($this->as($p['cy'], fn () => $this->read(self::MB, 'floor'))));
        $this->assertSame([], $this->reported);
    }

    /** Work row W-0890. */
    public function test_the_speaker_a_member_and_a_clerk_follow_one_sitting_and_the_clerk_view_drafts_the_minutes(): void
    {
        [$legislature, $p] = $this->realChamber();
        $this->q = '?subject=legislature:'.$legislature;
        $di = $this->clerk($legislature);

        // The cards: the member's guide for a member, the clerk's guide for the clerk.
        $card = fn (User $u, string $surface) => $this->as($u, fn () => array_column((array) $this->getJson('/api/flows?surface=legislature.session.'.$surface.'&subject=legislature:'.$legislature)->assertOk()->json('flows'), 'id'));
        $this->assertSame([['sitting-member'], []], [$card($p['bo'], 'member'), $card($di, 'member')]);
        $this->assertSame([['sitting-clerk'], []], [$card($di, 'clerk'), $card($p['bo'], 'clerk')]);

        // Before the sitting opens.
        $this->assertSame('sit_next_open', $this->as($p['ann'], fn () => $this->read(self::SP, 'floor'))['next']);
        $this->assertSame('sit_next_wait_open', $this->as($p['bo'], fn () => $this->read(self::MB, 'floor'))['next']);
        $this->assertSame('sit_next_desk_wait', $this->as($di, fn () => $this->read(self::CL, 'desk'))['next']);
        $clerkBefore = $this->as($di, fn () => $this->poll(self::CL));
        $this->assertSame('desk', $clerkBefore['at']);

        $this->openSitting($p['ann']);
        // One poll: the clerk's screen follows the opening.
        $clerkOpen = $this->as($di, fn () => $this->poll(self::CL));
        $this->assertNotSame($clerkBefore['live'], $clerkOpen['live']);

        // One real sitting, three people, three next steps.
        $ann = $this->as($p['ann'], fn () => $this->read(self::SP, 'floor'));
        $bo = $this->as($p['bo'], fn () => $this->read(self::MB, 'floor'));
        $desk = $this->as($di, fn () => $this->read(self::CL, 'desk'));
        $this->assertSame(['speaker', 'member', 'clerk'], [$ann['role'], $bo['role'], $desk['role']]);
        $this->assertSame(['sit_next_count', 'sit_next_present', 'sit_next_desk_draft'], [$ann['next'], $bo['next'], $desk['next']]);
        $this->assertSame(['open', 'open', 'open'], [$ann['session'], $bo['session'], $desk['session']]);

        // The member marks presence and raises a hand. The act screen still shows.
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'present'));
        $this->as($p['cy'], fn () => $this->accept(self::MB, 'present'));
        $this->as($p['ann'], fn () => $this->accept(self::SP, 'present'));
        $this->as($p['ann'], fn () => $this->accept(self::SP, 'count'));
        $this->as($p['bo'], fn () => $this->moveTo(self::MB, 'hand'));
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'hand'));
        $before = $this->as($p['bo'], fn () => $this->poll(self::MB));
        $this->assertSame('hand', $before['at'], 'the hand is up and the member has not gone on');
        $this->assertSame('sit_next_recognize', $this->as($p['ann'], fn () => $this->read(self::SP, 'floor'))['next']);

        // The Speaker recognises the member. One poll: the member's run stands on the floor step.
        $this->as($p['ann'], fn () => $this->accept(self::SP, 'recognize'));
        $after = $this->as($p['bo'], fn () => $this->poll(self::MB));
        $this->assertSame('speak', $after['at']);
        $this->assertIsString($after['live']);
        $speak = $this->as($p['bo'], fn () => $this->read(self::MB, 'speak'));
        $this->assertContains('sit_floor_you', $this->keys($speak));
        $this->assertTrue($speak['on_floor']);

        // The clerk view drafts the minutes from the record.
        $this->as($di, fn () => $this->moveTo(self::CL, 'draft'));
        $draft = $this->as($di, fn () => $this->read(self::CL, 'draft'));
        $this->assertTrue($draft['found'], json_encode($draft));
        $this->assertSame(1, $draft['session_no']);
        $this->assertStringStartsWith('Minutes of session 1', $draft['draft']);
        $this->assertStringContainsString('3 of 5 serving members present', $draft['draft']);
        $this->assertSame(['p' => 3], $this->line($draft, 'sit_m_present')['args']);
        $this->assertSame($draft['draft'], $this->line($draft, 'sit_m_text')['args']['text']);
        // The draft follows the sitting: another member comes in, and the clerk's screen changes within one poll.
        $pollA = $this->as($di, fn () => $this->poll(self::CL));
        $this->as($p['eve'], fn () => $this->accept(self::MB, 'present'));
        $pollB = $this->as($di, fn () => $this->poll(self::CL));
        $this->assertSame(['draft', 'draft'], [$pollA['at'], $pollB['at']]);
        $this->assertNotSame($pollA['live'], $pollB['live']);
        $this->assertStringContainsString('4 of 5 serving members present', $this->as($di, fn () => $this->read(self::CL, 'draft'))['draft']);
        // The draft writes nothing: no minutes are published, the sitting is open.
        $this->assertSame('open', DB::table('legislature_sessions')->value('status'));
        $this->assertSame(0, DB::table('audit_log')->where('ref', 'F-SPK-009')->count());
        // A member who is no clerk is not given the draft.
        $this->assertFalse($this->as($p['bo'], fn () => $this->read(self::CL, 'draft'))['found']);
        $this->assertSame([], $this->reported);
    }

    public function test_a_person_with_no_seat_may_not_recognise_and_a_run_off_a_live_step_carries_no_stamp(): void
    {
        [$legislature, $p] = $this->realChamber();
        $this->q = '?subject=legislature:'.$legislature;
        $this->openSitting($p['ann']);
        $this->as($p['bo'], fn () => $this->accept(self::MB, 'hand'));
        // A member is not the Speaker: the room refuses the recognition.
        $act = $this->as($p['cy'], fn () => $this->postJson(self::SP.'/acts/recognize'.$this->q)->assertOk()->json('act'));
        $this->assertSame('refused', $act['status']);
        $this->assertSame(1, $this->as($p['cy'], fn () => $this->read(self::MB, 'floor'))['queue']);
        // A member who does not hold the floor cannot yield it.
        $this->assertSame('refused', $this->as($p['cy'], fn () => $this->postJson(self::MB.'/acts/yield'.$this->q)->assertOk()->json('act.status')));
        // A step with no live read: the poll answers the run with no stamp.
        $this->as($p['cy'], fn () => $this->moveTo(self::MB, 'value'));
        $this->assertArrayNotHasKey('live', $this->as($p['cy'], fn () => $this->poll(self::MB)));
        // A hand may be lowered through the room's own gate.
        $this->assertSame('accepted', app(SittingGuide::class)->run('sit.lower', \App\Services\Flows\FlowHolder::person($p['bo']), ['legislature_id' => $legislature])['status']);
        $this->assertSame(0, $this->as($p['cy'], fn () => $this->read(self::MB, 'floor'))['queue']);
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

    /** The poll of the flow page (flows/follow.js): the run, asked again. */
    private function poll(string $flow): array
    {
        return $this->getJson($flow.$this->q)->assertOk()->json();
    }

    private function moveTo(string $flow, string $step): void
    {
        $this->putJson($flow.'/position'.$this->q, ['at' => $step])->assertOk()->assertJsonPath('at', $step);
    }

    private function accept(string $flow, string $step): array
    {
        $act = $this->postJson($flow.'/acts/'.$step.$this->q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'] ?? null, $flow.' '.$step.': '.$this->told($act));
        $this->assertArrayNotHasKey('practice', $act);

        return $act;
    }

    /** The Speaker calls and opens the sitting through the Speaker's guide (F-SPK-001). */
    private function openSitting(User $speaker): void
    {
        $this->as($speaker, fn () => $this->accept(self::SP, 'open'));
        $this->assertSame('open', DB::table('legislature_sessions')->value('status'));
    }

    /**
     * A real chamber of five; ann is its Speaker.
     *
     * @return array{string, array<string, User>}
     */
    private function realChamber(): array
    {
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $members = [];
        $ids = [];
        foreach (['ann', 'bo', 'cy', 'di', 'eve'] as $i => $name) {
            $members[$name] = $this->person(ucfirst($name));
            $ids[$name] = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $ids[$name], 'legislature_id' => $legislature, 'user_id' => $members[$name]->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
        }
        DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $ids['ann']]);

        return [$legislature, $members];
    }

    /** A person seated as staff of the administrative office of the legislature (R-29). */
    private function clerk(string $legislature): User
    {
        $user = $this->person('Dana');
        $office = (string) Str::uuid();
        DB::table('admin_offices')->insert(['id' => $office, 'legislature_id' => $legislature, 'status' => 'staffed']);
        DB::table('appointments')->insert(['id' => (string) Str::uuid(), 'appointable_type' => 'admin_offices', 'appointable_id' => $office,
            'nominee_user_id' => $user->id, 'status' => 'seated']);

        return $user;
    }
}
