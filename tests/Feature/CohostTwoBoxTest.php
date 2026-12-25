<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\Cohosts;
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
 * Work row W-0545, with two boxes. Box A holds the room and its host. Box B is the box of the co-host.
 *
 * Each box is one sqlite database with its own node key. A message one box sends is the real signed
 * request: the faked HTTP client hands it to the application with the other box in place, and the
 * real route, signature check and service answer it. The accounts of the co-host are local test
 * receivers (rtmp). The picture itself runs in the stream server: this test reads the job line the
 * stream server of each box gets.
 */
class CohostTwoBoxTest extends TestCase
{
    private const URLS = ['a' => 'https://box-a.example.test', 'b' => 'https://box-b.example.test'];

    private const SECRET = 'test-stream-server-secret';

    /** The room on box A. Its name ends with the Matrix name of that box. */
    private const ROOM = '!open-fair:box-a.example.test';

    /** A public room on box A: it has no host. */
    private const SQUARE = '!open-square:box-a.example.test';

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
        // The room gate has its own tests. Here a room named "!open" admits every person but the one named Stranger.
        $this->app->bind(MatrixPostingGateService::class, fn () => new class extends MatrixPostingGateService
        {
            public function __construct() {}

            public function assertMayAccessPrivateRoom(User $actor, string $matrixRoomId): void
            {
                if (! str_starts_with($matrixRoomId, '!open') || $actor->name === 'Stranger') {
                    throw new \RuntimeException('no');
                }
            }

            public function matrixUserId(User $actor): string
            {
                return '@u-'.Str::lower($actor->name).':'.config('matrix.server_name');
            }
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
            '2026_12_13_110000_create_room_broadcasts_table', '2027_01_29_100000_create_stream_repeaters', '2027_01_29_160000_create_room_broadcast_refusals', '2027_01_31_110000_broadcast_place_states', '2027_02_01_110000_create_room_cohosts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The room and its owner are read from these two tables.
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->string('room_type')->nullable();
            $t->string('space_type')->nullable();
            $t->boolean('is_public')->default(false);
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('matrix_identities', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('matrix_user_id');
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug');
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->string('title')->nullable();
            $t->string('short_code')->nullable();
            $t->uuid('owner_user_id')->nullable();
        });
    }

    private function useBox(string $box): void
    {
        $this->box = $box;
        config(['database.default' => "box_$box", 'app.key' => $this->keys[$box], 'matrix.server_name' => "box-$box.example.test", 'app.url' => self::URLS[$box]]);
        \Illuminate\Support\Facades\URL::forceRootUrl(self::URLS[$box]);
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

    /** A person with one account: a local test receiver that takes rtmp. */
    private function streamer(string $name): User
    {
        $u = $this->person($name);
        $secret = PersonalSecrets::keep((string) $u->id, 'Stream key', 'rtmp', 'key-'.Str::lower($name));
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'rtmp.one',
            'config' => json_encode(['server' => 'rtmp://receiver-'.Str::lower($name).'.example.test/live', '_label' => 'Channel of '.$name]), 'secret_id' => $secret, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    /** The host of the room on box A. The room has an owner; the square has none. */
    private function host(): User
    {
        return $this->on('a', function () {
            $host = $this->person('Hana');
            DB::table('social_spaces')->insert(['id' => $space = (string) Str::uuid(), 'owner_user_id' => $host->id, 'title' => 'The fair room', 'short_code' => 'fairroom22']);
            DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => self::ROOM, 'entity_type' => \App\Models\MatrixRoom::ENTITY_SOCIAL_SPACE, 'entity_id' => $space, 'room_type' => \App\Models\MatrixRoom::ROOM_USER_PRIVATE]);
            DB::table('jurisdictions')->insert(['id' => $place = (string) Str::uuid(), 'name' => 'Ashford', 'slug' => 'ashford']);
            DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => self::SQUARE, 'entity_type' => \App\Models\MatrixRoom::ENTITY_JURISDICTION, 'entity_id' => $place,
                'room_type' => \App\Models\MatrixRoom::ROOM_COMMONS, 'space_type' => \App\Models\MatrixRoom::SPACE_PUBLIC_SQUARE, 'is_public' => true]);

            return $host;
        });
    }

    /** What the room page of a person reads. */
    private function panel(User $u, string $room = self::ROOM): array
    {
        $this->travel(Cohosts::FRESH_SECONDS + 1)->seconds();

        return (array) $this->actingAs($u)->getJson('/broadcasts?room='.urlencode($room))->assertOk()->json();
    }

    private function asks(User $u, string $room = self::ROOM): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/broadcasts/cohosts', ['room' => $room]);
    }

    private function goLive(User $u, string $room = self::ROOM, bool $onBox = false): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/broadcasts', ['room' => $room, 'title' => 'The fair', 'on_node' => $onBox, 'accounts' => ['rtmp.one']]);
    }

    private function jobs(): string
    {
        return (string) $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent();
    }

    /** Ben of box B asked and the host allowed. Returns [host, Ben, the id of the request on box A]. */
    private function allowed(): array
    {
        $host = $this->host();
        $this->useBox('b');
        $ben = $this->streamer('Ben');
        $this->asks($ben)->assertOk()->assertJsonPath('state', 'asked');
        $id = $this->on('a', function () use ($host) {
            $id = (string) $this->panel($host)['asks'][0]['id'];
            $this->actingAs($host)->postJson("/broadcasts/cohosts/$id/allow")->assertOk();

            return $id;
        });

        return [$host, $ben, $id];
    }

    // ── The tests ────────────────────────────────────────────────────────────────────────────

    public function test_a_co_host_asks_the_host_allows_and_the_own_box_sends_the_room_to_the_own_receiver(): void
    {
        $host = $this->host();
        $this->useBox('b');
        $ben = $this->streamer('Ben');

        // Before the question: the page names the box of the room, and a start is refused.
        $this->assertSame(['id' => null, 'box' => 'Ash box', 'state' => 'none'], $this->panel($ben)['away']);
        $this->goLive($ben)->assertStatus(422)->assertJsonPath('message', 'Ask the host of this room first. The room is on another box.');

        // Ben asks. The host sees who asks and from which box. Nobody else does, and nobody else decides.
        $this->asks($ben)->assertOk()->assertJsonPath('state', 'asked');
        $this->assertSame('asked', $this->panel($ben)['away']['state']);
        $this->goLive($ben)->assertStatus(422)->assertJsonPath('message', 'The host of this room has not allowed your broadcast yet.');
        $id = $this->on('a', function () use ($host) {
            $asks = $this->panel($host)['asks'];
            $this->assertSame([['name' => 'Ben', 'box' => 'Birch box', 'state' => 'asked']], array_map(fn ($a) => array_diff_key($a, ['id' => 0]), $asks));
            $mia = $this->person('Mia');
            $this->assertSame([], $this->panel($mia)['asks']);
            $this->actingAs($mia)->postJson('/broadcasts/cohosts/'.$asks[0]['id'].'/allow')->assertStatus(404);
            $this->actingAs($this->person('Olaf', true))->postJson('/broadcasts/cohosts/'.$asks[0]['id'].'/allow')->assertStatus(404);
            $this->actingAs($host)->postJson('/broadcasts/cohosts/'.$asks[0]['id'].'/allow')->assertOk();
            $this->assertSame(['allowed'], array_column($this->panel($host)['asks'], 'state'));

            return (string) $asks[0]['id'];
        });

        // Box B heard the answer. Ben starts: the room goes from box B to Ben's receiver, and to the watch page of box B.
        $this->assertSame('allowed', $this->panel($ben)['away']['state']);
        $this->crossed = [];
        $mine = $this->goLive($ben, onBox: true)->assertOk()->json('broadcast');
        $line = $this->jobs();
        $this->assertStringContainsString('[f=flv:onfail=ignore]rtmp://receiver-ben.example.test/live/key-ben', $line);
        $this->assertStringStartsWith($mine['id']."\tbrowser\t", $line);

        // Box A sends nothing for Ben, and no key or account name went to it.
        $this->assertSame('', $this->on('a', fn () => $this->jobs()));
        $this->assertStringNotContainsString('key-ben', implode('', $this->crossed));
        $this->assertStringNotContainsString('Channel of Ben', implode('', $this->crossed));
        $this->assertStringNotContainsString('receiver-ben', implode('', $this->crossed));

        // The room on box A shows who is live. The host can end it; another person in the room cannot; a person outside reads nothing.
        $this->on('a', function () use ($host, $id, $mine) {
            $seen = $this->panel($host)['live'];
            $this->assertCount(1, $seen);
            $this->assertSame([$id, true, 'Ben', 'Birch box', true, false, $mine['watch_url']], [$seen[0]['id'], $seen[0]['away'], $seen[0]['by'], $seen[0]['box'], $seen[0]['can_end'], $seen[0]['mine'], $seen[0]['watch_url']]);
            $this->assertCount(2, $seen[0]['places']);
            $this->assertSame('Birch box', $seen[0]['places'][1]);
            $this->assertStringNotContainsString('Channel', json_encode($seen));
            $mia = DB::table('users')->where('name', 'Mia')->value('id');
            $this->assertFalse($this->panel(User::query()->findOrFail($mia))['live'][0]['can_end']);
            $this->actingAs(User::query()->findOrFail($mia))->postJson("/broadcasts/cohosts/$id/end")->assertStatus(404);
            $this->assertSame([], $this->panel($this->person('Stranger'))['live']);
        });

        // The host goes live too, from box A. Ben's page on box B lists the host; the host's page lists both.
        $this->on('a', function () use ($host) {
            $this->actingAs($host)->postJson('/broadcasts', ['room' => self::ROOM, 'on_node' => true])->assertOk();
            $this->assertSame([[true, null], [false, 'Birch box']], array_map(fn ($b) => [$b['mine'], $b['box'] ?? null], $this->panel($host)['live']));
        });
        $live = $this->panel($ben)['live'];
        $this->assertSame([[true, null], [false, 'Hana']], array_map(fn ($b) => [$b['mine'], $b['mine'] ? null : $b['by']], $live));
        $this->assertSame(['Ash box', false], [$live[1]['box'], $live[1]['can_end']]);

        // Ben stops. Box A takes Ben off the list at once; the host is still live.
        $this->actingAs($ben)->postJson('/broadcasts/'.$mine['id'].'/stop')->assertOk();
        $this->assertSame('', $this->jobs());
        $this->on('a', fn () => $this->assertSame([true], array_column($this->panel($host)['live'], 'mine')));

        // The answer still stands: Ben starts again without a new question.
        $this->goLive($ben)->assertOk();
        $this->on('a', fn () => $this->assertCount(2, $this->panel($host)['live']));
    }

    public function test_the_host_ends_the_broadcast_of_the_co_host_and_the_refusal_holds_on_both_boxes(): void
    {
        [$host, $ben, $id] = $this->allowed();
        $mine = (string) $this->goLive($ben)->assertOk()->json('broadcast.id');

        $this->on('a', function () use ($host, $id) {
            $this->actingAs($host)->postJson("/broadcasts/cohosts/$id/end")->assertOk();
            $panel = $this->panel($host);
            $this->assertSame([[], 'refused', 'Ben'], [$panel['live'], $panel['asks'][0]['state'], $panel['asks'][0]['name']]);
        });

        // Box B stopped sending, and says who ended it.
        $row = DB::table('room_broadcasts')->find($mine);
        $this->assertSame(['ended', 'host', null], [$row->status, $row->ended_by, $row->sealed_addresses]);
        $this->assertSame('', $this->jobs());
        $panel = $this->panel($ben);
        $this->assertSame([true, 'refused'], [$panel['refused'], $panel['away']['state']]);
        $this->goLive($ben)->assertStatus(422)->assertJsonPath('message', Broadcasts::REFUSED);

        // A new question does not remove the refusal, and neither does taking the question back.
        $this->asks($ben)->assertOk()->assertJsonPath('state', 'refused');
        $this->actingAs($ben)->deleteJson('/broadcasts/cohosts/'.$panel['away']['id'])->assertOk();
        $this->asks($ben)->assertOk()->assertJsonPath('state', 'refused');
        // A box that names a new ref for the same person meets the same refusal.
        DB::table('room_cohosts')->update(['ref' => (string) Str::uuid()]);
        $this->asks($ben)->assertOk()->assertJsonPath('state', 'refused');
        $this->assertSame(1, $this->on('a', fn () => DB::table('room_cohosts')->count()));

        // Only the host allows it again. Then Ben starts.
        $this->on('a', fn () => $this->actingAs($host)->postJson("/broadcasts/cohosts/$id/allow")->assertOk());
        $this->assertFalse($this->panel($ben)['refused']);
        $this->goLive($ben)->assertOk();
    }

    public function test_the_host_refuses_the_question_and_nothing_starts(): void
    {
        $host = $this->host();
        $this->useBox('b');
        $ben = $this->streamer('Ben');
        $this->asks($ben)->assertOk();
        $this->on('a', fn () => $this->actingAs($host)->postJson('/broadcasts/cohosts/'.$this->panel($host)['asks'][0]['id'].'/refuse')->assertOk());
        $this->assertSame('refused', DB::table('room_cohosts')->value('status'));
        $this->goLive($ben)->assertStatus(422)->assertJsonPath('message', Broadcasts::REFUSED);
        $this->assertSame(0, DB::table('room_broadcasts')->count());

        // Box B believes it was allowed. Box A still says no at the start, and nothing is sent.
        DB::table('room_cohosts')->update(['status' => 'allowed']);
        $this->goLive($ben)->assertStatus(422)->assertJsonPath('message', Broadcasts::REFUSED);
        $this->assertSame('', $this->jobs());
        $this->assertSame([], $this->on('a', fn () => $this->panel($host)['live']));

        // Ben takes the question of another room back before the host answers: the host no longer sees it.
        $cal = $this->streamer('Cal');
        $this->asks($cal)->assertOk()->assertJsonPath('state', 'asked');
        $this->actingAs($cal)->deleteJson('/broadcasts/cohosts/'.$this->panel($cal)['away']['id'])->assertOk();
        $this->assertSame(['Ben'], $this->on('a', fn () => array_column($this->panel($host)['asks'], 'name')));
        $this->assertSame('none', $this->panel($cal)['away']['state']);
        // Another person cannot take Ben's question back.
        $this->actingAs($cal)->deleteJson('/broadcasts/cohosts/'.DB::table('room_cohosts')->where('user_id', $ben->id)->value('id'))->assertStatus(404);
    }

    public function test_a_box_that_was_off_hears_the_answer_later_and_a_silent_box_leaves_the_live_list(): void
    {
        $host = $this->host();
        $this->useBox('b');
        $ben = $this->streamer('Ben');
        $this->asks($ben)->assertOk();

        // The host allows while box B is off. Box B hears it at the next minute.
        $this->down = true;
        $id = $this->on('a', function () use ($host) {
            $id = (string) DB::table('room_cohosts')->value('id');
            $this->actingAs($host)->postJson("/broadcasts/cohosts/$id/allow")->assertOk();
            $this->assertNull(DB::table('room_cohosts')->value('told_at'));

            return $id;
        });
        $this->assertSame('asked', DB::table('room_cohosts')->value('status'));
        $this->down = false;
        $this->on('a', fn () => app(Cohosts::class)->tick());
        $this->assertSame('allowed', DB::table('room_cohosts')->value('status'));
        $this->assertNotNull($this->on('a', fn () => DB::table('room_cohosts')->value('told_at')));

        // Each minute box B says that Ben is still live, so Ben stays on the list.
        $mine = (string) $this->goLive($ben)->assertOk()->json('broadcast.id');
        for ($i = 0; $i < 6; $i++) {
            $this->travel(60)->seconds();
            DB::table('room_broadcasts')->where('id', $mine)->update(['last_chunk_at' => now()]);
            app(Cohosts::class)->tick();
        }
        $this->on('a', fn () => $this->assertCount(1, $this->panel($host)['live']));

        // Box B loses its line. Ben leaves the list of box A when the lease runs out.
        $this->down = true;
        $this->travel(Cohosts::LEASE_SECONDS + 1)->seconds();
        $this->on('a', fn () => $this->assertSame([], $this->panel($host)['live']));

        // The people in the room cannot see any more that Ben is live. So box B stops the broadcast by itself, with the line still down.
        DB::table('room_broadcasts')->where('id', $mine)->update(['last_chunk_at' => now()]);
        app(Cohosts::class)->tick();
        $this->assertSame(['ended', 'call'], array_values((array) DB::table('room_broadcasts')->where('id', $mine)->first(['status', 'ended_by'])));

        // One minute without an answer ends nothing.
        $this->down = false;
        $mine = (string) $this->goLive($ben)->assertOk()->json('broadcast.id');
        $this->down = true;
        app(Cohosts::class)->tick();
        $this->assertSame('starting', DB::table('room_broadcasts')->where('id', $mine)->value('status'));

        // The host ends a broadcast while box B is off. The next minute of box B stops it and keeps the refusal.
        $this->down = false;
        $mine = (string) $this->goLive($ben)->assertOk()->json('broadcast.id');
        $this->down = true;
        $this->on('a', fn () => $this->actingAs($host)->postJson("/broadcasts/cohosts/$id/end")->assertOk());
        $this->assertSame('starting', DB::table('room_broadcasts')->where('id', $mine)->value('status'));
        $this->down = false;
        app(Cohosts::class)->tick();
        $this->assertSame(['ended', 'host'], array_values((array) DB::table('room_broadcasts')->where('id', $mine)->first(['status', 'ended_by'])));
        $this->assertSame('refused', DB::table('room_cohosts')->value('status'));
    }

    public function test_a_public_room_has_no_host_and_the_owner_of_the_box_can_end_a_broadcast(): void
    {
        $this->host();
        $this->useBox('b');
        $ben = $this->streamer('Ben');
        // The public square is open: the answer is yes at once, the same as for a person of that box.
        $this->asks($ben, self::SQUARE)->assertOk()->assertJsonPath('state', 'allowed');
        $mine = (string) $this->goLive($ben, self::SQUARE)->assertOk()->json('broadcast.id');
        $this->on('a', function () {
            $owner = $this->person('Olaf', true);
            $seen = $this->panel($owner, self::SQUARE)['live'];
            $this->assertSame(['Ben', true], [$seen[0]['by'], $seen[0]['can_end']]);
            $this->actingAs($owner)->postJson('/broadcasts/cohosts/'.$seen[0]['id'].'/end')->assertOk();
            $this->assertSame([], $this->panel($owner, self::SQUARE)['live']);
        });
        $this->assertSame(['ended', 'operator'], array_values((array) DB::table('room_broadcasts')->where('id', $mine)->first(['status', 'ended_by'])));
        // The owner of the box refused nobody: Ben starts again.
        $this->goLive($ben, self::SQUARE)->assertOk();
    }

    public function test_the_address_of_the_room_is_enough_and_after_the_yes_the_room_opens_on_the_own_box(): void
    {
        config(['matrix.livekit.api_key' => 'fixture-key', 'matrix.livekit.api_secret' => 'fixture-call-secret-for-tests', 'matrix.livekit.public_url' => 'wss://calls.box-a.example.test']);
        $taken = [];
        $this->app->bind(\App\Services\Rooms\LiveKitRoomAdmin::class, function () use (&$taken) {
            return new class($taken) extends \App\Services\Rooms\LiveKitRoomAdmin
            {
                public function __construct(private array &$taken) {}

                public function removeParticipant(string $room, string $identity): bool
                {
                    $this->taken[] = [$room, $identity];

                    return true;
                }
            };
        });
        $host = $this->host();
        $this->useBox('b');
        $ben = $this->streamer('Ben');

        // The address Hana copied from her browser. The name of the room stays on box A until the yes.
        $id = (string) $this->asks($ben, self::URLS['a'].'/civic/rooms/fairroom22')->assertOk()->assertJsonPath('state', 'asked')->json('id');
        $this->assertSame([['id' => $id, 'room' => self::ROOM, 'title' => null, 'box' => 'Ash box', 'state' => 'asked']], $this->actingAs($ben)->getJson('/broadcasts/cohosts')->assertOk()->json('requests'));
        $this->actingAs($ben)->postJson("/broadcasts/cohosts/$id/call-token")->assertStatus(403);
        $asked = $this->on('a', fn () => (string) $this->panel($host)['asks'][0]['id']);
        $this->on('a', fn () => $this->actingAs($host)->postJson("/broadcasts/cohosts/$asked/allow")->assertOk());
        $this->assertSame(['The fair room', 'allowed'], array_values(array_intersect_key($this->actingAs($ben)->getJson('/broadcasts/cohosts')->json('requests.0'), ['title' => 0, 'state' => 0])));

        // The page, and the pass: for this one room, short, as Ben of box B, with no right over the room.
        $this->actingAs($ben)->get("/broadcasts/rooms/$id")->assertOk()->assertInertia(fn ($p) => $p->component('Personal/AwayRooms', false)->where('currentId', $id)->where('requests.0.room', self::ROOM));
        $pass = $this->actingAs($ben)->postJson("/broadcasts/cohosts/$id/call-token")->assertOk()->json();
        $this->assertSame('wss://calls.box-a.example.test', $pass['sfu_url']);
        $claims = app(\App\Services\Matrix\LiveKitTokenService::class)->verify($pass['token']);
        $this->assertSame(['@u-ben:box-b.example.test', self::ROOM, Cohosts::PASS_SECONDS], [$claims['sub'], $claims['video']['room'], $claims['exp'] - $claims['nbf']]);
        $this->assertArrayNotHasKey('roomAdmin', $claims['video']);
        // Another person of box B cannot use Ben's yes, and does not see it.
        $cal = $this->streamer('Cal');
        $this->actingAs($cal)->postJson("/broadcasts/cohosts/$id/call-token")->assertStatus(403);
        $this->assertSame([], $this->actingAs($cal)->getJson('/broadcasts/cohosts')->json('requests'));

        // The same address asked again keeps one request on each box, and the yes stands.
        $this->asks($ben, 'box-a.example.test/civic/rooms/fairroom22')->assertOk()->assertJson(['state' => 'allowed', 'id' => $id]);
        $this->assertSame([1, 1], [DB::table('room_cohosts')->count(), $this->on('a', fn () => DB::table('room_cohosts')->count())]);

        // Work row W-1119: the room is recorded on box A. Ben is told on box B, before the entry too.
        $this->assertFalse(app(Cohosts::class)->awayView($ben, self::ROOM)['recorded']);
        $this->mock(\App\Services\Rooms\MeetingState::class, fn ($m) => $m->shouldReceive('recorded')->with(self::ROOM)->andReturn(true));
        $this->travel(Cohosts::FRESH_SECONDS + 1)->seconds();
        $this->assertTrue(app(Cohosts::class)->awayView($ben, self::ROOM)['recorded']);
        $this->app->forgetInstance(\App\Services\Rooms\MeetingState::class);

        // Hana takes the yes back before Ben is live: no pass, no start, and Ben leaves the call.
        $this->on('a', fn () => $this->actingAs($host)->postJson("/broadcasts/cohosts/$asked/refuse")->assertOk());
        $this->assertSame([[self::ROOM, '@u-ben:box-b.example.test']], $taken);
        $this->actingAs($ben)->postJson("/broadcasts/cohosts/$id/call-token")->assertStatus(403);
        $this->goLive($ben)->assertStatus(422);

        // The public square by its address; an address of a box this box does not know; a page that is no room.
        $this->asks($ben, self::URLS['a'].'/civic/commons/square?jurisdiction=ashford')->assertOk()->assertJsonPath('state', 'allowed');
        $this->asks($ben, 'https://elsewhere.example.test/civic/rooms/fairroom22')->assertStatus(422);
        $this->asks($ben, self::URLS['a'].'/civic/rooms/nosuchroom')->assertStatus(422)->assertJsonPath('message', 'Ash box does not hold this room.');
    }

    /** The room gate lets a person of the box broadcast the commons and the own private rooms only. A person of another box gets no more. */
    public function test_a_room_of_an_institution_or_a_retired_room_takes_no_question_from_another_box(): void
    {
        $this->host();
        $this->on('a', function () {
            foreach (['board' => ['institution', false], 'organization' => ['org_private', false], 'case' => ['commons', true]] as $entity => [$type, $public]) {
                DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => "!open-$entity:box-a.example.test", 'entity_type' => $entity, 'entity_id' => (string) Str::uuid(), 'room_type' => $type, 'is_public' => $public]);
            }
            DB::table('social_spaces')->insert(['id' => $space = (string) Str::uuid(), 'owner_user_id' => null]);
            DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => '!open-nobody:box-a.example.test', 'entity_type' => 'social_space', 'entity_id' => $space, 'room_type' => 'user_private']);
        });
        $this->useBox('b');
        $ben = $this->streamer('Ben');
        foreach (['board', 'organization', 'case', 'nobody'] as $name) {
            $this->asks($ben, "!open-$name:box-a.example.test")->assertStatus(422)->assertJsonPath('message', 'Ash box does not hold this room.');
        }
        // A room that is retired after the yes starts nothing.
        $this->asks($ben, self::SQUARE)->assertOk();
        $this->on('a', fn () => DB::table('matrix_rooms')->where('matrix_room_id', self::SQUARE)->update(['tombstoned_at' => now()]));
        $this->goLive($ben, self::SQUARE)->assertStatus(422);
        $this->assertSame(0, DB::table('room_broadcasts')->count());
    }

    public function test_a_room_is_not_full_of_old_questions_and_a_box_speaks_for_its_own_people_only(): void
    {
        $this->host();
        $this->useBox('b');
        $send = fn (array $body) => app(\App\Services\Federation\FederationClient::class)->post(self::URLS['a'], Cohosts::WIRE_PATH, $body, 6);
        $ask = fn (string $room, string $person) => $send(['op' => 'ask', 'ref' => (string) Str::uuid(), 'room' => $room, 'person' => $person, 'name' => 'Guest']);
        $this->assertSame(422, $ask(self::ROOM, '@u-hana:box-a.example.test')->status());

        for ($i = 0; $i < Cohosts::MAX_REQUESTS; $i++) {
            $this->assertSame('allowed', $ask(self::SQUARE, "@u-p$i:box-b.example.test")->json('state'));
            $this->assertSame('asked', $ask(self::ROOM, "@u-p$i:box-b.example.test")->json('state'));
        }
        // Nobody is live from the square, so its old answers make room. The questions in the room of Hana wait for her.
        $this->assertSame('allowed', $ask(self::SQUARE, '@u-new:box-b.example.test')->json('state'));
        $this->assertSame('busy', $ask(self::ROOM, '@u-new:box-b.example.test')->json('state'));
        $ref = (string) $this->on('a', fn () => DB::table('room_cohosts')->where('room', self::ROOM)->value('ref'));
        $this->assertSame('ok', $send(['op' => 'withdraw', 'ref' => $ref])->json('state'));
        $this->assertSame('asked', $ask(self::ROOM, '@u-new:box-b.example.test')->json('state'));
    }

    public function test_a_start_that_the_repeater_refuses_leaves_nobody_on_the_live_list(): void
    {
        [$host, $ben] = $this->allowed();
        DB::table('stream_repeaters')->insert(['id' => $rep = (string) Str::uuid(), 'direction' => 'in', 'peer_server_id' => (string) Str::uuid(), 'peer_name' => 'Cedar box', 'max_places' => 3, 'max_streams' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->app->instance(\App\Services\Broadcast\Repeaters::class, new class((object) ['id' => $rep, 'peer_name' => 'Cedar box']) extends \App\Services\Broadcast\Repeaters
        {
            public function __construct(private object $box) {}

            public function chosen(string $userId): ?object
            {
                return $this->box;
            }

            public function open(object $repeater, string $id, string $title, string $framing, array $shown, array $addresses): array
            {
                return ['error' => 'Cedar box did not take the stream.'];
            }
        });
        $this->goLive($ben)->assertStatus(422)->assertJsonPath('message', 'Cedar box did not take the stream.');
        $this->on('a', fn () => $this->assertSame([], $this->panel($host)['live']));
    }

    public function test_a_room_of_this_box_and_a_message_that_is_not_in_order_change_nothing(): void
    {
        $host = $this->host();
        // A room of the own box needs no question, and its start goes through the room gate as before.
        $this->on('a', function () use ($host) {
            $this->assertNull($this->panel($host)['away']);
            $this->asks($host)->assertStatus(422);
            $this->actingAs($host)->postJson('/broadcasts', ['room' => self::ROOM, 'on_node' => true])->assertOk();
            $this->actingAs($this->person('Stranger'))->postJson('/broadcasts', ['room' => self::ROOM, 'on_node' => true])->assertStatus(422)->assertJsonPath('message', 'You are not in this room.');
        });
        $this->useBox('b');
        $ben = $this->streamer('Ben');
        // A room that names a box this box does not know, or a room box A does not hold.
        $this->assertNull($this->panel($ben, '!open:elsewhere.example.test')['away']);
        $this->goLive($ben, '!open:elsewhere.example.test')->assertOk();
        $this->asks($ben, '!open:elsewhere.example.test')->assertStatus(422)->assertJsonPath('message', 'This address is not a room on a box that is connected to this box.');
        $this->asks($ben, '!nothing:box-a.example.test')->assertStatus(422)->assertJsonPath('message', 'Ash box does not hold this room.');
        $this->assertSame(0, DB::table('room_cohosts')->count());

        // An unsigned message is not read. A signed one with no question behind it starts nothing.
        $this->on('a', fn () => $this->postJson(Cohosts::WIRE_PATH, ['op' => 'ask'])->assertStatus(401));
        $send = fn (array $body) => app(\App\Services\Federation\FederationClient::class)->post(self::URLS['a'], Cohosts::WIRE_PATH, $body, 6);
        $ref = (string) Str::uuid();
        $this->assertSame(404, $send(['op' => 'live', 'ref' => $ref, 'broadcast' => (string) Str::uuid(), 'services' => []])->status());
        $this->assertSame(422, $send(['op' => 'ask', 'ref' => 'x', 'room' => self::ROOM, 'person' => '@u-ben:box-b.example.test', 'name' => 'Ben'])->status());
        $this->assertSame(422, $send(['op' => 'ask', 'ref' => $ref, 'room' => self::ROOM, 'person' => 'ben', 'name' => 'Ben'])->status());
        $this->assertSame(422, $send(['op' => 'nothing', 'ref' => $ref])->status());
        $this->assertSame('asked', $send(['op' => 'ask', 'ref' => $ref, 'room' => self::ROOM, 'person' => '@u-ben:box-b.example.test', 'name' => 'Ben'])->json('state'));
        $this->assertSame(403, $send(['op' => 'live', 'ref' => $ref, 'broadcast' => (string) Str::uuid(), 'services' => []])->status());
        // A watch address that is not on the box that speaks is not shown.
        $this->on('a', fn () => $this->actingAs($host)->postJson('/broadcasts/cohosts/'.DB::table('room_cohosts')->value('id').'/allow')->assertOk());
        $this->assertSame('live', $send(['op' => 'live', 'ref' => $ref, 'broadcast' => (string) Str::uuid(), 'services' => ['rtmp', 'bad service!'], 'on_box' => true, 'watch' => 'https://elsewhere.example.test/live/x'])->json('state'));
        $this->on('a', function () {
            $row = DB::table('room_cohosts')->first();
            $this->assertNull($row->watch_url);
            $this->assertSame(['rtmp'], json_decode($row->places, true)['services']);
        });
    }
}
