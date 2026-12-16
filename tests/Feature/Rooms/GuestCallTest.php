<?php

namespace Tests\Feature\Rooms;

use App\Models\GuestCallSeat;
use App\Models\Invite;
use App\Services\Matrix\LiveKitTokenService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Setup flow 21 (W-0786): the pins of guest calls. A guest acts in one room only, with a short
 * pass for that room, and never reaches a vote, a form, another room or a private room without
 * the host's Admit. Runs on the sqlite fixture connection (GuestCallFixture).
 */
class GuestCallTest extends TestCase
{
    use GuestCallFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGuestCalls();
    }

    public function test_a_guest_cannot_vote_file_a_form_post_in_a_room_or_ask_a_signed_in_call_pass(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $this->joinAs($this->codeOf($this->makeLink($host, $room)), 'Ana')->assertOk();
        $this->assertNotNull($this->seatOf('Ana'));

        // A guest has a seat in the session and no account: every signed-in route answers 401.
        $this->asGuest();
        $this->postJson('/elections/'.Str::uuid().'/races/'.Str::uuid().'/ballots', ['ranking' => []])->assertUnauthorized();
        $this->postJson('/rooms/chamber/'.$room['id'].'/messages', ['body' => 'hi'])->assertUnauthorized();
        $this->postJson('/civic/matrix/call-token', ['room_id' => $room['matrix_room_id']])->assertUnauthorized();
        $this->postJson('/civic/matrix/private-call-token', ['room_id' => $room['matrix_room_id']])->assertUnauthorized();
        $this->postJson('/invites', ['kind' => 'guest_call', 'room_kind' => 'legislature', 'room_id' => $room['id']])->assertUnauthorized();
        $this->postJson('/rooms/guests/link', ['kind' => 'legislature', 'id' => $room['id'], 'life' => 'call'])->assertUnauthorized();
        $this->postJson('/rooms/guests/'.$this->seatOf('Ana')->id.'/admit')->assertUnauthorized();
        $this->assertSame(1, Invite::query()->count());
    }

    public function test_the_pass_is_for_the_seat_room_only_and_runs_out_in_fifteen_minutes(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $other = $this->aRoom('court', [], [$host]);
        $this->joinAs($this->codeOf($this->makeLink($host, $room)), 'Ana');

        // The token route takes no room: a room in the body is ignored.
        $pass = $this->postJson('/guest-call/token', ['room' => $other['matrix_room_id'], 'room_id' => $other['matrix_room_id']])->assertOk()->json();
        $claims = app(LiveKitTokenService::class)->verify($pass['token']);
        $this->assertNotNull($claims);
        $this->assertSame($room['matrix_room_id'], $claims['video']['room']);
        $this->assertSame(900, $claims['exp'] - $claims['nbf']);
        $this->assertSame(900, $pass['expires_in']);
        $this->assertTrue($claims['video']['roomJoin']);
        $this->assertFalse($claims['video']['canPublishData']);
        $this->assertFalse($claims['video']['canUpdateOwnMetadata']);
        $this->assertSame(['microphone', 'camera'], $claims['video']['canPublishSources'], 'No screen share for a guest.');
        $this->assertArrayNotHasKey('roomAdmin', $claims['video']);
        $this->assertArrayNotHasKey('roomCreate', $claims['video']);
        $this->assertArrayNotHasKey('roomRecord', $claims['video']);
        $this->assertSame(['guest' => true], json_decode($claims['metadata'], true));
        $this->assertSame($pass['identity'], $claims['sub']);

        // A seat made for one room never gets a pass for another, even when the room's call moves.
        $this->calls->rooms['legislature:'.$room['id']]['matrix_room_id'] = '!moved:fixture.test';
        $this->postJson('/guest-call/token')->assertStatus(410);
    }

    public function test_a_guest_cannot_enter_a_private_room_without_admit(): void
    {
        $owner = $this->person('Olga');
        $room = $this->aRoom('private', [], [$owner], [$owner]);
        // The owner asks for no admit; a private room admits each guest anyway.
        $code = $this->codeOf($this->makeLink($owner, $room, '24h', false));

        $this->joinAs($code, 'Ana')->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_WAITING, $this->seatOf('Ana')->status);
        $this->postJson('/guest-call/token')->assertForbidden();
        $this->postJson('/guest-call/message', ['body' => 'hello'])->assertForbidden();
        $this->assertSame([], $this->sent);

        $this->actingAs($owner)->postJson('/rooms/guests/'.$this->seatOf('Ana')->id.'/admit')->assertOk();
        $this->asGuest();
        $this->postJson('/guest-call/token')->assertOk();
    }

    public function test_a_removed_guest_cannot_rejoin_on_the_same_link(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room, '7d'));
        $this->joinAs($code, 'Ana');
        $seat = $this->seatOf('Ana');

        $this->actingAs($host)->postJson('/rooms/guests/'.$seat->id.'/remove')->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $seat->fresh()->status);
        $this->assertContains(['remove', $room['matrix_room_id'], $seat->identity], $this->admin->calls);

        $this->asGuest();
        $this->postJson('/guest-call/token')->assertForbidden()->assertJsonPath('message', 'The host ended your visit.');
        $this->joinAs($code, 'Ana again')->assertForbidden()->assertJsonPath('message', 'The host ended your visit.');
        $this->assertSame(1, GuestCallSeat::query()->count());
        // The removed guest sees the line, not the thanks page.
        $page = $this->withHeaders(['X-Inertia' => 'true'])->get('/guest-call')->assertOk()->json();
        $this->assertSame('The host ended your visit.', $page['props']['end_line']);
    }

    public function test_a_seat_id_from_another_browser_is_not_this_browsers_seat(): void
    {
        $host = $this->person('Hana');
        $this->joinAs($this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host]))), 'Ana');
        $seatId = (string) $this->seatOf('Ana')->id;

        $this->newBrowser();
        session([\App\Support\GuestCallSession::SEAT => $seatId]);
        $this->postJson('/guest-call/token')->assertNotFound();
        $this->getJson('/guest-call/seat')->assertNotFound();
    }

    public function test_an_encrypted_room_takes_no_guest(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $code = $this->codeOf($this->makeLink($host, $room));
        $this->joinAs($code, 'Ana')->assertOk();

        // The room turns encrypted: the guest in the call ends on the next check, and nobody new joins.
        $this->calls->rooms['legislature:'.$room['id']]['encrypted'] = true;
        $this->getJson('/guest-call/seat')->assertOk()->assertJsonPath('ended', true);
        $this->postJson('/guest-call/token')->assertForbidden();
        $this->newBrowser();
        $this->joinAs($code, 'Ben')->assertForbidden()->assertJsonPath('message', 'This call does not take guests.');

        $panel = $this->actingAs($host)->getJson('/rooms/guests/panel?kind=legislature&id='.$room['id'])->assertOk()->json();
        $this->assertTrue($panel['encrypted']);
        $this->assertFalse($panel['can_invite']);
    }

    public function test_registration_during_the_call_keeps_the_seat(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $this->joinAs($this->codeOf($this->makeLink($host, $room)), 'Ana');
        $seat = $this->seatOf('Ana');
        $this->postJson('/guest-call/hand', ['action' => 'raise'])->assertOk();

        // The sign-up page signs the new person in (Auth::login). The listener keeps the seat.
        Route::middleware('web')->post('/_fixture/sign-up', function () {
            $id = (string) Str::uuid();
            \Illuminate\Support\Facades\DB::table('users')->insert(['id' => $id, 'name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            Auth::login(\App\Models\User::query()->findOrFail($id));

            return response()->json(['id' => $id]);
        });
        $userId = $this->postJson('/_fixture/sign-up')->assertOk()->json('id');

        $seat->refresh();
        $this->assertSame($userId, (string) $seat->user_id);
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $seat->status);
        $this->assertSame('Ana', $seat->display_name);
        $state = $this->getJson('/guest-call/seat')->assertOk()->json();
        $this->assertTrue($state['has_account']);
        $this->assertTrue($state['hand_raised'], 'The raised hand stays in the queue.');
        $this->assertSame($seat->identity, $this->postJson('/guest-call/token')->assertOk()->json('identity'), 'The call identity stays until the call ends.');
        $this->assertSame((string) $host->id, (string) \App\Models\User::query()->findOrFail($userId)->invited_by_user_id, 'The link is recorded on the new account.');
    }
}
