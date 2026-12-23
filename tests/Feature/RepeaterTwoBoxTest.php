<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\Repeaters;
use App\Services\Broadcast\SpokenRepeater;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Matrix\MatrixPostingGateService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0544, with two boxes. Box A sends. Box B is the repeater.
 *
 * Each box is one sqlite database with its own node key. A message one box sends is the real signed
 * request: the faked HTTP client hands it to the application with the other box in place, and the
 * real route, signature check and service answer it. The picture itself runs in the stream server.
 * This test reads the job line the stream server gets.
 */
class RepeaterTwoBoxTest extends TestCase
{
    private const URLS = ['a' => 'https://box-a.example.test', 'b' => 'https://box-b.example.test'];

    private const SECRET = 'test-stream-server-secret';

    private const PLACES = ['rtmps://one.example.test/app/key-one', 'rtmps://two.example.test/app/key-two'];

    private string $box = 'a';

    private array $keys = [];

    private array $ids = [];

    private bool $down = false;

    /** Every message that crossed, as text. */
    private array $crossed = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the node keys.');
        }
        config(['room_broadcast.secret' => self::SECRET, 'room_broadcast.quality' => '720', 'room_broadcast.rtmp_public' => null, 'room_broadcast.rtmp_port' => 1935]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->app->bind(MatrixPostingGateService::class, fn () => new class extends MatrixPostingGateService
        {
            public function __construct() {}
        });
        foreach (['a' => 'Ash box', 'b' => 'Birch box'] as $box => $name) {
            config(["database.connections.box_$box" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            $this->keys[$box] = 'base64:'.base64_encode(random_bytes(32));
            $this->useBox($box);
            $this->tables();
            DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => $name, 'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            $identity = app(InstanceIdentityService::class);
            $this->ids[$box] = ['server_id' => $identity->serverId(), 'public' => $identity->publicKey(), 'name' => $name, 'peer_id' => (string) Str::uuid()];
        }
        foreach (['a' => 'b', 'b' => 'a'] as $box => $other) {
            $this->useBox($box);
            DB::table('federation_peers')->insert(['id' => $this->ids[$other]['peer_id'], 'server_id' => $this->ids[$other]['server_id'], 'name' => $this->ids[$other]['name'],
                'url' => self::URLS[$other], 'public_key' => $this->ids[$other]['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        }
        Http::preventStrayRequests();
        Http::fake(fn (OutgoingRequest $r) => $this->carry($r));
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        config(['database.default' => 'sqlite']);
        DB::setDefaultConnection('sqlite');
        parent::tearDown();
    }

    // ── The two boxes ────────────────────────────────────────────────────────────────────────

    private function tables(): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_110000_create_room_broadcasts_table', '2027_01_29_100000_create_stream_repeaters', '2027_01_31_110000_broadcast_place_states'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function useBox(string $box): void
    {
        $this->box = $box;
        config(['database.default' => "box_$box", 'app.key' => $this->keys[$box]]);
        DB::setDefaultConnection("box_$box");
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->app->forgetInstance(InstanceIdentityService::class);
    }

    private function on(string $box, callable $step): mixed
    {
        $before = $this->box;
        $this->useBox($box);
        try {
            return $step();
        } finally {
            $this->useBox($before);
        }
    }

    private function carry(OutgoingRequest $r): \GuzzleHttp\Promise\PromiseInterface
    {
        if ($this->down) {
            throw new ConnectionException('The box is switched off.');
        }
        $to = str_starts_with($r->url(), self::URLS['a']) ? 'a' : 'b';
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($r->headers() as $name => $values) {
            if (stripos($name, 'X-Federation-') === 0) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = (string) ($values[0] ?? '');
            }
        }
        $this->crossed[] = $r->body();
        $answer = $this->on($to, fn () => $this->call('POST', (string) parse_url($r->url(), PHP_URL_PATH), server: $server, content: $r->body()));

        return Http::response((string) $answer->getContent(), $answer->getStatusCode(), ['Content-Type' => 'application/json']);
    }

    private function person(string $name, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A person on box A with two stream accounts. */
    private function streamer(): User
    {
        $u = $this->person('Ann');
        foreach (['one', 'two'] as $n) {
            $secret = PersonalSecrets::keep((string) $u->id, 'Stream key '.$n, 'rtmp', 'key-'.$n);
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'rtmp.'.$n,
                'config' => json_encode(['server' => "rtmps://$n.example.test/app", '_label' => 'Channel '.$n]), 'secret_id' => $secret, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    /** The owner of box B lets box A send through it. Returns that owner. */
    private function permitted(int $places = 5, int $streams = 1): User
    {
        return $this->on('b', function () use ($places, $streams) {
            $owner = $this->person('Bo', true);
            $this->actingAs($owner)->postJson('/broadcasts/repeater/permissions', ['box' => $this->ids['a']['peer_id'], 'places' => $places, 'streams' => $streams])
                ->assertOk()->assertJsonPath('repeaters.given.0.name', 'Ash box')->assertJsonPath('repeaters.given.0.told', true);

            return $owner;
        });
    }

    private function chooses(User $u): void
    {
        $held = $this->actingAs($u)->getJson('/broadcasts/mine')->json('repeaters.held.0.id');
        $this->actingAs($u)->putJson('/broadcasts/repeater', ['repeater' => $held])->assertOk()->assertJsonPath('repeaters.chosen', $held);
    }

    private function goLive(User $u): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/broadcasts', ['source' => 'push', 'title' => 'The fair', 'accounts' => ['rtmp.one', 'rtmp.two']]);
    }

    private function jobs(): string
    {
        return (string) $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent();
    }

    // ── The tests ────────────────────────────────────────────────────────────────────────────

    public function test_the_repeater_takes_one_stream_from_a_permitted_box_and_sends_it_to_several_providers(): void
    {
        $this->permitted();
        $ann = $this->streamer();
        $this->chooses($ann);
        $this->crossed = [];
        $res = $this->goLive($ann)->assertOk();
        $here = (string) $res->json('broadcast.id');
        $this->assertSame('Birch box', $res->json('broadcast.repeater'));

        // Box A sends one stream out: to box B only, and to no provider.
        $line = $this->jobs();
        $this->assertSame(1, substr_count($line, '[f=flv'));
        $this->assertStringContainsString('[f=flv:onfail=ignore]rtmp://box-b.example.test:1935/live/', $line);
        $this->assertStringNotContainsString('one.example.test', $line);

        // Box B copies that stream to both providers and encodes nothing.
        [$there, $jobs] = $this->on('b', fn () => [DB::table('room_broadcasts')->where('source', 'repeat')->first(), $this->jobs()]);
        $this->assertSame(implode("\t", [$there->id, 'repeat', 1280, 720, 0, '[f=flv:onfail=ignore]'.self::PLACES[0].'|[f=flv:onfail=ignore]'.self::PLACES[1]])."\n", $jobs);

        // The stream server of box B lets the sender in with the key box A got, and nobody without it.
        preg_match('#/live/([0-9a-f-]{36})\?token=([A-Za-z0-9]+)#', $line, $m);
        $this->assertSame($there->id, $m[1]);
        $this->on('b', function () use ($m) {
            $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$m[1], 'query' => 'token='.$m[2]])->assertNoContent();
            $this->postJson('/internal/broadcast/auth', ['action' => 'publish', 'path' => 'live/'.$m[1], 'query' => 'token='.Str::random(40)])->assertStatus(401);
        });

        // No stream key crossed in the clear, and none stands in a row of box B.
        $this->assertStringNotContainsString('key-one', implode('', $this->crossed));
        $this->assertStringNotContainsString('key-one', (string) json_encode($there));
        $this->assertStringNotContainsString('Channel one', implode('', $this->crossed));

        // The end on box A ends the stream on box B, and the addresses are gone there.
        $this->actingAs($ann)->postJson('/broadcasts/'.$here.'/stop')->assertOk();
        $this->on('b', function () use ($there) {
            $row = DB::table('room_broadcasts')->find($there->id);
            $this->assertSame(['ended', null, null], [$row->status, $row->sealed_addresses, $row->push_token_hash]);
            $this->assertSame('', $this->jobs());
        });
    }

    public function test_the_owner_withdraws_the_permission_and_the_stream_ends_on_both_boxes(): void
    {
        $bo = $this->permitted();
        $ann = $this->streamer();
        $this->chooses($ann);
        $here = (string) $this->goLive($ann)->assertOk()->json('broadcast.id');
        $this->on('b', function () use ($bo) {
            $grant = $this->actingAs($bo)->getJson('/broadcasts/mine')->json('repeaters.given.0.id');
            $this->actingAs($bo)->deleteJson('/broadcasts/repeater/permissions/'.$grant)->assertOk()->assertJsonPath('repeaters.given', []);
            $this->assertSame('', $this->jobs());
        });
        $row = DB::table('room_broadcasts')->find($here);
        $this->assertSame(['ended', 'repeater'], [$row->status, $row->ended_by]);

        // The next start says why and does not take another way by itself.
        $this->goLive($ann)->assertStatus(422)->assertJsonPath('message', 'Birch box did not take the stream. Its owner took the permission back. You can also choose to send straight from this box.');
        $this->actingAs($ann)->putJson('/broadcasts/repeater', ['repeater' => null])->assertOk();
        $this->goLive($ann)->assertOk();
        $this->assertStringContainsString(self::PLACES[0], $this->jobs());
        $this->assertStringContainsString(self::PLACES[1], $this->jobs());
    }

    public function test_a_box_without_the_permission_or_over_its_limits_is_refused(): void
    {
        $ann = $this->streamer();
        // Box A believes it holds a permission that box B never gave.
        DB::table('stream_repeaters')->insert(['id' => $id = (string) Str::uuid(), 'direction' => 'held', 'peer_server_id' => $this->ids['b']['server_id'], 'peer_name' => 'Birch box',
            'max_places' => 5, 'max_streams' => 1, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(app(Repeaters::class)->choose((string) $ann->id, $id));
        $this->goLive($ann)->assertStatus(422);
        $this->assertSame(0, $this->on('b', fn () => DB::table('room_broadcasts')->count()));

        // One place allowed, two asked.
        $bo = $this->permitted(1);
        $this->goLive($ann)->assertStatus(422)->assertJsonFragment(['message' => 'Birch box did not take the stream. It sends to at most 1 places. You can also choose to send straight from this box.']);

        // One stream at a time: a second person's start is refused while the first runs.
        $this->on('b', fn () => $this->assertNull(app(Repeaters::class)->permit($bo, $this->ids['a']['peer_id'], 5, 1)));
        $this->goLive($ann)->assertOk();
        $cal = $this->streamer();
        $this->assertNull(app(Repeaters::class)->choose((string) $cal->id, $id));
        $this->assertStringContainsString('as many streams as its owner allows', (string) $this->goLive($cal)->assertStatus(422)->json('message'));

        // An address of the repeater itself is refused, and an unsigned message is not read.
        foreach (['rtmp://127.0.0.1/live/x', 'rtmp://nginx/live/x', 'rtmp://2130706433/live/x', 'rtmp://169.254.169.254/x'] as $bad) {
            $repeater = DB::table('stream_repeaters')->find($id);
            $this->assertStringContainsString('cannot send to one of the chosen places', app(Repeaters::class)->open($repeater, (string) Str::uuid(), 'x', 'landscape', [['key' => 'rtmp', 'name' => 'x']], [$bad])['error']);
        }
        $this->on('b', fn () => $this->postJson(Repeaters::WIRE_PATH, ['op' => 'start'])->assertStatus(401));

        // Only the owner of a box gives or takes back the permission.
        $this->actingAs($ann)->postJson('/broadcasts/repeater/permissions', ['box' => $this->ids['b']['peer_id'], 'places' => 2, 'streams' => 1])->assertStatus(422);
        $this->assertSame([], $this->actingAs($ann)->getJson('/broadcasts/mine')->json('repeaters.boxes'));
    }

    public function test_the_lease_keeps_a_running_stream_and_ends_one_whose_box_went_silent(): void
    {
        $this->permitted();
        $ann = $this->streamer();
        $this->chooses($ann);
        $here = (string) $this->goLive($ann)->assertOk()->json('broadcast.id');
        $status = fn () => $this->on('b', function () {
            app(Broadcasts::class)->sweep();

            return DB::table('room_broadcasts')->where('source', 'repeat')->value('status');
        });
        for ($i = 0; $i < 6; $i++) {
            $this->travel(60)->seconds();
            app(Repeaters::class)->tick();
        }
        $this->assertSame('starting', $status());

        // W-0543: box B sees which place took the stream. The next renewal tells box A, and its page shows it.
        $this->assertSame(['waiting', 'waiting'], Broadcasts::statesOf(DB::table('room_broadcasts')->find($here)));
        $this->on('b', fn () => DB::table('room_broadcasts')->where('source', 'repeat')->update(['place_states' => json_encode([Broadcasts::ACCEPTED, Broadcasts::REFUSED_STREAM])]));
        app(Repeaters::class)->tick();
        $this->assertSame(['accepted', 'refused'], Broadcasts::statesOf(DB::table('room_broadcasts')->find($here)));

        // Box A loses its line. Its stream ends on box B when the lease runs out.
        $this->down = true;
        $this->travel(Repeaters::LEASE_SECONDS + 1)->seconds();
        app(Repeaters::class)->tick();
        $this->assertNotSame('ended', DB::table('room_broadcasts')->where('id', $here)->value('status'));
        $this->assertSame('ended', $status());

        // The line is back. Box A hears that the repeater no longer carries it.
        $this->down = false;
        app(Repeaters::class)->tick();
        $this->assertSame('repeater', DB::table('room_broadcasts')->where('id', $here)->value('ended_by'));
    }

    public function test_a_box_that_was_off_hears_of_its_permission_later(): void
    {
        $this->down = true;
        $this->on('b', fn () => $this->assertNull(app(Repeaters::class)->permit($this->person('Bo', true), $this->ids['a']['peer_id'], 3, 1)));
        $this->assertSame(0, DB::table('stream_repeaters')->count());
        $this->down = false;
        $this->on('b', fn () => app(Repeaters::class)->tick());
        $this->assertSame(['held', 3, 'active'], array_values((array) DB::table('stream_repeaters')->first(['direction', 'max_places', 'status'])));
    }

    public function test_the_repeater_is_driven_by_voice(): void
    {
        $bo = $this->permitted();
        $ann = $this->streamer();
        $say = fn (User $u, string $words) => app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC', ['repeater']);
        $this->assertSame('Your streams go straight from this box.', $say($ann, 'Which repeater do I use?'));
        $this->assertSame('Your streams go through Birch box.', $say($ann, 'Send my streams through Birch box'));
        $this->assertSame('Birch box', app(Repeaters::class)->chosen((string) $ann->id)->peer_name);
        $this->assertSame('Your streams go through Birch box.', $say($ann, 'Where do my streams go through?'));
        $this->assertSame('No box named cedar box lets this box send streams through it.', $say($ann, 'Send my streams through Cedar box'));
        $this->assertSame('Your streams go straight from this box.', $say($ann, 'Send my streams straight from this box'));
        $this->assertNull(app(Repeaters::class)->chosen((string) $ann->id));
        $this->assertSame('Only the owner of this box can do that.', $say($ann, 'Let Birch box send streams through this box'));
        $this->on('b', function () use ($bo, $say) {
            $this->assertSame('The boxes are on the screen. Choose the box and press Allow.', $say($bo, 'Let Ash box send streams through this box'));
            $this->assertSame(['nav', SpokenRepeater::PAGE], [VoiceCommands::screenAct((string) $bo->id)['act'], VoiceCommands::screenAct((string) $bo->id)['arg']]);
            $this->assertSame('Ash box can no longer send streams through this box.', $say($bo, 'Stop Ash box from sending streams through this box'));
        });
        $this->assertSame('withdrawn', DB::table('stream_repeaters')->value('status'));
        foreach (['send a text to ann', 'use the tv as my screen', 'stop the stream', 'let them in'] as $other) {
            $this->assertNull(SpokenRepeater::parse($other), $other);
        }
    }
}
