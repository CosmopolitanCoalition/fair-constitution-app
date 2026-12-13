<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Broadcast\StreamTargets;
use App\Services\Matrix\MatrixPostingGateService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A stream sent in by another tool: a person starts one through the HTTP route, the stream key is
 * shown once, the person's own list shows it, and another person is refused.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class PushBroadcastTest extends TestCase
{
    private const SECRET = 'test-stream-server-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['room_broadcast.secret' => self::SECRET, 'room_broadcast.quality' => '720', 'room_broadcast.rtmp_public' => 'rtmp://node.example.test:1935/']);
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // A stream from another tool has no room, so the room gate is never asked. It is replaced to keep its own needs out of this test.
        $this->app->bind(MatrixPostingGateService::class, fn () => new class extends MatrixPostingGateService
        {
            public function __construct() {}
        });
    }

    private function person(bool $operator = false): User
    {
        $u = new User;
        $u->forceFill(['id' => (string) Str::uuid(), 'name' => 'P '.Str::random(4), 'email' => Str::random(8).'@example.test', 'password' => 'x', 'is_operator' => $operator])->save();

        return $u;
    }

    public function test_a_person_starts_a_stream_from_another_tool_and_the_key_is_shown_once(): void
    {
        // Nobody starts a stream without signing in.
        $this->postJson('/broadcasts', ['source' => 'push'])->assertStatus(401);
        $this->getJson('/broadcasts/mine')->assertStatus(401);

        $u = $this->person();
        $secret = app(\App\Services\Credentials\PersonalSecrets::class)->keep((string) $u->id, 'Stream key', 'rtmp', 'key-123');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'rtmp.club',
            'config' => json_encode(['server' => 'rtmps://live.example.test/app', '_label' => 'Club channel']), 'secret_id' => $secret, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        // A stream that goes nowhere is refused.
        $this->actingAs($u)->postJson('/broadcasts', ['source' => 'push', 'on_node' => false])->assertStatus(422);

        $res = $this->actingAs($u)->postJson('/broadcasts', ['source' => 'push', 'title' => 'From the studio', 'accounts' => ['rtmp.club']])->assertOk();
        $id = (string) $res->json('broadcast.id');
        $token = (string) $res->json('push_token');
        $this->assertSame(40, strlen($token));
        $this->assertSame(['push', 'starting', null, [['key' => 'rtmp.club', 'name' => 'Club channel']]],
            [$res->json('broadcast.source'), $res->json('broadcast.status'), $res->json('broadcast.room'), $res->json('broadcast.targets')]);
        $this->assertStringNotContainsString('key-123', $res->getContent());

        // Only the hash of the key is stored.
        $row = DB::table('room_broadcasts')->find($id);
        $this->assertSame(hash('sha256', $token), $row->push_token_hash);
        $this->assertStringNotContainsString($token, json_encode($row));

        // No later answer holds the key.
        $mine = $this->actingAs($u)->getJson('/broadcasts/mine')->assertOk();
        $this->assertStringNotContainsString($token, $mine->getContent());
        $this->assertStringNotContainsString('key-123', $mine->getContent());
        $this->assertSame([true, 'rtmp://node.example.test:1935/live', $id, 'From the studio', []],
            [$mine->json('ready'), $mine->json('push_to'), $mine->json('running.0.id'), $mine->json('running.0.title'), $mine->json('recent')]);
        $this->assertSame('Club channel', $mine->json('accounts.0.name'));
        $this->assertStringNotContainsString($token, $this->actingAs($u)->getJson('/broadcasts/'.$id)->assertOk()->getContent());
        $this->assertStringNotContainsString($token, $this->actingAs($u)->getJson('/broadcasts')->assertOk()->getContent());

        // The tool connects with the key. The list then says live, and the stream server sends it on.
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$id, 'query' => 'token='.$token])->assertNoContent();
        $this->assertSame('live', $this->actingAs($u)->getJson('/broadcasts/mine')->json('running.0.status'));
        $jobs = $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent();
        $this->assertStringStartsWith($id."\tpush\t", $jobs);
        $this->assertStringEndsWith("|[f=flv:onfail=ignore]rtmps://live.example.test/app/key-123\n", $jobs);

        // The person ends it. It moves to the recent list and the key stops working.
        $this->actingAs($u)->postJson('/broadcasts/'.$id.'/stop')->assertOk();
        $after = $this->actingAs($u)->getJson('/broadcasts/mine')->assertOk();
        $this->assertSame([[], $id, 'ended', 'owner'], [$after->json('running'), $after->json('recent.0.id'), $after->json('recent.0.status'), $after->json('recent.0.ended_by')]);
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$id, 'query' => 'token='.$token])->assertStatus(401);
    }

    public function test_another_person_is_refused(): void
    {
        $u = $this->person();
        $res = $this->actingAs($u)->postJson('/broadcasts', ['source' => 'push', 'title' => 'Mine'])->assertOk();
        $id = (string) $res->json('broadcast.id');

        $outsider = $this->person();
        $seen = $this->actingAs($outsider)->getJson('/broadcasts/mine')->assertOk();
        $this->assertSame([[], []], [$seen->json('running'), $seen->json('recent')]);
        $this->actingAs($outsider)->getJson('/broadcasts/'.$id)->assertStatus(404);
        $this->actingAs($outsider)->postJson('/broadcasts/'.$id.'/stop')->assertStatus(403);
        // An account of another person is not a place the outsider can send to.
        $this->actingAs($outsider)->postJson('/broadcasts', ['source' => 'push', 'accounts' => ['rtmp.club']])->assertStatus(422);
        // A sender without the key is refused by the stream server.
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$id, 'query' => 'token='.Str::random(40)])->assertStatus(401);
        $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$id])->assertStatus(401);
        $this->assertSame('starting', DB::table('room_broadcasts')->where('id', $id)->value('status'));

        // The outsider's own start does not end the first person's stream.
        $this->actingAs($outsider)->postJson('/broadcasts', ['source' => 'push'])->assertOk();
        $this->assertSame('starting', DB::table('room_broadcasts')->where('id', $id)->value('status'));
    }

    public function test_a_facebook_sign_in_goes_live_on_the_chosen_page_with_the_page_token(): void
    {
        $u = $this->person();
        $config = ['client_id' => 'c', 'page_id' => '777'];
        $integrations = \Mockery::mock(\App\Services\Integrations\Integrations::class);
        $integrations->shouldReceive('load')->andReturnUsing(function () use (&$config) {
            return ['config' => $config, 'secret' => 's', 'enabled' => true];
        });
        $integrations->shouldReceive('client')->andReturnUsing(fn () => Http::baseUrl('https://graph.facebook.com/v21.0')->withToken('person-token'));
        Http::fake([
            'https://graph.facebook.com/v21.0/777/live_videos' => Http::response(['id' => '9', 'secure_stream_url' => 'rtmps://live-api-s.facebook.com:443/rtmp/FB-9-0-Ab?s_bl=1&s_psm=1&a=xyz']),
            'https://graph.facebook.com/v21.0/777?*' => Http::response(['id' => '777', 'name' => 'A Page', 'access_token' => 'page-token']),
        ]);
        $targets = new StreamTargets($integrations);
        $this->assertSame('rtmps://live-api-s.facebook.com:443/rtmp/FB-9-0-Ab?s_bl=1&s_psm=1&a=xyz', $targets->address((string) $u->id, 'facebook'));
        // The Page is read with the person's sign-in. The live video is created with the Page's own token.
        Http::assertSent(fn ($request) => str_contains($request->url(), '/777?fields=') && $request->hasHeader('Authorization', 'Bearer person-token'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/777/live_videos') && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer page-token') && $request['status'] === 'LIVE_NOW');

        // No Page chosen: a plain sentence, and no call to the service.
        $config = ['client_id' => 'c'];
        $answer = $targets->address((string) $u->id, 'facebook');
        $this->assertIsArray($answer);
        $this->assertStringContainsString('Page ID is required.', $answer['error']);

        // The two calls that carry the Page's token serve the node only. A page cannot run them.
        $this->actingAs($u)->postJson('/connections/services/facebook/run/page_access', ['params' => ['page_id' => '777']])->assertStatus(404);
        $this->actingAs($u)->postJson('/connections/services/facebook/run/go_live', ['params' => ['page_id' => '777']])->assertStatus(404);
    }
}
