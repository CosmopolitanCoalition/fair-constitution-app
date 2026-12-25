<?php

namespace Tests\Feature;

use App\Services\Matrix\LiveKitTokenService;
use App\Services\Rooms\LiveKitRoomAdmin;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Setup flow 18 (W-0783): the call server room service. Each call goes to
 * /twirp/livekit.RoomService/<Method> on the box's call server address, with a short server token
 * that carries roomAdmin for the one room. No database; the call server is faked.
 */
class LiveKitRoomAdminTest extends TestCase
{
    private const ROOM = '!room:fixture.test';

    private const GUEST = '@guest-0123456789abcdef:guest.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'matrix.livekit.api_key' => 'cga_dev_fixture_key',
            'matrix.livekit.api_secret' => 'cga_dev_fixture_secret',
            'matrix.livekit.url' => 'ws://livekit.fixture.test:7880/',
        ]);
    }

    private function admin(): LiveKitRoomAdmin
    {
        return app(LiveKitRoomAdmin::class);
    }

    /** The claims of the bearer token of a request, checked against the box secret. */
    private function grant(ClientRequest $request): array
    {
        $header = $request->header('Authorization')[0] ?? '';
        $this->assertStringStartsWith('Bearer ', $header);
        $claims = app(LiveKitTokenService::class)->verify(substr($header, 7));
        $this->assertNotNull($claims, 'The token is signed with the box secret.');

        return $claims;
    }

    public function test_remove_participant_posts_the_room_and_identity_with_a_room_admin_grant(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        $this->assertTrue($this->admin()->removeParticipant(self::ROOM, self::GUEST));

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('http://livekit.fixture.test:7880/twirp/livekit.RoomService/RemoveParticipant', $request->url());
            $this->assertSame(['room' => self::ROOM, 'identity' => self::GUEST], $request->data());
            $this->assertTrue($request->isJson());
            $claims = $this->grant($request);
            $this->assertSame(['room' => self::ROOM, 'roomAdmin' => true], $claims['video']);
            $this->assertSame('cga_dev_fixture_key', $claims['iss']);
            $this->assertLessThanOrEqual(300, $claims['exp'] - $claims['nbf']);
            $this->assertArrayNotHasKey('roomJoin', $claims['video'], 'The server token never joins a call.');

            return true;
        });
    }

    public function test_every_person_in_the_call_is_told_a_fact_of_the_room(): void
    {
        Http::fake(['*' => Http::sequence()->push([], 200)->push([], 200)->push(['code' => 'not_found'], 404)->push([], 500)]);
        $this->assertTrue($this->admin()->tellRoom(self::ROOM, ['recording' => true]));
        $this->assertTrue($this->admin()->tellRoom(self::ROOM, []));
        $this->assertTrue($this->admin()->tellRoom(self::ROOM, []), 'an empty call has nobody to tell');
        $sent = Http::recorded()->map(fn ($pair) => [basename($pair[0]->url()), $pair[0]->data()])->all();
        $this->assertSame(['UpdateRoomMetadata', ['room' => self::ROOM, 'metadata' => '{"recording":true}']], $sent[0]);
        $this->assertSame('', $sent[1][1]['metadata']);
        $this->expectException(\RuntimeException::class);
        $this->admin()->tellRoom(self::ROOM, ['recording' => true]);
    }

    public function test_a_participant_who_is_not_there_counts_as_removed(): void
    {
        Http::fake(['*' => Http::response(['code' => 'not_found', 'msg' => 'participant not found'], 404)]);

        $this->assertTrue($this->admin()->removeParticipant(self::ROOM, self::GUEST));
    }

    public function test_a_call_server_error_is_an_error(): void
    {
        Http::fake(['*' => Http::response(['code' => 'internal'], 500)]);

        $this->expectException(RuntimeException::class);
        $this->admin()->removeParticipant(self::ROOM, self::GUEST);
    }

    public function test_mute_all_reads_the_tracks_and_mutes_each(): void
    {
        Http::fake([
            '*/GetParticipant' => Http::response(['identity' => self::GUEST, 'tracks' => [
                ['sid' => 'TR_mic', 'source' => 'MICROPHONE', 'type' => 'AUDIO'],
                ['sid' => 'TR_cam', 'source' => 'CAMERA', 'type' => 'VIDEO'],
                ['source' => 'broken'],
            ]], 200),
            '*/MutePublishedTrack' => Http::response(['track' => []], 200),
        ]);

        $this->assertSame(2, $this->admin()->muteAll(self::ROOM, self::GUEST));

        $sent = Http::recorded()->map(fn ($pair) => [basename(parse_url($pair[0]->url(), PHP_URL_PATH)), $pair[0]->data()])->all();
        $this->assertSame([
            ['GetParticipant', ['room' => self::ROOM, 'identity' => self::GUEST]],
            ['MutePublishedTrack', ['room' => self::ROOM, 'identity' => self::GUEST, 'track_sid' => 'TR_mic', 'muted' => true]],
            ['MutePublishedTrack', ['room' => self::ROOM, 'identity' => self::GUEST, 'track_sid' => 'TR_cam', 'muted' => true]],
        ], $sent);
        Http::assertSent(fn (ClientRequest $r) => $this->grant($r)['video'] === ['room' => self::ROOM, 'roomAdmin' => true]);
    }

    public function test_a_participant_who_left_has_no_tracks_to_mute(): void
    {
        Http::fake(['*' => Http::response(['code' => 'not_found'], 404)]);

        $this->assertSame(0, $this->admin()->muteAll(self::ROOM, self::GUEST));
        Http::assertSentCount(1);
    }

    public function test_the_address_turns_a_websocket_address_into_a_web_address(): void
    {
        $this->assertSame('http://livekit.fixture.test:7880', $this->admin()->baseUrl());
        config(['matrix.livekit.url' => 'wss://call.example.org']);
        $this->assertSame('https://call.example.org', $this->admin()->baseUrl());
    }

    public function test_a_box_with_no_call_keys_sends_nothing(): void
    {
        Http::fake();
        config(['matrix.livekit.api_secret' => '']);

        try {
            $this->admin()->removeParticipant(self::ROOM, self::GUEST);
            $this->fail('A box with no call keys refuses.');
        } catch (RuntimeException $e) {
            $this->assertSame('Calls are not set up on this box.', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_the_admin_token_lives_between_ten_seconds_and_five_minutes(): void
    {
        $tokens = app(LiveKitTokenService::class);
        $short = $tokens->verify($tokens->adminToken(self::ROOM, 1));
        $long = $tokens->verify($tokens->adminToken(self::ROOM, 99999));

        $this->assertSame(10, $short['exp'] - $short['nbf']);
        $this->assertSame(300, $long['exp'] - $long['nbf']);
    }
}
