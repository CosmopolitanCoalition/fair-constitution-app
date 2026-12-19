<?php

namespace Tests\Feature;

use App\Models\GuestCallSeat;
use App\Models\Invite;
use App\Services\Matrix\LiveKitTokenService;
use App\Services\Matrix\MatrixClientService;
use App\Services\Rooms\GuestCalls;
use App\Services\Rooms\LiveFloorService;
use App\Services\Rooms\PublicRoomNames;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Rooms\GuestCallFixture;
use Tests\TestCase;

/**
 * Setup flow 17 to 20 (W-0782 to W-0785): the guest seat, its links and its routes. Runs on the
 * sqlite fixture connection (Tests\Feature\Rooms\GuestCallFixture).
 */
class GuestCallSeatTest extends TestCase
{
    use GuestCallFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGuestCalls();
    }

    public function test_a_guest_link_lives_for_the_life_the_host_picks(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        Carbon::setTestNow('2027-01-10 10:00:00');

        $call = $this->makeLink($host, $room, 'call');
        $day = $this->makeLink($host, $room, '24h');
        $week = $this->makeLink($host, $room, '7d', true);

        $this->assertSame('2027-01-10T22:00:00+00:00', $call['expires_at']);
        $this->assertSame('2027-01-11T10:00:00+00:00', $day['expires_at']);
        $this->assertSame('2027-01-17T10:00:00+00:00', $week['expires_at']);
        $this->assertFalse($call['admit_each']);
        $this->assertTrue($week['admit_each']);
        $invite = Invite::query()->findOrFail($call['id']);
        $this->assertSame(Invite::KIND_GUEST_CALL, $invite->kind);
        $this->assertSame(['room_kind' => 'legislature', 'room_id' => $room['id']], array_intersect_key($invite->destination, ['room_kind' => 1, 'room_id' => 1]));
        $this->assertSame($room['path'], $invite->destination['path']);
        // W-0777: the link starts with the box address. At localhost with no other address, the note says so.
        $this->assertStringStartsWith(rtrim(url('/'), '/').'/i/', $call['url']);
        $this->assertSame('localhost_only', $call['note']);
        Carbon::setTestNow();
    }

    public function test_a_guest_link_uses_the_home_network_address_at_localhost(): void
    {
        config(['cga.lan_url' => 'http://192.168.1.20:8080']);
        $host = $this->person('Hana');
        $link = $this->makeLink($host, $this->aRoom('legislature', [], [$host]));

        $this->assertStringStartsWith('http://192.168.1.20:8080/i/', $link['url']);
        $this->assertSame('lan', $link['note']);
    }

    public function test_a_private_room_always_admits_each_guest_and_only_a_member_makes_a_link(): void
    {
        $owner = $this->person('Olga');
        $stranger = $this->person('Sam');
        $room = $this->aRoom('private', [], [$owner], [$owner]);

        $link = $this->makeLink($owner, $room, 'call', false);
        $this->assertTrue($link['admit_each'], 'The admit switch is locked on in a private room.');

        $this->actingAs($stranger)->postJson('/rooms/guests/link', ['kind' => 'private', 'id' => $room['id'], 'life' => 'call'])
            ->assertStatus(422)->assertJsonPath('error', 'You cannot invite guests to this room.');
    }

    public function test_an_encrypted_or_closed_room_gets_no_link(): void
    {
        $host = $this->person('Hana');
        $encrypted = $this->aRoom('legislature', ['encrypted' => true], [$host]);
        $closed = $this->aRoom('court', ['open' => false], [$host]);

        $this->actingAs($host)->postJson('/rooms/guests/link', ['kind' => 'legislature', 'id' => $encrypted['id'], 'life' => 'call'])
            ->assertStatus(422)->assertJsonPath('error', 'An encrypted room never takes a guest.');
        $this->actingAs($host)->postJson('/rooms/guests/link', ['kind' => 'court', 'id' => $closed['id'], 'life' => 'call'])
            ->assertStatus(422)->assertJsonPath('error', 'This meeting is closed.');
        $this->actingAs($host)->postJson('/rooms/guests/link', ['kind' => 'court', 'id' => $closed['id'], 'life' => 'forever'])
            ->assertStatus(422);
        $this->assertSame(0, Invite::query()->count());
    }

    public function test_a_guest_joins_with_a_name_and_gets_a_pass_for_the_one_room(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));

        $this->joinAs($code, '  Ana  ')->assertOk()->assertJsonPath('next', '/guest-call');
        $seat = $this->seatOf('Ana');
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $seat->status);
        $this->assertTrue(GuestCallSeat::isGuestIdentity($seat->identity));
        $this->assertNull($seat->user_id);
        $this->assertSame(64, strlen($seat->browser_hash));
        $this->assertNotSame('127.0.0.1', $seat->address_hash, 'The address is never kept, only a salted hash.');
        $this->assertSame('/guest-call', session('url.intended'));
        $this->assertNull(session('pending_invite'), 'A guest link is not an invitation to make an account.');

        $state = $this->getJson('/guest-call/seat')->assertOk()->json();
        $this->assertSame('admitted', $state['status']);
        $this->assertSame('Ana', $state['name']);
        $this->assertTrue($state['room']['has_floor']);
        $this->assertFalse($state['ended']);

        $pass = $this->postJson('/guest-call/token')->assertOk()->json();
        $this->assertSame($seat->identity, $pass['identity']);
        $this->assertSame($room['matrix_room_id'], $pass['room']);
        $this->assertSame('wss://call.fixture.test', $pass['sfu_url']);
        $this->assertTrue($pass['can_publish']);
        $this->assertSame(['microphone', 'camera'], $pass['sources']);
        $claims = app(LiveKitTokenService::class)->verify($pass['token']);
        $this->assertSame('Ana (guest)', $claims['name']);
    }

    public function test_the_host_admits_or_refuses_a_waiting_guest(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room, 'call', true));

        $this->joinAs($code, 'Ana')->assertOk();
        $ana = $this->seatOf('Ana');
        $this->assertSame(GuestCallSeat::STATUS_WAITING, $ana->status);
        $this->postJson('/guest-call/token')->assertStatus(403)->assertJsonPath('message', 'The host will let you in.');
        $this->getJson('/guest-call/seat')->assertJsonPath('line', 'The host will let you in.');

        $panel = $this->actingAs($host)->getJson('/rooms/guests/panel?kind=legislature&id='.$room['id'])->assertOk()->json();
        $this->assertTrue($panel['is_host']);
        $this->assertSame(['Ana'], array_column($panel['waiting'], 'name'));
        $this->assertSame([], $panel['guests']);
        $this->actingAs($host)->postJson('/rooms/guests/'.$ana->id.'/admit')->assertOk();
        $this->actingAs($host)->postJson('/rooms/guests/'.$ana->id.'/admit')->assertStatus(409);

        $this->asGuest();
        $this->postJson('/guest-call/token')->assertOk();

        $this->newBrowser();
        $this->joinAs($code, 'Ben')->assertOk();
        $ben = $this->seatOf('Ben');
        $this->actingAs($host)->postJson('/rooms/guests/'.$ben->id.'/refuse')->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_REFUSED, $ben->fresh()->status);
        $this->joinAs($code, 'Ben')->assertStatus(403)->assertJsonPath('message', 'The host did not admit you.');
    }

    public function test_a_person_who_is_not_a_host_and_made_no_link_decides_nothing(): void
    {
        $host = $this->person('Hana');
        $other = $this->person('Omar');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room, 'call', true));
        $this->joinAs($code, 'Ana');
        $ana = $this->seatOf('Ana');

        foreach (['admit', 'refuse', 'remove', 'mute'] as $action) {
            $this->actingAs($other)->postJson('/rooms/guests/'.$ana->id.'/'.$action)->assertStatus(403);
        }
        $this->actingAs($other)->postJson('/rooms/guests/remove-all', ['kind' => 'legislature', 'id' => $room['id']])->assertStatus(403);
        $this->actingAs($other)->postJson('/rooms/guests/stop', ['kind' => 'legislature', 'id' => $room['id'], 'stopped' => true])->assertStatus(403);
        $this->actingAs($other)->postJson('/rooms/guests/links/'.Invite::query()->value('id').'/cancel')->assertStatus(403);
        $panel = $this->actingAs($other)->getJson('/rooms/guests/panel?kind=legislature&id='.$room['id'])->assertOk()->json();
        $this->assertFalse($panel['can_manage']);
        $this->assertSame([], $panel['links']);
        $this->assertSame([], $panel['waiting']);
        $this->assertSame(GuestCallSeat::STATUS_WAITING, $ana->fresh()->status);
    }

    public function test_the_person_who_made_the_link_decides_for_its_guests(): void
    {
        $host = $this->person('Hana');
        $maker = $this->person('Mia');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($maker, $room, 'call', true));
        $this->joinAs($code, 'Ana');

        $panel = $this->actingAs($maker)->getJson('/rooms/guests/panel?kind=legislature&id='.$room['id'])->assertOk()->json();
        $this->assertTrue($panel['can_manage']);
        $this->assertFalse($panel['is_host']);
        $this->assertCount(1, $panel['links']);
        $this->actingAs($maker)->postJson('/rooms/guests/'.$this->seatOf('Ana')->id.'/admit')->assertOk();
    }

    public function test_a_link_maker_removes_only_their_own_guests_and_never_stops_the_room(): void
    {
        $host = $this->person('Hana');
        $maker = $this->person('Mia');
        $room = $this->aRoom('legislature', [], [$host]);
        $this->joinAs($this->codeOf($this->makeLink($host, $room)), 'HostGuest');
        $this->newBrowser();
        $this->joinAs($this->codeOf($this->makeLink($maker, $room)), 'MakerGuest');

        $panel = $this->actingAs($maker)->getJson('/rooms/guests/panel?kind=legislature&id='.$room['id'])->assertOk()->json();
        $this->assertTrue($panel['can_manage']);
        $this->assertFalse($panel['can_stop']);
        $this->assertSame(['MakerGuest'], array_column($panel['guests'], 'name'));

        // The host stops new guests. The link maker can neither clear it nor set it.
        $this->actingAs($host)->postJson('/rooms/guests/stop', ['kind' => 'legislature', 'id' => $room['id'], 'stopped' => true])->assertOk();
        $this->actingAs($maker)->postJson('/rooms/guests/stop', ['kind' => 'legislature', 'id' => $room['id'], 'stopped' => false])->assertStatus(403);
        $this->assertTrue($this->calls->stopped($room));
        $this->assertTrue($this->actingAs($host)->getJson('/rooms/guests/panel?kind=legislature&id='.$room['id'])->json('can_stop'));

        // 'Remove all' from the link maker reaches the guests of their own link only.
        $this->actingAs($maker)->postJson('/rooms/guests/remove-all', ['kind' => 'legislature', 'id' => $room['id']])->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $this->seatOf('MakerGuest')->status);
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $this->seatOf('HostGuest')->status);

        // The host removes every guest of the room.
        $this->actingAs($host)->postJson('/rooms/guests/remove-all', ['kind' => 'legislature', 'id' => $room['id']])->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $this->seatOf('HostGuest')->status);
    }

    public function test_a_link_maker_still_removes_the_guests_of_a_link_that_ran_out(): void
    {
        $host = $this->person('Hana');
        $maker = $this->person('Mia');
        $room = $this->aRoom('legislature', [], [$host]);
        $link = $this->makeLink($maker, $room);
        $this->joinAs($this->codeOf($link), 'Ana');
        Invite::query()->whereKey($link['id'])->update(['expires_at' => now()->subMinute()]);

        $this->actingAs($maker)->postJson('/rooms/guests/remove-all', ['kind' => 'legislature', 'id' => $room['id']])->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $this->seatOf('Ana')->status);
    }

    public function test_the_owner_lists_and_removes_live_guest_seats_on_the_node_page(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('court', [], [$host]);
        $this->joinAs($this->codeOf($this->makeLink($host, $room)), 'Ana');
        $owner = $this->person('Owen');
        DB::table('users')->where('id', $owner->id)->update(['is_operator' => true]);

        $this->actingAs($host)->getJson('/node/guest-calls')->assertStatus(403);
        $list = $this->actingAs($owner->fresh())->getJson('/node/guest-calls')->assertOk()->json();
        $this->assertSame(['Ana'], array_column($list['seats'], 'name'));
        $this->assertSame($room['title'], $list['seats'][0]['room']['title']);
        $this->assertFalse($list['more']);
        $this->assertFalse($list['walk_in']);

        $seat = $this->seatOf('Ana');
        $this->actingAs($host)->postJson('/node/guest-calls/'.$seat->id.'/remove')->assertStatus(403);
        $this->actingAs($owner->fresh())->postJson('/node/guest-calls/'.$seat->id.'/remove')->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $seat->fresh()->status);
        $this->assertContains(['remove', $room['matrix_room_id'], $seat->identity], $this->admin->calls);
        $this->assertSame([], $this->actingAs($owner->fresh())->getJson('/node/guest-calls')->json('seats'));
    }

    public function test_a_name_is_short_plain_and_holds_no_link(): void
    {
        $host = $this->person('Hana');
        $code = $this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host])));

        $this->joinAs($code, '')->assertStatus(422);
        $this->joinAs($code, str_repeat('a', 41))->assertStatus(422);
        $this->joinAs($code, 'see www.example.com')->assertStatus(422)->assertJsonPath('errors.name.0', 'A name cannot hold a link.');
        $this->joinAs($code, 'https://x.test')->assertStatus(422);
        $this->joinAs($code, "Ana\u{202E}")->assertStatus(422)->assertJsonPath('errors.name.0', 'Type a plain name.');
        $this->assertSame(0, GuestCallSeat::query()->count());
    }

    public function test_the_cap_refuses_one_guest_too_many(): void
    {
        DB::table('instance_settings')->update(['guest_call_cap' => 1]);
        $host = $this->person('Hana');
        $code = $this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host])));
        $this->assertSame(1, $this->calls->cap());

        $this->joinAs($code, 'Ana')->assertOk();
        $this->newBrowser();
        $this->joinAs($code, 'Ben')->assertStatus(429)->assertJsonPath('message', 'This call has no more guest places.');
    }

    public function test_the_derived_cap_stays_between_the_floor_and_the_ceiling(): void
    {
        $cap = $this->calls->cap();
        $this->assertGreaterThanOrEqual(GuestCalls::CAP_FLOOR, $cap);
        $this->assertLessThanOrEqual(GuestCalls::CAP_CEILING, $cap);
    }

    public function test_stop_new_guests_refuses_new_guests_and_keeps_the_guests_in_the_call(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('court', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->joinAs($code, 'Ana')->assertOk();

        $this->actingAs($host)->postJson('/rooms/guests/stop', ['kind' => 'court', 'id' => $room['id'], 'stopped' => true])->assertOk();
        $this->asGuest();
        $this->postJson('/guest-call/token')->assertOk();
        $this->newBrowser();
        $this->joinAs($code, 'Ben')->assertStatus(403)->assertJsonPath('message', 'The host is not taking new guests.');

        $this->actingAs($host)->postJson('/rooms/guests/stop', ['kind' => 'court', 'id' => $room['id'], 'stopped' => false])->assertOk();
        $this->joinAs($code, 'Ben')->assertOk();
    }

    public function test_a_guest_raises_a_hand_on_the_room_floor(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->joinAs($code, 'Ana');
        $seat = $this->seatOf('Ana');

        $this->postJson('/guest-call/hand', ['action' => 'raise'])->assertOk()->assertJsonPath('hand_raised', true);
        $floor = app(LiveFloorService::class);
        $this->assertSame([$seat->identity], array_column($floor->state($floor->key('legislature', $room['id']))['queue'], 'handle'));
        $this->postJson('/guest-call/hand', ['action' => 'lower'])->assertOk()->assertJsonPath('hand_raised', false);
        $this->postJson('/guest-call/hand', ['action' => 'vote'])->assertStatus(422);
    }

    public function test_a_private_room_has_no_speaking_queue(): void
    {
        $owner = $this->person('Olga');
        $room = $this->aRoom('private', [], [$owner], [$owner]);
        $code = $this->codeOf($this->makeLink($owner, $room));
        $this->joinAs($code, 'Ana');
        $this->actingAs($owner)->postJson('/rooms/guests/'.$this->seatOf('Ana')->id.'/admit')->assertOk();

        $this->asGuest();
        $this->getJson('/guest-call/seat')->assertJsonPath('room.has_floor', false);
        $this->postJson('/guest-call/hand', ['action' => 'raise'])->assertStatus(422);
    }

    public function test_a_guest_chat_line_is_sent_by_the_box_with_the_guest_tag_and_is_rate_limited(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->joinAs($code, 'Ana');

        $this->postJson('/guest-call/message', ['body' => 'Hello all'])->assertOk();
        $this->assertSame([[$room['matrix_room_id'], 'Ana (guest)', 'Hello all']], $this->sent);
        $this->postJson('/guest-call/message', ['body' => '   '])->assertStatus(422);
        for ($i = 1; $i < GuestCalls::MESSAGES_PER_MINUTE; $i++) {
            $this->postJson('/guest-call/message', ['body' => 'line '.$i])->assertOk();
        }
        $this->postJson('/guest-call/message', ['body' => 'one more'])->assertStatus(429);
        $this->assertCount(GuestCalls::MESSAGES_PER_MINUTE, $this->sent);
    }

    public function test_a_waiting_guest_sends_no_chat(): void
    {
        $host = $this->person('Hana');
        $code = $this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host]), 'call', true));
        $this->joinAs($code, 'Ana');

        $this->postJson('/guest-call/message', ['body' => 'Let me in'])->assertStatus(403);
        $this->postJson('/guest-call/hand', ['action' => 'raise'])->assertStatus(403);
        $this->assertSame([], $this->sent);
    }

    public function test_leave_ends_the_seat_and_the_after_page_offers_an_account(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->joinAs($code, 'Ana');
        $seat = $this->seatOf('Ana');

        $this->postJson('/guest-call/leave')->assertOk()->assertJsonPath('next', '/guest-call/after');
        $this->assertSame(GuestCallSeat::STATUS_LEFT, $seat->fresh()->status);
        $this->assertContains(['remove', $room['matrix_room_id'], $seat->identity], $this->admin->calls);
        $this->get('/guest-call')->assertRedirect('/guest-call/after');

        $after = $this->get('/guest-call/after', ['X-Inertia' => 'true'])->assertOk()->json();
        $this->assertSame('Invite/GuestAfter', $after['component']);
        $this->assertSame('Ana', $after['props']['name']);
        $this->assertFalse($after['props']['has_account']);
        $this->assertSame(['mode' => 'open', 'form' => true], $after['props']['register']);

        // A guest who left comes back on the same link: the same seat opens again.
        $this->joinAs($code, 'Ana')->assertOk();
        $this->assertSame((string) $seat->id, (string) $this->seatOf('Ana')->id);
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $seat->fresh()->status);
    }

    public function test_one_browser_holds_one_call(): void
    {
        $host = $this->person('Hana');
        $first = $this->aRoom('legislature', [], [$host]);
        $second = $this->aRoom('court', [], [$host]);
        $one = $this->codeOf($this->makeLink($host, $first));
        $two = $this->codeOf($this->makeLink($host, $second));

        $this->joinAs($one, 'Ana')->assertOk();
        $firstSeat = $this->seatOf('Ana');
        $this->joinAs($two, 'Ana')->assertOk();

        $this->assertSame(GuestCallSeat::STATUS_LEFT, $firstSeat->fresh()->status);
        $this->assertSame($second['matrix_room_id'], $this->postJson('/guest-call/token')->assertOk()->json('room'));
    }

    public function test_cancel_link_ends_its_guests_and_the_link(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $link = $this->makeLink($host, $room);
        $this->joinAs($this->codeOf($link), 'Ana');
        $seat = $this->seatOf('Ana');

        $this->actingAs($host)->postJson('/rooms/guests/links/'.$link['id'].'/cancel')->assertOk();
        $this->assertNotNull(Invite::query()->findOrFail($link['id'])->revoked_at);
        $this->assertSame(GuestCallSeat::STATUS_LEFT, $seat->fresh()->status);
        $this->assertContains(['remove', $room['matrix_room_id'], $seat->identity], $this->admin->calls);

        $this->asGuest();
        $this->postJson('/guest-call/token')->assertStatus(403);
        $this->newBrowser();
        $this->joinAs($this->codeOf($link), 'Ben')->assertStatus(410);
        // Cancel again: the state it clears never refuses it.
        $this->actingAs($host)->postJson('/rooms/guests/links/'.$link['id'].'/cancel')->assertOk();
    }

    public function test_remove_and_remove_all_are_recorded_even_when_the_call_server_fails(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->joinAs($code, 'Ana');
        $this->newBrowser();
        $this->joinAs($code, 'Ben');
        $this->newBrowser();
        $this->joinAs($code, 'Cy');
        $this->admin->fail = true;

        $this->actingAs($host)->postJson('/rooms/guests/'.$this->seatOf('Ana')->id.'/remove')->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $this->seatOf('Ana')->status);
        $this->actingAs($host)->postJson('/rooms/guests/'.$this->seatOf('Ana')->id.'/remove')->assertOk();

        $this->actingAs($host)->postJson('/rooms/guests/remove-all', ['kind' => 'legislature', 'id' => $room['id']])->assertOk()->assertJsonPath('removed', 2);
        $this->assertSame(0, GuestCallSeat::query()->whereIn('status', GuestCallSeat::LIVE)->count());

        $this->actingAs($host)->postJson('/rooms/guests/'.$this->seatOf('Cy')->id.'/mute')->assertStatus(503);
        $this->admin->fail = false;
        $this->actingAs($host)->postJson('/rooms/guests/'.$this->seatOf('Cy')->id.'/mute')->assertOk()->assertJsonPath('muted', 2);
    }

    public function test_the_sweep_ends_stale_seats_and_seats_of_dead_links_in_bounded_batches(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $live = $this->makeLink($host, $room);
        $dead = $this->makeLink($host, $room);
        $this->joinAs($this->codeOf($live), 'Fresh');
        $this->newBrowser();
        $this->joinAs($this->codeOf($live), 'Stale');
        $this->newBrowser();
        $this->joinAs($this->codeOf($dead), 'Cancelled');
        GuestCallSeat::query()->where('display_name', 'Stale')->update(['last_seen_at' => now()->subMinutes(GuestCalls::STALE_MINUTES + 1)]);
        Invite::query()->whereKey($dead['id'])->update(['revoked_at' => now()]);

        $this->assertSame(1, $this->calls->sweep(1, 1), 'One batch of one row: the run is bounded.');
        $this->assertSame(1, $this->calls->sweep(1, 5));
        $this->assertSame(0, $this->calls->sweep());
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $this->seatOf('Fresh')->status);
        $this->assertSame(GuestCallSeat::STATUS_LEFT, $this->seatOf('Stale')->status);
        $this->assertSame(GuestCallSeat::STATUS_LEFT, $this->seatOf('Cancelled')->status);
        // A pass is checked only at connect time, so each seat the sweep ends is also taken out of the call server.
        $removed = array_values(array_filter($this->admin->calls, fn ($c) => $c[0] === 'remove'));
        $this->assertEqualsCanonicalizing([$this->seatOf('Stale')->identity, $this->seatOf('Cancelled')->identity], array_column($removed, 2));
        $this->assertNotContains($this->seatOf('Fresh')->identity, array_column($removed, 2));

        $this->artisan('guest-calls:sweep')->assertSuccessful();
    }

    public function test_the_sweep_keeps_its_record_when_the_call_server_fails(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $link = $this->makeLink($host, $room, '24h');
        $this->joinAs($this->codeOf($link), 'Ana');
        Invite::query()->whereKey($link['id'])->update(['expires_at' => now()->subMinute()]);
        $this->admin->fail = true;

        $this->assertSame(1, $this->calls->sweep());
        $this->assertSame(GuestCallSeat::STATUS_LEFT, $this->seatOf('Ana')->status);
        $this->assertSame([['remove', $room['matrix_room_id'], $this->seatOf('Ana')->identity]], $this->admin->calls);
    }

    public function test_a_seat_of_a_closed_meeting_ends_on_the_next_check(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('committee', [], [$host]);
        $this->joinAs($this->codeOf($this->makeLink($host, $room)), 'Ana');

        $this->calls->rooms['committee:'.$room['id']]['open'] = false;
        $this->getJson('/guest-call/seat')->assertOk()->assertJsonPath('ended', true)->assertJsonPath('line', 'This call has ended.');
        $this->postJson('/guest-call/token')->assertStatus(403);
    }

    public function test_walk_in_is_off_until_the_owner_turns_it_on_and_then_the_presider_admits_each(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $private = $this->aRoom('private', [], [$host], [$host]);

        $this->asGuest();
        $this->postJson('/guest-call/walk-in/legislature/'.$room['id'], ['name' => 'Ana'])->assertStatus(403)
            ->assertJsonPath('message', 'This meeting takes guests by link only.');
        $this->get('/guest-call/walk-in/legislature/'.$room['id'])->assertRedirect($room['path']);

        $owner = $this->person('Owen');
        DB::table('users')->where('id', $owner->id)->update(['is_operator' => true]);
        $this->actingAs($owner->fresh())->postJson('/node/guest-calls/settings', ['walk_in' => true, 'cap' => 30])->assertOk()
            ->assertJsonPath('walk_in', true);
        $this->actingAs($host)->postJson('/node/guest-calls/settings', ['walk_in' => false])->assertStatus(403);
        $this->assertTrue(GuestCalls::walkInAllowed());

        $this->asGuest();
        $page = $this->get('/guest-call/walk-in/legislature/'.$room['id'], ['X-Inertia' => 'true'])->assertOk()->json();
        $this->assertSame('walk_in', $page['props']['mode']);
        $this->assertTrue($page['props']['public_meeting']);
        $this->postJson('/guest-call/walk-in/legislature/'.$room['id'], ['name' => 'Ana'])->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_WAITING, $this->seatOf('Ana')->status);
        $this->assertNull($this->seatOf('Ana')->invite_id);

        // A walk-in never reaches a private room or a board room.
        // No write route answers these kinds. Since the GET fallback page (commit 684bee9c7) answers every
        // address, the write is refused with 405 instead of 404. Either way no seat is made.
        $this->assertContains($this->post('/guest-call/walk-in/private/'.$private['id'], ['name' => 'Ben'])->status(), [404, 405]);
        $this->assertContains($this->post('/guest-call/walk-in/board/'.Str::uuid(), ['name' => 'Ben'])->status(), [404, 405]);
        $this->assertFalse(GuestCallSeat::query()->where('display_name', 'Ben')->exists());
    }

    public function test_the_guest_link_landing_shows_the_join_page_for_anyone(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', ['title' => 'Town chamber'], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room, 'call', true));

        $this->asGuest();
        $page = $this->get('/i/'.$code, ['X-Inertia' => 'true'])->assertOk()->json();
        $this->assertSame('Invite/GuestJoin', $page['component']);
        $this->assertSame('link', $page['props']['mode']);
        $this->assertSame('/i/'.$code.'/guest', $page['props']['join_url']);
        $this->assertSame('Hana', $page['props']['inviter']);
        $this->assertTrue($page['props']['admit_each']);
        $this->assertSame('Town chamber', $page['props']['room']['title']);
        $this->assertFalse($page['props']['signed_in']);
        $this->assertNull(session('pending_invite'));
        $this->assertSame('/guest-call', session('url.intended'));
        $this->assertSame(0, (int) Invite::query()->value('uses'), 'Opening a guest link spends nothing.');
    }

    public function test_an_admitted_guest_reads_the_room_chat_with_the_same_seat_check_as_sending(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->joinAs($code, 'Ana')->assertOk();
        $ana = $this->seatOf('Ana');
        $roomId = $room['matrix_room_id'];
        $t = $ana->admitted_at->getTimestampMs();
        // Newest first, as the chat server sends a page. Line $0 was sent before Ana was admitted.
        $chunk = [
            ['event_id' => '$4', 'type' => 'm.room.message', 'sender' => '@box:fixture.test', 'origin_server_ts' => $t + 4000,
                'content' => ['msgtype' => 'm.text', 'body' => 'Ben (guest): Hello from Ben', 'org.statecraft.guest' => ['name' => 'Ben (guest)', 'identity' => 'guest-other']]],
            ['event_id' => '$3', 'type' => 'm.room.member', 'sender' => '@u-mara:fixture.test', 'content' => ['membership' => 'join']],
            ['event_id' => '$2', 'type' => 'm.room.message', 'sender' => '@u-mara:fixture.test', 'origin_server_ts' => $t + 2000,
                'content' => ['msgtype' => 'm.text', 'body' => 'Welcome']],
            ['event_id' => '$1', 'type' => 'm.room.message', 'sender' => '@box:fixture.test', 'origin_server_ts' => $t,
                'content' => ['msgtype' => 'm.text', 'body' => 'Ana (guest): Hi all', 'org.statecraft.guest' => ['name' => 'Ana (guest)', 'identity' => $ana->identity]]],
            ['event_id' => '$0', 'type' => 'm.room.message', 'sender' => '@u-mara:fixture.test', 'origin_server_ts' => $t - 1,
                'content' => ['msgtype' => 'm.text', 'body' => 'Members only talk']],
        ];
        $fail = false;
        $this->mock(MatrixClientService::class, function ($m) use ($roomId, $chunk, $ana, &$fail) {
            $m->shouldIgnoreMissing();
            // The guest's own line carries the seat's call identity, so the page can mark it.
            $m->shouldReceive('sendGuestMessage')->once()->with($roomId, 'Ana (guest)', 'Hi all', $ana->identity)->andReturn(['event_id' => '$1']);
            $m->shouldReceive('getMessages')->with($roomId, 'b', null, GuestCalls::READ_LINES)->andReturnUsing(function () use ($chunk, &$fail) {
                if ($fail) {
                    throw new \RuntimeException('The chat server did not answer.');
                }

                return ['chunk' => $chunk];
            });
        });
        $this->partialMock(PublicRoomNames::class, fn ($m) => $m->shouldReceive('forHandles')->with(['@u-mara:fixture.test'])->andReturn(['@u-mara:fixture.test' => 'Mara']));

        $this->postJson('/guest-call/message', ['body' => 'Hi all'])->assertOk();
        $response = $this->getJson('/guest-call/messages')->assertOk();
        $this->assertSame([
            ['id' => '$1', 'name' => 'Ana (guest)', 'body' => 'Hi all', 'at' => $t, 'guest' => true, 'mine' => true],
            ['id' => '$2', 'name' => 'Mara', 'body' => 'Welcome', 'at' => $t + 2000, 'guest' => false, 'mine' => false],
            ['id' => '$4', 'name' => 'Ben (guest)', 'body' => 'Hello from Ben', 'at' => $t + 4000, 'guest' => true, 'mine' => false],
        ], $response->json('messages'));
        // A line sent before the guest was admitted stays with the members.
        $this->assertStringNotContainsString('Members only talk', $response->getContent());
        // No account handle and no call identity reach the guest.
        $this->assertStringNotContainsString('@u-mara', $response->getContent());
        $this->assertStringNotContainsString('guest-other', $response->getContent());

        $fail = true;
        $this->getJson('/guest-call/messages')->assertStatus(503)->assertJsonPath('message', 'The chat cannot be read now. Try again soon.');

        // A waiting guest reads nothing, the same as it sends nothing.
        $this->newBrowser();
        $this->joinAs($this->codeOf($this->makeLink($host, $room, 'call', true)), 'Cy')->assertOk();
        $this->getJson('/guest-call/messages')->assertStatus(403);
        // No seat in this browser: nothing to read.
        $this->newBrowser();
        $this->getJson('/guest-call/messages')->assertNotFound();
    }

    public function test_a_down_call_server_is_asked_once_per_run_and_every_stale_seat_still_ends(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        foreach (['Ana', 'Ben', 'Cy'] as $i => $name) {
            if ($i > 0) {
                $this->newBrowser();
            }
            $this->joinAs($code, $name)->assertOk();
        }
        GuestCallSeat::query()->update(['last_seen_at' => now()->subMinutes(GuestCalls::STALE_MINUTES + 1)]);
        $this->admin->fail = true;

        $this->assertSame(3, $this->calls->sweep(), 'Every stale seat ends in the record.');
        $this->assertCount(1, $this->admin->calls, 'One wait per run, not one wait per seat.');
        $this->assertSame(0, GuestCallSeat::query()->whereIn('status', GuestCallSeat::LIVE)->count());
        $all = GuestCallSeat::query()->pluck('identity')->map(fn ($i) => (string) $i)->all();
        $this->assertEqualsCanonicalizing($all, array_keys(GuestCalls::owedPullOuts()), 'Each guest is owed a removal.');
        // An ended seat sends no chat and reads no chat.
        $this->postJson('/guest-call/message', ['body' => 'Still here?'])->assertStatus(403);
        $this->getJson('/guest-call/messages')->assertStatus(403);

        // Still down: the run asks once for the oldest owed removal, and the list stays whole.
        $this->assertSame(0, $this->calls->sweep());
        $this->assertCount(2, $this->admin->calls);
        $this->assertCount(3, GuestCalls::owedPullOuts());

        $this->admin->fail = false;
        $this->assertSame(0, $this->calls->sweep());
        $this->assertSame([], GuestCalls::owedPullOuts());
        $this->assertEqualsCanonicalizing($all, array_values(array_unique(array_column($this->admin->calls, 2))));
    }

    public function test_a_slow_call_server_stops_the_sweep_at_its_time_limit(): void
    {
        $host = $this->person('Hana');
        $code = $this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host])));
        foreach (['Ana', 'Ben', 'Cy'] as $i => $name) {
            if ($i > 0) {
                $this->newBrowser();
            }
            $this->joinAs($code, $name)->assertOk();
        }
        GuestCallSeat::query()->update(['last_seen_at' => now()->subMinutes(GuestCalls::STALE_MINUTES + 1)]);
        $this->admin->delay = 1.1;

        $this->assertSame(1, $this->calls->sweep(500, 20, 1), 'The run stops when its time is up.');
        $this->assertSame(2, GuestCallSeat::query()->whereIn('status', GuestCallSeat::LIVE)->count());
        $this->assertSame([], GuestCalls::owedPullOuts(), 'A slow answer is an answer: nothing is owed.');
    }

    public function test_an_owed_removal_never_reaches_a_guest_who_came_back(): void
    {
        $host = $this->person('Hana');
        $code = $this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host])));
        $this->joinAs($code, 'Ana')->assertOk();
        GuestCallSeat::query()->update(['last_seen_at' => now()->subMinutes(GuestCalls::STALE_MINUTES + 1)]);
        $this->admin->fail = true;
        $this->assertSame(1, $this->calls->sweep());
        $identity = $this->seatOf('Ana')->identity;
        $this->assertArrayHasKey($identity, GuestCalls::owedPullOuts());

        // The guest comes back on the same link in the same browser: the same seat and call identity.
        $this->joinAs($code, 'Ana')->assertOk();
        $this->assertSame($identity, $this->seatOf('Ana')->identity);
        $this->assertSame([], GuestCalls::owedPullOuts());

        $this->admin->fail = false;
        $this->assertSame(0, $this->calls->sweep());
        $this->assertCount(1, $this->admin->calls, 'No second removal for the guest who came back.');
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $this->seatOf('Ana')->status);
    }

    public function test_the_chat_read_limit_is_held_for_each_seat_not_for_each_address(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->mock(MatrixClientService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('getMessages')->andReturn(['chunk' => []]);
        });
        $this->joinAs($code, 'Ana')->assertOk();
        for ($i = 0; $i < GuestCalls::READS_PER_MINUTE; $i++) {
            $this->getJson('/guest-call/messages')->assertOk();
        }
        $this->getJson('/guest-call/messages')->assertStatus(429);

        // A second guest at the same address reads at once.
        $this->newBrowser();
        $this->joinAs($code, 'Ben')->assertOk();
        $this->getJson('/guest-call/messages')->assertOk()->assertJsonPath('messages', []);
    }
}
