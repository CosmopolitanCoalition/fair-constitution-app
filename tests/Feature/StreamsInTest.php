<?php

namespace Tests\Feature;

use App\Models\GuestCallSeat;
use App\Services\Assistant\MeetingTools;
use App\Services\Rooms\MeetingState;
use App\Services\Rooms\StreamsIn;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Rooms\MeetingFixture;
use Tests\TestCase;

/**
 * Work row W-1119, lane 5: a stream of another tool in a call. A person makes a send address, the stream waits at the
 * door, the host lets it in, mutes it and takes it out. The call server and the stream server are stand-ins: no real
 * service answers here. Runs on the sqlite fixture connection.
 */
class StreamsInTest extends TestCase
{
    use MeetingFixture {
        setUp as fixtureSetUp;
    }

    private const SECRET = 'test-stream-server-secret';

    /** @var list<array{0: string, 1: array<string, mixed>, 2: string}> what the call server was asked: method, body, token */
    private array $asked = [];

    /** @var array<string, mixed> how the stand-in call server behaves */
    private array $server = ['create' => true, 'up' => true, 'state' => 'ENDPOINT_PUBLISHING'];

    protected function setUp(): void
    {
        $this->fixtureSetUp();
        config(['room_broadcast.streams_in' => true, 'room_broadcast.rtmp_public' => 'rtmp://box.example:1935', 'room_broadcast.pull_from' => 'srt://mediamtx:8890',
            'matrix.livekit.api_key' => 'devkey', 'matrix.livekit.api_secret' => str_repeat('s', 40), 'matrix.livekit.url' => 'http://livekit:7880']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $r) {
            $method = basename((string) parse_url($r->url(), PHP_URL_PATH));
            $this->asked[] = [$method, $r->data(), substr($r->header('Authorization')[0] ?? '', 7)];
            if (! $this->server['up']) {
                return Http::response('', 503);
            }

            return match ($method) {
                'CreateIngress' => $this->server['create'] ? Http::response(['ingress_id' => 'IN_'.count($this->asked)]) : Http::response(['code' => 'internal', 'msg' => 'ingress not connected'], 500),
                'ListIngress' => $this->server['state'] === null ? Http::response(['code' => 'not_found'], 404) : Http::response(['items' => [['ingress_id' => 'x', 'state' => ['status' => $this->server['state']]]]]),
                'GetParticipant' => Http::response(['identity' => 'x', 'tracks' => [['sid' => 'TR_v', 'type' => 'VIDEO', 'source' => 'SCREEN_SHARE'], ['sid' => 'TR_a', 'type' => 'AUDIO', 'source' => 'SCREEN_SHARE_AUDIO']]]),
                default => Http::response([]),
            };
        });
    }

    /** @return list<array<string, mixed>> the bodies the call server got for one method */
    private function asked(string $method): array
    {
        return array_values(array_map(fn ($a) => $a[1], array_filter($this->asked, fn ($a) => $a[0] === $method)));
    }

    private function offer($who, array $ref, ?string $name = 'Hall camera')
    {
        return $this->actingAs($who)->postJson('/rooms/streams', ['room' => $ref['matrix_room_id'], 'name' => $name]);
    }

    private function act($who, string $id, string $act)
    {
        return $this->actingAs($who)->postJson("/rooms/streams/$id/$act");
    }

    private function publish(string $key): int
    {
        [$id, $query] = explode('?', $key, 2);

        return $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'in/'.$id, 'query' => $query, 'protocol' => 'rtmp'])->status();
    }

    private function beat(string $id): string
    {
        return $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->post('/internal/broadcast/arrival', ['id' => $id])->assertOk()->getContent();
    }

    /** The password in the address the call server was told to read. */
    private function pull(): array
    {
        $url = (string) (collect($this->asked('CreateIngress'))->last()['url'] ?? '');
        $this->assertSame(1, preg_match('#^srt://mediamtx:8890\?streamid=read:in/([0-9a-f-]{36}):call:([A-Za-z0-9]{32})$#', $url, $m), $url);

        return [$m[1], $m[2]];
    }

    private function mayRead(string $id, string $password): int
    {
        return $this->postJson('/internal/broadcast/auth', ['action' => 'read', 'path' => 'in/'.$id, 'user' => 'call', 'password' => $password, 'protocol' => 'srt'])->status();
    }

    public function test_a_stream_waits_at_the_door_until_the_host_lets_it_in(): void
    {
        [$host, $member] = [$this->person('Host'), $this->person('Member')];
        $ref = $this->room('private', [$host], [$host, $member]);

        $made = $this->offer($member, $ref)->assertOk();
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $this->assertSame('rtmp://box.example:1935/in', $made->json('server'));
        [$id, $key] = [$made->json('id'), $made->json('key')];
        $row = DB::table('room_streams_in')->first();
        $this->assertStringNotContainsString(explode('=', $key)[1], json_encode($row), 'the key is not stored');

        $this->assertSame(204, $this->publish($key));
        $this->assertSame(401, $this->publish($id.'?token=wrong'));
        $this->assertSame('go', $this->beat($id));
        $this->assertSame([], $this->asked('CreateIngress'), 'nothing enters before the host says so');

        $seen = $this->state($host, $ref)['by_key']['streams'];
        $this->assertSame([false, 1, 'waiting', true], [$seen['on'], $seen['waiting'], $seen['streams'][0]['state'], $seen['streams'][0]['can_admit']]);
        $own = $this->state($member, $ref)['by_key']['streams'];
        $this->assertSame([0, 'waiting', false, true], [$own['waiting'], $own['streams'][0]['state'], $own['streams'][0]['can_admit'], $own['streams'][0]['can_end']]);

        $this->act($member, $id, 'admit')->assertStatus(422)->assertJson(['error' => 'Only the host of the room does this.']);
        $this->act($host, $id, 'admit')->assertOk();

        $body = $this->asked('CreateIngress')[0];
        $this->assertSame([$ref['matrix_room_id'], StreamsIn::identity($id), 'Hall camera', 'URL_INPUT', 'SCREEN_SHARE', 'SCREEN_SHARE_AUDIO'],
            [$body['room_name'], $body['participant_identity'], $body['participant_name'], $body['input_type'], $body['video']['source'], $body['audio']['source']]);
        $claims = json_decode(base64_decode(strtr(explode('.', $this->asked[0][2])[1], '-_', '+/')), true);
        $this->assertSame(['ingressAdmin' => true], $claims['video']);
        [$path, $password] = $this->pull();
        $this->assertSame($id, $path);
        $this->assertSame(204, $this->mayRead($id, $password));
        $this->assertSame(401, $this->mayRead($id, 'guess'));

        $now = $this->state($member, $ref)['by_key']['streams'];
        $this->assertSame([true, 'Hall camera', 'in'], [$now['on'], $now['by'], $now['streams'][0]['state']]);
        $seat = new GuestCallSeat;
        $seat->forceFill(['room_kind' => 'private', 'room_entity_id' => $ref['id'], 'status' => 'admitted']);
        $guest = app(MeetingState::class)->forGuest($seat);
        $this->assertSame([], array_column($guest['items'], null, 'key')['streams']['streams'], 'a guest gets the sign and no list');
    }

    public function test_a_stream_of_the_host_enters_when_it_arrives_and_comes_back_after_a_break(): void
    {
        $host = $this->person('Host');
        $ref = $this->room('private', [$host], [$host]);
        $id = $this->offer($host, $ref, null)->assertOk()->json('id');
        $this->assertSame('address', $this->state($host, $ref)['by_key']['streams']['streams'][0]['state']);
        $this->beat($id);
        $this->assertCount(1, $this->asked('CreateIngress'));
        $this->beat($id);
        $this->assertCount(1, $this->asked('CreateIngress'), 'a sign of life makes no second tile');

        // The program of the call lost the stream. The next sign of life brings it back, with a new password.
        [, $old] = $this->pull();
        $this->server['state'] = 'ENDPOINT_ERROR';
        $this->travel(20)->seconds();
        $this->beat($id);
        $this->assertCount(2, $this->asked('CreateIngress'));
        $this->assertSame(401, $this->mayRead($id, $old));
        $this->assertSame(204, $this->mayRead($id, $this->pull()[1]));

        // The tool stopped: the tile leaves the call, and the address stays good.
        $this->travel(2)->minutes();
        $this->assertSame('quiet', $this->state($host, $ref)['by_key']['streams']['streams'][0]['state']);
        $this->assertSame(1, app(StreamsIn::class)->tick());
        $this->assertNull(DB::table('room_streams_in')->value('ingress_id'));
        $this->assertSame(0, app(StreamsIn::class)->tick());
        $this->beat($id);
        $this->assertCount(3, $this->asked('CreateIngress'));
    }

    public function test_the_host_mutes_the_stream_and_gives_the_sound_back(): void
    {
        $host = $this->person('Host');
        $ref = $this->room('private', [$host], [$host]);
        $id = $this->offer($host, $ref)->json('id');
        $this->beat($id);
        $this->act($host, $id, 'mute')->assertOk();
        $this->assertSame(['TR_a'], array_column($this->asked('MutePublishedTrack'), 'track_sid'), 'the picture stays');
        $this->assertTrue($this->state($host, $ref)['by_key']['streams']['streams'][0]['muted']);

        // It came again after a break: it is still muted.
        $this->travel(20)->seconds();
        $this->beat($id);
        $this->assertCount(2, $this->asked('MutePublishedTrack'));

        $this->act($host, $id, 'unmute')->assertOk();
        $this->assertCount(1, $this->asked('DeleteIngress'));
        $this->assertCount(2, $this->asked('CreateIngress'), 'the sound comes back with a new tile');
        $this->assertSame('in', $this->state($host, $ref)['by_key']['streams']['streams'][0]['state']);
    }

    public function test_a_stream_is_taken_out_also_when_the_call_server_is_down(): void
    {
        [$host, $member, $other] = [$this->person('Host'), $this->person('Member'), $this->person('Other')];
        $ref = $this->room('private', [$host], [$host, $member, $other]);
        $made = $this->offer($member, $ref);
        [$id, $key] = [$made->json('id'), $made->json('key')];
        $this->beat($id);
        $this->act($host, $id, 'admit')->assertOk();
        [, $password] = $this->pull();
        $this->act($other, $id, 'end')->assertStatus(422);

        $this->server['up'] = false;
        $this->act($host, $id, 'end')->assertOk();
        $this->assertSame('stop', $this->beat($id), 'the stream server cuts it off');
        $this->assertSame(401, $this->publish($key));
        $this->assertSame(401, $this->mayRead($id, $password));
        $row = DB::table('room_streams_in')->first();
        $this->assertSame(['ended', 'host', (string) $host->id], [$row->status, $row->end_reason, $row->ended_by_user_id]);
        $this->assertSame(['remove', $ref['matrix_room_id'], StreamsIn::identity($id)], end($this->admin->calls), 'the tile goes also when the program died');
        $this->act($host, $id, 'admit')->assertStatus(422)->assertJson(['error' => 'This stream has ended.']);
    }

    public function test_the_stream_of_a_person_who_left_the_room_goes_too(): void
    {
        [$host, $member] = [$this->person('Host'), $this->person('Member')];
        $ref = $this->room('private', [$host], [$host, $member]);
        $made = $this->offer($member, $ref);
        [$id, $key] = [$made->json('id'), $made->json('key')];
        $this->beat($id);
        $this->act($host, $id, 'admit')->assertOk();
        $this->assertSame('go', $this->beat($id));

        // The host takes the person out of the room: the let-in stream must not stay behind.
        $this->calls->members['private:'.$ref['id']] = [(string) $host->id];
        $this->assertSame('stop', $this->beat($id));
        $this->assertSame(401, $this->publish($key));
        $this->assertCount(1, $this->asked('DeleteIngress'));
        $this->assertSame('left', DB::table('room_streams_in')->value('end_reason'));
        $this->assertSame([], $this->state($host, $ref)['by_key']['streams']['streams']);
    }

    public function test_a_fault_of_the_call_server_is_shown_and_tried_again_later(): void
    {
        $host = $this->person('Host');
        $ref = $this->room('private', [$host], [$host]);
        $this->server['create'] = false;
        $id = $this->offer($host, $ref)->json('id');
        $this->beat($id);
        $this->beat($id);
        $this->assertCount(1, $this->asked('CreateIngress'), 'no storm of tries');
        $s = $this->state($host, $ref)['by_key']['streams'];
        $this->assertSame([false, 'entering', true], [$s['on'], $s['streams'][0]['state'], $s['streams'][0]['fault']]);
        $this->server['create'] = true;
        $this->travel(16)->seconds();
        $this->beat($id);
        $this->assertTrue($this->state($host, $ref)['by_key']['streams']['on']);
    }

    public function test_who_may_not(): void
    {
        [$host, $stranger] = [$this->person('Host'), $this->person('Stranger')];
        $ref = $this->room('private', [$host], [$host]);
        $this->offer($stranger, $ref)->assertStatus(403);
        for ($i = 0; $i < StreamsIn::OPEN_EACH; $i++) {
            $this->offer($host, $ref)->assertOk();
        }
        $this->offer($host, $ref)->assertStatus(422);

        // The stream server proves itself with the shared secret.
        $id = (string) DB::table('room_streams_in')->value('id');
        $this->withHeaders(['X-Broadcast-Secret' => 'wrong'])->post('/internal/broadcast/arrival', ['id' => $id])->assertForbidden();
        $this->assertNull(DB::table('room_streams_in')->where('id', $id)->value('seen_at'));
        $this->assertSame('stop', $this->beat('no-id'));

        // A box that does not run the program offers nothing, and only its operator reads why.
        DB::table('room_streams_in')->delete();
        config(['room_broadcast.streams_in' => false]);
        $this->offer($host, $ref)->assertStatus(422);
        $this->assertArrayNotHasKey('streams', $this->state($host, $ref)['by_key']);
        $host->forceFill(['is_operator' => true])->save();
        $this->assertNotNull($this->state($host->fresh(), $ref)['by_key']['streams']['why']);
    }

    public function test_an_old_address_ends_by_itself(): void
    {
        $host = $this->person('Host');
        $ref = $this->room('private', [$host], [$host]);
        $made = $this->offer($host, $ref);
        $this->travel(StreamsIn::HOURS + 1)->hours();
        $this->assertSame(1, app(StreamsIn::class)->tick());
        $this->assertSame(401, $this->publish($made->json('key')));
    }

    public function test_the_spoken_words_and_the_tool_do_the_same_acts(): void
    {
        [$host, $member] = [$this->person('Host'), $this->person('Member')];
        $ref = $this->room('private', [$host], [$host, $member]);
        $this->inCall($host, $ref);
        $tools = app(MeetingTools::class);
        $say = fn (string $act) => $tools->act((string) $host->id, $act);
        $this->assertSame('Make a send address for the stream in the call window.', $say('streams_on'));
        $id = $this->offer($member, $ref)->json('id');
        $this->beat($id);
        $this->assertStringContainsString('A stream waits for you to let it in.', $say('meeting_state'));
        $this->assertSame('Hall camera is let in. It shows in the call in a few seconds.', $say('streams_on'));
        $this->assertStringContainsString('A stream of another tool is in this call: Hall camera.', $say('meeting_state'));
        $this->assertSame('Muted: Hall camera.', $tools->run((string) $host->id, 'mtg_turn', ['text' => 'mute the stream'])['text']);
        $this->assertSame('The sound comes back in a few seconds: Hall camera.', $tools->run((string) $host->id, 'mtg_turn', ['item' => 'streams', 'state' => 'unmute'])['text']);
        $this->assertSame('Taken out of the call: Hall camera. The send address works no more.', $say('streams_off'));
        $this->assertSame('No stream is there for that act.', $say('streams_off'));
    }
}
