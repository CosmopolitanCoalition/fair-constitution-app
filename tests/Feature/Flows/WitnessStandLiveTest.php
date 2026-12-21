<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CourtRoomGuide;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowLive;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Rooms\LiveFloorService;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Flows\Concerns\CourtRoomFixture;
use Tests\TestCase;

/**
 * Work row W-0891: in a real hearing a judge puts a person on the stand from the hearing guide,
 * and that person's open witness guide shows the stand view within one poll.
 *
 * The poll is the page's GET of the run (resources/js/flows/follow.js); FlowLive answers it.
 * Runs on the sqlite fixture tables made from the baseline (Concerns/CourtRoomFixture).
 */
class WitnessStandLiveTest extends TestCase
{
    use CourtRoomFixture;

    private const W = '/api/flows/witness-testimony';

    private const H = '/api/flows/court-hearing';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCourtRoom();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_hearing_guide_holds_the_stand_steps_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('court-hearing');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame([], app(FlowValidator::class)->validate(app(FlowRegistry::class)->get('witness-testimony')));
        // The stand steps show when the hearing is open, in a real run and in a practice run.
        foreach (['real', 'practice'] as $mode) {
            $facts = ['mode' => $mode, 'subject' => ['named' => true]];
            $this->assertSame([], array_values(array_intersect(FlowPath::path($def, [], $facts), ['stand-room', 'call-stand'])), $mode);
            $path = FlowPath::path($def, ['open' => ['status' => 'accepted']], $facts);
            $this->assertSame(['stand-room', 'call-stand'], array_values(array_intersect($path, ['stand-room', 'call-stand'])), $mode);
        }
        $this->assertTrue(FlowActs::SERVICES['court.floor']['live']);
        $this->assertTrue(FlowActs::SERVICES['witness.room']['live']);
        $civic = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_civic_a.json')), true);
        foreach (CourtRoomGuide::FLOOR_KEYS as $key) {
            $this->assertIsString($civic[$key] ?? null, 'c_flow_civic_a.'.$key);
        }
        $court2 = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_court2.json')), true);
        $this->assertIsString($court2['cr_wt_stand_now'] ?? null);
    }

    public function test_a_judge_puts_a_person_on_the_stand_from_the_hearing_guide_and_the_open_witness_guide_shows_the_stand_view_within_one_poll(): void
    {
        [$case, , $judges] = $this->realCourt('paneled');
        $q = '?subject=case:'.$case;
        $zed = $this->person('Zed');
        $handle = app(MatrixPostingGateService::class)->matrixUserId($zed);
        // The presiding judge opens the hearing from the hearing guide (F-JDG-011).
        $this->openHearing($judges['ann'], $q);

        // The witness opens the witness guide, raises a hand in the court room, and waits on the room step.
        $this->actingAs($zed);
        $act = $this->postJson(self::W.'/acts/hand'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->putJson(self::W.'/position'.$q, ['at' => 'room'])->assertOk()->assertJsonPath('at', 'room');
        $before = $this->getJson(self::W.$q)->assertOk()->json();
        $this->assertSame('room', $before['at']);
        $this->assertIsString($before['live']);
        $room = $this->getJson(self::W.'/steps/room'.$q)->assertOk()->json();
        $this->assertContains('cr_wt_hand_up', $this->keys($room));
        $this->assertNotContains('cr_wt_stand_now', $this->keys($room));
        $this->assertFalse($room['on_stand']);
        // A poll with no event: the same stamp, the same step.
        $this->assertSame([$before['at'], $before['live']], array_values(array_intersect_key($this->getJson(self::W.$q)->assertOk()->json(), ['at' => 1, 'live' => 1])));

        // A judge who does not preside sees the room and is told who calls. The room refuses that judge.
        $bo = FlowHolder::person($judges['bo']);
        $bench = app(CourtRoomGuide::class)->run('court.floor', $bo, ['case_id' => $case]);
        $this->assertSame(1, $bench['waiting']);
        $this->assertFalse($bench['may_act']);
        $this->assertContains('court_fl_not_presiding', array_column($bench['lines'], 'key'));
        $refused = app(CourtRoomGuide::class)->run('court.call', $bo, ['case_id' => $case]);
        $this->assertSame('refused', $refused['status']);
        $this->assertNull(app(LiveFloorService::class)->state(app(LiveFloorService::class)->key('case', $case))['activeWitness'] ?? null);

        // The presiding judge, in the hearing guide: the room, then the call.
        $this->actingAs($judges['ann']);
        $bench = $this->getJson(self::H.'/steps/stand-room'.$q)->assertOk()->json();
        $this->assertTrue($bench['may_act'], json_encode($bench));
        $this->assertNull($bench['stand']);
        $this->assertContains('court_fl_you_preside', $this->keys($bench));
        $this->assertContains('court_fl_next_call', $this->keys($bench));
        $this->assertSame(['n' => 1], $this->line($bench, 'court_fl_waiting')['args']);
        $call = $this->postJson(self::H.'/acts/call-stand'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $call['status'], $this->told($call));
        $floor = app(LiveFloorService::class);
        $this->assertSame($handle, $floor->state($floor->key('case', $case))['activeWitness']);
        $bench = $this->getJson(self::H.'/steps/stand-room'.$q)->assertOk()->json();
        $this->assertNotNull($bench['stand']);
        $this->assertContains('court_fl_next_hear', $this->keys($bench));

        // One poll of the witness's open guide: the run stands on the stand step, and the stamp changed.
        $this->actingAs($zed);
        $after = $this->getJson(self::W.$q)->assertOk()->json();
        $this->assertSame('stand', $after['at']);
        $this->assertNotSame($before['live'], $after['live']);
        // The stand view: the step the run stands on now.
        $room = $this->getJson(self::W.'/steps/stand'.$q)->assertOk()->json();
        $this->assertTrue($room['on_stand']);
        $this->assertContains('cr_wt_on_stand', $this->keys($room));
        $this->assertContains('cr_wt_stand_now', $this->keys($room));
        $this->assertSame($after['live'], $this->getJson(self::W.$q)->assertOk()->json('live'), 'no new event: the same stamp');
        $this->assertSame([], $this->reported);
    }

    public function test_nobody_waits_the_call_is_refused_and_a_closed_case_has_no_live_room(): void
    {
        [$case, , $judges] = $this->realCourt('paneled');
        $q = '?subject=case:'.$case;
        // Before the hearing opens the guide shows no stand step.
        $this->actingAs($judges['ann']);
        $this->assertNotSame(200, $this->getJson(self::H.'/steps/stand-room'.$q)->status());
        $this->openHearing($judges['ann'], $q);
        $bench = $this->getJson(self::H.'/steps/stand-room'.$q)->assertOk()->json();
        $this->assertSame(0, $bench['waiting']);
        $this->assertFalse($bench['may_act']);
        $this->assertContains('court_fl_next_wait', $this->keys($bench));
        $act = $this->postJson(self::H.'/acts/call-stand'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertSame('Nobody waits in this court room now.', $act['reason']);
        // A closed case has no live room.
        [$closed, , $bench2] = $this->realCourt('closed');
        $read = app(CourtRoomGuide::class)->run('court.floor', FlowHolder::person($bench2['ann']), ['case_id' => $closed]);
        $this->assertContains('court_fl_closed', array_column($read['lines'], 'key'));
        $this->assertFalse($read['may_act']);
        $this->assertSame('refused', app(CourtRoomGuide::class)->run('court.call', FlowHolder::person($bench2['ann']), ['case_id' => $closed])['status']);
    }

    /** The judge holds the training of the judge track and opens the hearing through the hearing guide. */
    private function openHearing(\App\Models\User $judge, string $q): void
    {
        $track = (string) config('cga.education.gated_forms')['F-JDG-011'];
        app(\App\Services\AuditService::class)->append('education', 'education.training_completed', ['track_key' => $track], 'F-EDU-001', (string) $judge->id);
        $this->actingAs($judge);
        $act = $this->postJson(self::H.'/acts/open'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-JDG-011', $act['form']);
    }
}
