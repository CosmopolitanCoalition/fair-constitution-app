<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\StreamTargets;
use App\Services\Matrix\MatrixPostingGateService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Room broadcasts: who may start one, where it goes, what the stream server is told, who may end it. */
class RoomBroadcastTest extends TestCase
{
    private const SECRET = 'test-stream-server-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['room_broadcast.secret' => self::SECRET, 'room_broadcast.quality' => '720', 'room_broadcast.pipes' => sys_get_temp_dir().'/bc-'.Str::random(6)]);
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_13_110000_create_room_broadcasts_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The owner of a private room is read from these two tables.
        foreach (['matrix_rooms', 'social_spaces'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('owner_user_id')->nullable();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // The room gate has its own tests. Here every room named "!open" admits the person.
        $this->app->bind(MatrixPostingGateService::class, fn () => new class extends MatrixPostingGateService
        {
            public function __construct() {}

            public function assertMayAccessPrivateRoom(User $actor, string $matrixRoomId): void
            {
                if (! str_starts_with($matrixRoomId, '!open')) {
                    throw new \RuntimeException('no');
                }
            }
        });
    }

    private function user(bool $operator = false): User
    {
        $u = new User;
        $u->forceFill(['id' => (string) Str::uuid(), 'name' => 'P '.Str::random(4), 'email' => Str::random(8).'@example.test', 'password' => 'x', 'is_operator' => $operator])->save();

        return $u;
    }

    public function test_a_person_in_the_room_starts_a_broadcast_and_the_stream_server_is_told(): void
    {
        $u = $this->user();
        $this->actingAs($u)->postJson('/broadcasts', ['room' => '!closed:x', 'on_node' => true])->assertStatus(422);
        $r = $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x', 'title' => 'Town hall', 'framing' => 'portrait'])->assertOk()->json('broadcast');
        $this->assertSame(['Town hall', 'portrait', 720, 1280, 'starting', false], [$r['title'], $r['framing'], $r['width'], $r['height'], $r['status'], $r['relay_ready']]);
        $this->assertStringEndsWith('/live/'.$r['id'], $r['watch_url']);

        // The stream server needs the secret.
        $this->get('/internal/broadcast/jobs')->assertStatus(403);
        $jobs = $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs?running='.$r['id'])->assertOk()->getContent();
        $this->assertSame([$r['id'], 'browser', '720', '1280', '2500', '[f=rtsp:rtsp_transport=tcp:onfail=ignore]rtsp://relay:'.self::SECRET.'@127.0.0.1:8554/out/'.$r['id']], explode("\t", trim($jobs)));
        $this->assertTrue($this->actingAs($u)->getJson('/broadcasts/'.$r['id'])->json('broadcast.relay_ready'));

        // No pipe yet: a piece is refused, and nothing is lost silently.
        $this->actingAs($u)->call('POST', '/broadcasts/'.$r['id'].'/chunk', [], [], [], [], 'abc')->assertStatus(503);

        // Readers of the node copy are admitted. A stranger may not publish.
        $this->postJson('/internal/broadcast/auth', ['action' => 'read', 'path' => 'out/'.$r['id'], 'user' => '', 'password' => ''])->assertNoContent();
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'out/'.$r['id'], 'user' => '', 'password' => ''])->assertStatus(401);
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'out/'.$r['id'], 'user' => 'relay', 'password' => self::SECRET])->assertNoContent();

        // Another member sees it in the room and may not end it. The operator may.
        $other = $this->user();
        $seen = $this->actingAs($other)->getJson('/broadcasts?room='.urlencode('!open:x'))->assertOk()->json('live.0');
        $this->assertSame([$r['id'], false, false], [$seen['id'], $seen['mine'], $seen['can_end']]);
        $this->actingAs($other)->postJson('/broadcasts/'.$r['id'].'/stop')->assertStatus(403);
        // The owner of the private room may end it: the host can refuse a broadcast.
        $host = $this->user();
        $space = (string) Str::uuid();
        DB::table('social_spaces')->insert(['id' => $space, 'owner_user_id' => $host->id]);
        DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => '!open:x', 'entity_type' => \App\Models\MatrixRoom::ENTITY_SOCIAL_SPACE, 'entity_id' => $space]);
        $this->assertTrue($this->actingAs($host)->getJson('/broadcasts?room='.urlencode('!open:x'))->json('live.0.can_end'));
        $this->actingAs($this->user(true))->postJson('/broadcasts/'.$r['id'].'/stop')->assertOk();
        $row = DB::table('room_broadcasts')->find($r['id']);
        $this->assertSame(['ended', 'operator', null], [$row->status, $row->ended_by, $row->sealed_addresses]);
        $this->assertSame('', $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent());
        $this->postJson('/internal/broadcast/auth', ['action' => 'read', 'path' => 'out/'.$r['id']])->assertStatus(401);
        $this->actingAs($u)->call('POST', '/broadcasts/'.$r['id'].'/chunk', [], [], [], [], 'abc')->assertStatus(410);
    }

    /** W-0542: a wide picture is the default shape, and the person who started a broadcast stops it. */
    public function test_a_person_starts_a_wide_broadcast_and_stops_it_themselves(): void
    {
        $u = $this->user();
        $r = $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x', 'title' => 'Town hall', 'framing' => 'landscape'])->assertOk()->json('broadcast');
        $this->assertSame(['landscape', 1280, 720, 'starting'], [$r['framing'], $r['width'], $r['height'], $r['status']]);
        $jobs = $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->assertOk()->getContent();
        $this->assertSame([$r['id'], 'browser', '1280', '720'], array_slice(explode("\t", trim($jobs)), 0, 4));
        // No framing named: wide.
        $this->actingAs($u)->postJson('/broadcasts/'.$r['id'].'/stop')->assertOk();
        $this->assertSame('landscape', $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x'])->assertOk()->json('broadcast.framing'));

        $row = DB::table('room_broadcasts')->find($r['id']);
        $this->assertSame(['ended', 'owner'], [$row->status, $row->ended_by]);
        $this->assertNotNull($row->ended_at);
        $this->assertStringNotContainsString($r['id'], $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent());
        // A stopped broadcast takes no more of the picture.
        $this->actingAs($u)->call('POST', '/broadcasts/'.$r['id'].'/chunk', [], [], [], [], 'abc')->assertStatus(410);
    }

    /** W-0545: a piece that was on its way when the person pressed Stop does not mark the broadcast live again. */
    public function test_a_late_piece_does_not_mark_a_stopped_broadcast_live_again(): void
    {
        $u = $this->user();
        $r = $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x', 'title' => 'Town hall'])->assertOk()->json('broadcast');
        // The request of the piece read the row before the stop.
        $before = DB::table('room_broadcasts')->find($r['id']);
        $this->assertNotSame('ended', $before->status);
        $dir = (string) config('room_broadcast.pipes');
        @mkdir($dir, 0777, true);
        touch($dir.'/'.$r['id'].'.fifo');
        $this->actingAs($u)->postJson('/broadcasts/'.$r['id'].'/stop')->assertOk();

        app(Broadcasts::class)->chunk($before, 'abc');

        $row = DB::table('room_broadcasts')->find($r['id']);
        $this->assertSame('ended', $row->status);
        $this->assertNotNull($row->ended_at);
        $this->assertStringNotContainsString($r['id'], $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent());
        @unlink($dir.'/'.$r['id'].'.fifo');
        @rmdir($dir);
    }

    public function test_chosen_accounts_become_sealed_addresses_and_never_reach_a_page(): void
    {
        $u = $this->user();
        $secret = app(\App\Services\Credentials\PersonalSecrets::class)->keep((string) $u->id, 'Stream key', 'rtmp', 'key-123');
        $row = fn (string $provider, array $config, ?string $secretId) => DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider,
            'config' => json_encode($config), 'secret_id' => $secretId, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $row('rtmp.club', ['server' => 'rtmps://live.example.test/app', 'label' => 'Club channel'], $secret);
        $row('rtmp.bad', ['server' => 'rtmp://x.test/app|[f=flv]rtmp://evil.test/a'], $secret);

        $accounts = $this->actingAs($u)->getJson('/broadcasts')->assertOk()->json('accounts');
        $this->assertSame(['Club channel', 'Stream target (RTMP)'], collect($accounts)->sortBy('key')->pluck('name')->reverse()->values()->all());

        // An address that could change the stream server's command is refused.
        $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x', 'accounts' => ['rtmp.bad']])->assertStatus(422);
        $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x', 'accounts' => ['rtmp.nobody']])->assertStatus(422);
        $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x', 'on_node' => false])->assertStatus(422);

        $res = $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:x', 'on_node' => false, 'accounts' => ['rtmp.club']])->assertOk();
        $this->assertStringNotContainsString('key-123', $res->getContent());
        $b = $res->json('broadcast');
        $this->assertSame([['key' => 'rtmp.club', 'name' => 'Club channel']], $b['targets']);
        $this->assertNull($b['watch_url']);
        $stored = DB::table('room_broadcasts')->find($b['id']);
        $this->assertStringNotContainsString('key-123', (string) $stored->sealed_addresses);
        $this->assertSame(['rtmps://live.example.test/app/key-123'], json_decode(Crypt::decryptString($stored->sealed_addresses), true));
        $jobs = $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent();
        $this->assertStringEndsWith("\t[f=flv:onfail=ignore]rtmps://live.example.test/app/key-123\n", $jobs);
        // Not on this node: nobody reads it here, and the watch page does not exist.
        $this->postJson('/internal/broadcast/auth', ['action' => 'read', 'path' => 'out/'.$b['id']])->assertStatus(401);
        $this->get('/live/'.$b['id'])->assertStatus(404);
    }

    public function test_a_service_account_gives_its_address_through_its_template_steps(): void
    {
        $u = $this->user();
        $integrations = \Mockery::mock(\App\Services\Integrations\Integrations::class);
        $integrations->shouldReceive('load')->andReturn(['config' => ['client_id' => 'c'], 'secret' => 's', 'enabled' => true]);
        $integrations->shouldReceive('client')->andReturnUsing(fn () => Http::baseUrl('https://api.twitch.tv/helix'));
        Http::fake([
            'https://api.twitch.tv/helix/users*' => Http::response(['data' => [['id' => '4242']]]),
            'https://api.twitch.tv/helix/streams/key?broadcaster_id=4242' => Http::response(['data' => [['stream_key' => 'live_abc']]]),
        ]);
        $this->assertSame('rtmp://live.twitch.tv/app/live_abc', (new StreamTargets($integrations))->address((string) $u->id, 'twitch'));
        Http::fake(['*' => Http::response(['data' => []])]);
    }

    public function test_another_tool_sends_in_with_a_token_and_a_stale_browser_broadcast_ends(): void
    {
        $u = $this->user();
        $res = $this->actingAs($u)->postJson('/broadcasts', ['source' => 'push', 'title' => 'From the studio'])->assertOk();
        $id = $res->json('broadcast.id');
        $token = $res->json('push_token');
        $this->assertSame(40, strlen((string) $token));
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$id, 'query' => 'token=wrong'])->assertStatus(401);
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$id, 'query' => 'token='.$token])->assertNoContent();
        $this->assertSame('live', DB::table('room_broadcasts')->where('id', $id)->value('status'));
        $this->assertStringContainsString("\tpush\t1280\t720\t", $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent());

        $b = $this->actingAs($u)->postJson('/broadcasts', ['room' => '!open:y'])->json('broadcast.id');
        DB::table('room_broadcasts')->where('id', $b)->update(['started_at' => now()->subMinutes(5)]);
        app(Broadcasts::class)->sweep();
        $this->assertSame(['ended', 'call'], [DB::table('room_broadcasts')->where('id', $b)->value('status'), DB::table('room_broadcasts')->where('id', $b)->value('ended_by')]);
        $this->assertSame('live', DB::table('room_broadcasts')->where('id', $id)->value('status'));
    }

    public function test_two_people_broadcast_one_room_and_each_sees_only_their_own_accounts(): void
    {
        $a = $this->user();
        $b = $this->user();
        $member = $this->user();
        $outsider = $this->user();
        // This gate admits everyone to "!open" rooms except the outsider.
        $this->app->bind(MatrixPostingGateService::class, fn () => new class((string) $outsider->id) extends MatrixPostingGateService
        {
            public function __construct(private readonly string $denied) {}

            public function assertMayAccessPrivateRoom(User $actor, string $matrixRoomId): void
            {
                if (! str_starts_with($matrixRoomId, '!open') || (string) $actor->getKey() === $this->denied) {
                    throw new \RuntimeException('no');
                }
            }
        });
        $account = function (User $u, string $provider, string $label, string $key): void {
            $secret = app(\App\Services\Credentials\PersonalSecrets::class)->keep((string) $u->id, 'Stream key', 'rtmp', $key);
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider,
                'config' => json_encode(['server' => 'rtmps://live.example.test/app', 'label' => $label]), 'secret_id' => $secret, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        };
        $account($a, 'rtmp.club', 'Club channel', 'key-aaa');
        $account($b, 'rtmp.team', 'Team page', 'key-bbb');
        $list = '/broadcasts?room='.urlencode('!open:x');

        // The second person starts while the first is live. Both run.
        $first = $this->actingAs($a)->postJson('/broadcasts', ['room' => '!open:x', 'on_node' => false, 'accounts' => ['rtmp.club']])->assertOk()->json('broadcast.id');
        $second = $this->actingAs($b)->postJson('/broadcasts', ['room' => '!open:x', 'on_node' => true, 'accounts' => ['rtmp.team']])->assertOk()->json('broadcast.id');
        $this->assertSame(2, DB::table('room_broadcasts')->where('room', '!open:x')->where('status', '!=', 'ended')->count());
        $this->assertCount(2, explode("\n", trim($this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent())));

        // Each broadcaster sees their own account by name, and the other's as a kind of place only.
        foreach ([[$a, $first, $second, 'Club channel', 'Team page', 'rtmp.club'], [$b, $second, $first, 'Team page', 'Club channel', 'rtmp.team']] as [$who, $own, $theirs, $ownLabel, $otherLabel, $ownKey]) {
            $res = $this->actingAs($who)->getJson($list)->assertOk();
            $this->assertTrue($res->json('in_room'));
            $rows = collect($res->json('live'))->keyBy('id');
            $this->assertCount(2, $rows);
            $this->assertSame([true, [['key' => $ownKey, 'name' => $ownLabel]]], [$rows[$own]['mine'], $rows[$own]['targets']]);
            $this->assertSame([false, [], ['Stream target (RTMP)'], false], [$rows[$theirs]['mine'], $rows[$theirs]['targets'], $rows[$theirs]['places'], $rows[$theirs]['can_end']]);
            $this->assertStringNotContainsString($otherLabel, $res->getContent());
            $this->assertStringNotContainsString('key-', $res->getContent());
        }

        // A person in the room who does not broadcast sees who is live and where, with no account names.
        $res = $this->actingAs($member)->getJson($list)->assertOk();
        $rows = collect($res->json('live'))->keyBy('id');
        $this->assertSame([$a->name, $b->name], [$rows[$first]['by'], $rows[$second]['by']]);
        $this->assertSame([false, true], [$rows[$first]['on_node'], $rows[$second]['on_node']]);
        $this->assertSame([[], []], [$rows[$first]['targets'], $rows[$second]['targets']]);
        $this->assertStringNotContainsString('Club channel', $res->getContent());
        $this->assertStringNotContainsString('Team page', $res->getContent());

        // A person who may not enter the room sees nothing of it.
        $res = $this->actingAs($outsider)->getJson($list)->assertOk();
        $this->assertSame([false, []], [$res->json('in_room'), $res->json('live')]);
        $this->assertStringNotContainsString($a->name, $res->getContent());

        // One co-host may not end the other's broadcast. Ending one leaves the other running.
        $this->actingAs($a)->postJson('/broadcasts/'.$second.'/stop')->assertStatus(403);
        $this->actingAs($b)->postJson('/broadcasts/'.$second.'/stop')->assertOk();
        $this->assertSame('ended', DB::table('room_broadcasts')->where('id', $second)->value('status'));
        $this->assertNotSame('ended', DB::table('room_broadcasts')->where('id', $first)->value('status'));
        $this->assertSame([$first], collect($this->actingAs($member)->getJson($list)->json('live'))->pluck('id')->all());
        $jobs = $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent();
        $this->assertStringStartsWith($first."\t", $jobs);
        $this->assertStringNotContainsString($second, $jobs);

        // Starting again in the same room replaces only that person's own broadcast.
        $again = $this->actingAs($a)->postJson('/broadcasts', ['room' => '!open:x', 'on_node' => true])->assertOk()->json('broadcast.id');
        $this->assertSame('ended', DB::table('room_broadcasts')->where('id', $first)->value('status'));
        $this->assertSame([$again], DB::table('room_broadcasts')->where('status', '!=', 'ended')->pluck('id')->all());
    }
}
