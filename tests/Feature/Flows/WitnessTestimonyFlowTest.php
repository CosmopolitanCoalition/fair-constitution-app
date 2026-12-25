<?php

namespace Tests\Feature\Flows;

use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Rooms\LiveFloorService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\CourtRoomFixture;
use Tests\TestCase;

/**
 * Lane GF6-A: the guided flow `witness-testimony`.
 *
 *   - practice, end to end: the sample case with its hearing open, the court room read, the hand
 *     raised through the room's own floor action (RoomFloorService::act raise), the presiding sample
 *     judge placing the person on the witness stand by script (action witness), the stand read back,
 *     the check and the completion. Then nothing stays: no row, and no floor state in the real cache;
 *   - real mode: the court room of a closed case refuses the hand with the reason; the court room of
 *     an open case takes it, and the person waits in its queue.
 */
class WitnessTestimonyFlowTest extends TestCase
{
    use CourtRoomFixture;

    private const F = 'witness-testimony';

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCourtRoom();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_practice_raises_a_hand_takes_the_stand_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $this->walk(self::F, ['what', 'room']);
        $room = $this->getJson('/api/flows/witness-testimony/steps/room'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($room['may_act'], $this->told($room));
        $this->assertSame('heard', $room['case_status']);
        $this->assertContains('cr_wt_room_open', $this->keys($room));
        $this->assertSame(['n' => 0], $this->line($room, 'cr_wt_waiting_none')['args']);

        $this->walk(self::F, ['room', 'record', 'hand']);
        $act = $this->postJson('/api/flows/witness-testimony/acts/hand'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        // By script: the sample judge calls the person to the stand, then files the testimony on the docket (F-JDG-017).
        $this->assertSame([['Sample judge A', 'accepted', 'witness.stand'], ['Sample judge A', 'accepted', 'F-JDG-017']],
            array_map(fn ($o) => [$o['by'], $o['status'], $o['service'] ?? $o['form'] ?? null], $act['others']), $this->told($act['others']));

        $this->walk(self::F, ['hand', 'stand']);
        $stand = $this->getJson('/api/flows/witness-testimony/steps/stand'.self::P)->assertOk()->json();
        $this->assertTrue($stand['on_stand'], $this->told($stand));
        $this->assertContains('cr_wt_on_stand', $this->keys($stand));
        // Ruling 2026-12-19: the testimony of the hearing is kept on the docket of the case.
        $this->assertSame(['n' => 1], (array) $this->line($stand, 'cr_wt_kept')['args']);
        $this->walk(self::F, ['stand', 'speak', 'after']);
        $this->passCheck(self::F, 'after');

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('matrix_identities')->count());
    }

    /**
     * Ruling first-live-room (2026-12-19): the guide of a first live room is offered on the room page
     * until the person finished it once. It teaches the hand, the floor and the stand. It adds no
     * form: its one act is the hand of the room (the same floor action), in practice only.
     */
    public function test_the_first_live_room_guide_is_offered_until_the_person_finished_it_once(): void
    {
        $f = 'first-live-room';
        $def = app(\App\Services\Flows\FlowRegistry::class)->get($f);
        $this->assertSame([], app(\App\Services\Flows\FlowValidator::class)->validate($def), 'the flow file is sound');
        $this->assertSame(['what', 'hand', 'floor', 'follows', 'controls', 'speakers', 'recording', 'streams', 'stand', 'kept', 'check'], array_column($def['steps'], 'id'));
        $acts = array_values(array_filter($def['steps'], fn ($s) => $s['kind'] === 'act'));
        $this->assertSame([['witness.hand', null]], array_map(fn ($s) => [$s['act']['service'] ?? null, $s['act']['form'] ?? null], $acts), 'no form is filed');

        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $cards = fn () => array_column($this->getJson('/api/flows?surface=rooms.live.first')->assertOk()->json('flows'), 'id');
        $this->assertSame([$f], $cards(), 'offered on the room page of a chamber, a committee or a court');

        $before = $this->everything();
        $head = $this->chainHead();
        $this->walk($f, ['what', 'hand']);
        $act = $this->postJson('/api/flows/'.$f.'/acts/hand'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame([['Sample judge A', 'accepted', 'witness.stand']], array_map(fn ($o) => [$o['by'], $o['status'], $o['service']], $act['others']));
        $this->walk($f, ['hand', 'floor', 'follows', 'controls', 'speakers', 'recording', 'streams', 'stand', 'kept']);
        $this->passCheck($f, 'kept');
        $this->assertSame($before, $this->everything(), 'the practice leaves no row');
        $this->assertSame($head, $this->chainHead());

        $this->assertSame([], $cards(), 'not offered again after it is finished');
        $this->actingAs($this->person('Bo'));
        $this->assertSame([$f], $cards(), 'another person still gets the offer');
        $this->assertSame([], $this->reported);
    }

    public function test_real_mode_refuses_the_hand_in_a_closed_court_room_and_takes_it_in_an_open_one(): void
    {
        [$case] = $this->realCourt('closed');
        $q = '?subject=case:'.$case;
        $zed = $this->person('Zed');
        $this->actingAs($zed);

        $read = $this->getJson('/api/flows/witness-testimony/steps/room'.$q)->assertOk()->json();
        $this->assertFalse($read['may_act']);
        $this->assertContains('cr_wt_room_closed', $this->keys($read));
        $act = $this->postJson('/api/flows/witness-testimony/acts/hand'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertSame('This institution is closed for live floor actions.', $act['reason']);

        [$open] = $this->realCourt('heard');
        $q = '?subject=case:'.$open;
        $act = $this->postJson('/api/flows/witness-testimony/acts/hand'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $floor = app(LiveFloorService::class);
        $handle = app(MatrixPostingGateService::class)->matrixUserId($zed);
        $this->assertSame([$handle], array_column($floor->state($floor->key('case', $open))['queue'], 'handle'));
        $read = $this->getJson('/api/flows/witness-testimony/steps/room'.$q)->assertOk()->json();
        $this->assertContains('cr_wt_hand_up', $this->keys($read));
        $this->assertSame([['key' => 'cr_link_room', 'href' => '/rooms/court/'.$open]], $read['links']);
        Cache::flush();
    }
}
