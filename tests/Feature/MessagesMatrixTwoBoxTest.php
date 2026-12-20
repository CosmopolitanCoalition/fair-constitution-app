<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessagePrivacy;
use App\Services\Messages\PeerLinkTransport;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0546: one person writes, sends media and calls another by address, on the same node or
 * across nodes, with end-to-end encryption.
 *
 * Box A and box B are two sqlite databases in this one process, each with its own node key, its
 * own Matrix server name and its own side of an approved person link that covers messages. A
 * message one box sends is the real signed request: the faked HTTP client hands it to the
 * application with the other box's database in place. Each box's homeserver is faked at the
 * client API: it records the encrypted rooms it is asked to make.
 *
 * Proven here: the box that starts a conversation asks the other box over the signed link for the
 * Matrix name of the person, makes an encrypted room on its homeserver and invites that name; the
 * other box records the same room, so the conversation is in both lists; neither box stores or
 * sends any text or file of it (the Matrix apps carry text, files and calls, end-to-end
 * encrypted); a call opens that room in the Matrix app; the same holds on one node. A box with no
 * link is refused, a room on a third server is refused, and a box with no Matrix keeps the
 * conversation on the signed node link and says it is not end-to-end encrypted.
 *
 * Not proven here: Matrix federation between the two homeservers, and the clients' own
 * encryption. Those run in Synapse and in the Matrix apps, on two real boxes.
 */
class MessagesMatrixTwoBoxTest extends TestCase
{
    private const URLS = ['a' => 'https://box-a.example.test', 'b' => 'https://box-b.example.test'];

    private const HOMESERVERS = ['a' => 'http://synapse-a.test', 'b' => 'http://synapse-b.test'];

    private const MATRIX_NAMES = ['a' => 'a.matrix.test', 'b' => 'b.matrix.test'];

    private const TREES = ['a' => 'ash.earth.mesh.example.test', 'b' => 'birch.earth.mesh.example.test'];

    private string $box = 'a';

    private array $keys = [];

    private array $tokens = [];

    private array $ids = [];

    /** Does the box run Matrix? */
    private array $matrix = ['a' => true, 'b' => true];

    /** @var array<string, list<array<string, mixed>>> the rooms each homeserver was asked to make */
    private array $rooms = ['a' => [], 'b' => []];

    /** @var list<array<string, mixed>> every body sent on the message path, with the box it went to */
    private array $wire = [];

    /** A message a box answered with a fault of its own. Every test ends with none. */
    private array $faults = [];

    /** @var array<string, array{box: string, id: string}> address => where the person is */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the node keys.');
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        Cache::flush();
        Storage::fake('local');
        NotificationSettings::reset();
        WebPushService::reset();
        $this->app->instance(WebPushService::class, new class extends WebPushService
        {
            public function send(array $subscription, array $payload): string
            {
                return 'accepted';
            }
        });
        $this->addressBook();

        $names = ['a' => 'Ash box', 'b' => 'Birch box'];
        foreach (['a', 'b'] as $box) {
            config(["database.connections.box_$box" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            $this->keys[$box] = 'base64:'.base64_encode(random_bytes(32));
            // The appservice tokens of each homeserver, made for this run.
            $this->tokens[$box] = [Str::random(40), Str::random(40)];
            $this->useBox($box);
            $this->tables();
            DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => $names[$box], 'federation_enabled' => true,
                'tree_name' => self::TREES[$box], 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $identity = app(InstanceIdentityService::class);
            $this->ids[$box] = ['server_id' => $identity->serverId(), 'public' => $identity->publicKey(), 'name' => $names[$box], 'peer_id' => (string) Str::uuid()];
        }
        foreach (['a' => 'b', 'b' => 'a'] as $box => $other) {
            $this->useBox($box);
            DB::table('federation_peers')->insert(['id' => $this->ids[$other]['peer_id'], 'server_id' => $this->ids[$other]['server_id'], 'name' => $this->ids[$other]['name'],
                'url' => self::URLS[$other], 'public_key' => $this->ids[$other]['public'], 'status' => 'trust_established', 'relation' => 'sovereign',
                'metadata' => json_encode(['matrix_server_name' => self::MATRIX_NAMES[$other]]), 'created_at' => now(), 'updated_at' => now()]);
        }
        Http::fake(fn (OutgoingRequest $r) => $this->carry($r));
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        $this->assertSame([], $this->faults, 'no box answered a message with a fault');
        NotificationSettings::reset();
        WebPushService::reset();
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
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->string('tree_name', 255)->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id')->nullable();
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->default(0);
            $t->bigInteger('peer_head_seq')->default(0);
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('matrix_identities', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('matrix_localpart');
            $t->string('matrix_user_id');
            $t->text('device_master_key')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('handle')->nullable();
            $t->string('display_name')->nullable();
            $t->string('visibility')->default('private');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_18_150000_create_addresses_and_credential_assets', '2026_12_19_100000_create_direct_messages',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications',
            '2026_12_26_180000_messages_across_nodes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** Puts one box in place: its database, its application key and its homeserver. */
    private function useBox(string $box): void
    {
        $this->box = $box;
        config([
            'database.default' => "box_$box", 'app.key' => $this->keys[$box],
            'cga.federation_self_url' => self::URLS[$box], 'messages.encryption' => 'auto',
            'matrix.server_name' => self::MATRIX_NAMES[$box], 'matrix.synapse_url' => self::HOMESERVERS[$box],
            'matrix.appservice.as_token' => $this->matrix[$box] ? $this->tokens[$box][0] : null,
            'matrix.appservice.hs_token' => $this->matrix[$box] ? $this->tokens[$box][1] : null,
        ]);
        DB::setDefaultConnection("box_$box");
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        foreach ([InstanceIdentityService::class, JoinLinks::class, ConsentLedger::class, DirectMessages::class, MessagePrivacy::class, PeerLinkTransport::class] as $service) {
            $this->app->forgetInstance($service);
        }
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

    /** A signed request reaches the other box. A homeserver call reaches that box's fake homeserver. */
    private function carry(OutgoingRequest $r): \GuzzleHttp\Promise\PromiseInterface
    {
        $url = $r->url();
        foreach (self::HOMESERVERS as $box => $home) {
            if (str_starts_with($url, $home)) {
                return $this->homeserver($box, $r);
            }
        }
        $to = str_starts_with($url, self::URLS['a']) ? 'a' : (str_starts_with($url, self::URLS['b']) ? 'b' : null);
        if ($to === null) {
            throw new ConnectionException('Nothing answers at '.$url);
        }
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($r->headers() as $name => $values) {
            if (stripos($name, 'X-Federation-') === 0) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = (string) ($values[0] ?? '');
            }
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($path === PeerLinkTransport::WIRE_PATH) {
            $this->wire[] = ['box' => $to] + (array) json_decode($r->body(), true);
        }
        $answer = $this->on($to, fn () => $this->call('POST', $path, server: $server, content: $r->body()));
        if ($answer->getStatusCode() >= 500) {
            $this->faults[] = $path.' on box '.$to.': '.($answer->exception?->getMessage() ?? $answer->getStatusCode());
        }

        return Http::response((string) $answer->getContent(), $answer->getStatusCode(), ['Content-Type' => 'application/json']);
    }

    /** The client API of one box's homeserver, as far as making an encrypted room needs it. */
    private function homeserver(string $box, OutgoingRequest $r): \GuzzleHttp\Promise\PromiseInterface
    {
        if ($r->header('Authorization') !== ['Bearer '.$this->tokens[$box][0]]) {
            return Http::response(['errcode' => 'M_UNKNOWN_TOKEN'], 401);
        }
        if (str_contains($r->url(), '/_matrix/client/v3/capabilities')) {
            return Http::response(['capabilities' => ['m.room_versions' => ['default' => '11', 'available' => ['11' => 'stable']]]]);
        }
        if (str_contains($r->url(), '/_matrix/client/v3/createRoom')) {
            $room = '!'.Str::random(18).':'.self::MATRIX_NAMES[$box];
            $this->rooms[$box][] = ['room_id' => $room] + $r->data();

            return Http::response(['room_id' => $room]);
        }

        return Http::response([], 404);
    }

    /** Addresses: a person's own name under the tree of their box. Each box knows only its own people. */
    private function addressBook(): void
    {
        $test = $this;
        $this->app->instance(AddressBook::class, new class($test) extends AddressBook
        {
            public function __construct(private readonly MessagesMatrixTwoBoxTest $test) {}

            public function ready(): bool
            {
                return true;
            }

            public function mine(User $by): array
            {
                $address = $this->test->addressOf((string) $by->id);

                return $address === null ? [] : [['owner' => ['type' => 'user', 'id' => (string) $by->id], 'sub' => '', 'full' => $address, 'short' => $address]];
            }

            public function resolve(string $text, ?string $store = null): array
            {
                return $this->test->resolveAddress($text);
            }
        });
    }

    public function addressOf(string $userId): ?string
    {
        foreach ($this->people as $address => $where) {
            if ($where['id'] === $userId && $where['box'] === $this->box) {
                return $address;
            }
        }

        return null;
    }

    public function resolveAddress(string $text): array
    {
        $text = strtolower(trim($text));
        $where = $this->people[$text] ?? null;
        if ($where === null) {
            throw new \InvalidArgumentException('unknown');
        }
        $here = $where['box'] === $this->box;

        return [
            'address' => ['form' => 'mailbox', 'name' => ucfirst(strtok($text, '@'))],
            'kind' => 'tree', 'text' => ['short' => $text, 'full' => $text, 'web' => null],
            'owner' => $here ? ['type' => 'user', 'id' => $where['id']] : null,
            'boxes' => $here ? [['server_id' => $this->ids[$this->box]['server_id'], 'tier' => 'this_box']] : [['server_id' => $this->ids[$where['box']]['server_id'], 'tier' => 'tree']],
            'stopped' => null,
        ];
    }

    /** A person on the box in place, with an address of their name under its tree. */
    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower($name).'@example.test', 'password' => Hash::make(Str::random(20)),
            'created_at' => now(), 'updated_at' => now()]);
        $this->people[strtolower($name).'@'.self::TREES[$this->box]] = ['box' => $this->box, 'id' => $id];

        return User::query()->findOrFail($id);
    }

    private function at(string $name, string $box): string
    {
        return strtolower($name).'@'.self::TREES[$box];
    }

    /** Bo on box A and Kim on box B stand on one approved person link that covers messages, and Bo shares his messages under it. */
    private function link(User $bo, User $kim): void
    {
        $wire = (string) Str::uuid();
        $request = (string) Str::uuid();
        foreach (['a' => 'b', 'b' => 'a'] as $box => $other) {
            $this->on($box, function () use ($box, $other, $wire, $request, $bo, $kim) {
                DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => $wire, 'join_request_id' => $request,
                    'direction' => $box === 'a' ? 'outgoing' : 'incoming', 'kind' => 'person', 'target_label' => 'Kim', 'requester_name' => 'Bo',
                    'requester_user_id' => $box === 'a' ? $bo->id : null, 'target_id' => $box === 'b' ? $kim->id : null,
                    'peer_server_id' => $this->ids[$other]['server_id'], 'peer_name' => $this->ids[$other]['name'],
                    'scopes' => json_encode(['messages']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            });
        }
        $link = (string) DB::table('peer_links')->value('id');
        $this->actingAs($bo)->postJson('/settings/sharing', ['link_id' => $link, 'what_type' => 'store', 'what_id' => 'messages', 'verbs' => ['read']])->assertOk();
    }

    /** @return list<array<string, mixed>> the bodies of one type sent on the message path */
    private function sent(string $type): array
    {
        return array_values(array_filter($this->wire, fn ($e) => ($e['type'] ?? '') === $type));
    }

    // ── The tests ────────────────────────────────────────────────────────────────────────────

    public function test_a_conversation_across_two_nodes_is_one_encrypted_room_for_text_files_and_calls(): void
    {
        $bo = $this->person('Bo');
        $kim = $this->on('b', fn () => $this->person('Kim'));
        $this->link($bo, $kim);

        // Bo writes to Kim by address. Box A asks box B for Kim's Matrix name over the signed link.
        $view = $this->actingAs($bo)->postJson('/messages', ['address' => $this->at('kim', 'b')])->assertCreated()->json('conversation');
        $ask = $this->sent('matrix_id');
        $this->assertCount(1, $ask);
        $this->assertSame(['b', $this->at('kim', 'b'), $this->at('bo', 'a')], [$ask[0]['box'], $ask[0]['to'], $ask[0]['from']]);

        // Box A's homeserver made one encrypted room and invited Bo and Kim's name on box B's homeserver.
        $this->assertCount(1, $this->rooms['a']);
        $this->assertSame([], $this->rooms['b']);
        $made = $this->rooms['a'][0];
        $this->assertContains(['type' => 'm.room.encryption', 'state_key' => '', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2']], $made['initial_state']);
        $this->assertSame(['private_chat', true, 2], [$made['preset'], $made['is_direct'], count($made['invite'])]);
        $kimMxid = $this->on('b', fn () => app(MessagePrivacy::class)->mxidOf((string) $kim->id));
        $this->assertStringEndsWith(':'.self::MATRIX_NAMES['b'], (string) $kimMxid);
        $this->assertContains($kimMxid, $made['invite']);
        $this->assertSame(['matrix', 'matrix', true, false, true], [$view['protection'], $view['encryption']['mode'], $view['encryption']['end_to_end'], $view['encryption']['readable_here'], $view['other_box']]);
        $this->assertSame('https://matrix.to/#/'.rawurlencode($made['room_id']), $view['matrix_link']);

        // Box B was told the room. Kim's list holds the same encrypted conversation with Bo.
        $this->assertCount(1, $this->sent('matrix_room'));
        $kimSide = $this->on('b', function () use ($kim, $made) {
            $row = DB::table('dm_conversations')->first();
            $this->assertSame(['matrix', $made['room_id']], [$row->mode, $row->matrix_room_id]);
            $list = $this->actingAs($kim)->getJson('/messages/list')->assertOk()->json('data');
            $this->assertCount(1, $list);
            $this->assertTrue($list[0]['encryption']['end_to_end']);

            return $this->actingAs($kim)->getJson('/messages/'.$row->id)->assertOk()->json('conversation');
        });
        $this->assertSame(['matrix', $view['matrix_link'], $this->at('bo', 'a')], [$kimSide['protection'], $kimSide['matrix_link'], $kimSide['address']]);

        // Text and files are written in the Matrix apps. Neither node takes or stores one: it has no key of the room.
        $this->actingAs($bo)->postJson("/messages/{$view['id']}/messages", ['body' => 'Hello Kim'])->assertStatus(409);
        $this->actingAs($bo)->post("/messages/{$view['id']}/messages", ['file' => \Illuminate\Http\UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')], ['Accept' => 'application/json'])->assertStatus(409);
        $this->on('b', fn () => $this->actingAs($kim)->postJson("/messages/{$kimSide['id']}/messages", ['body' => 'Hello Bo'])->assertStatus(409));
        $this->assertSame([], $this->sent('message'));
        $this->assertSame(0, DB::table('dm_messages')->count());
        $this->assertSame(0, $this->on('b', fn () => DB::table('dm_messages')->count()));

        // A call opens the same room in the Matrix app, on either side. Its media uses the keys of the room.
        $this->actingAs($bo)->postJson("/messages/{$view['id']}/call")->assertOk()
            ->assertJsonPath('matrix_link', $view['matrix_link'])->assertJsonPath('end_to_end', true);
        $this->actingAs($bo)->postJson("/messages/{$view['id']}/call/token")->assertStatus(409)->assertJsonPath('matrix_link', $view['matrix_link']);
        $this->on('b', fn () => $this->actingAs($kim)->postJson("/messages/{$kimSide['id']}/call")->assertOk()->assertJsonPath('matrix_link', $view['matrix_link']));

        // Starting again finds the same conversation. No second room is made.
        $this->assertSame($view['id'], $this->actingAs($bo)->postJson('/messages', ['address' => $this->at('kim', 'b')])->assertCreated()->json('conversation.id'));
        $this->assertCount(1, $this->rooms['a']);
    }

    public function test_two_people_on_one_node_get_an_encrypted_room_and_call_in_it(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $view = $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('bo', 'a')])->assertCreated()->json('conversation');
        $this->assertSame(['matrix', true, false], [$view['protection'], $view['encryption']['end_to_end'], $view['other_box']]);
        $this->assertCount(1, $this->rooms['a']);
        $this->assertContains(['type' => 'm.room.encryption', 'state_key' => '', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2']], $this->rooms['a'][0]['initial_state']);
        $this->assertSame([], $this->wire);
        $this->actingAs($bo)->postJson("/messages/{$view['id']}/call")->assertOk()->assertJsonPath('end_to_end', true)->assertJsonPath('matrix_link', $view['matrix_link']);
        $this->actingAs($ann)->postJson("/messages/{$view['id']}/messages", ['body' => 'hi'])->assertStatus(409);
        $this->assertSame(0, DB::table('dm_messages')->count());
    }

    public function test_no_link_no_room_a_room_on_a_third_server_is_refused_and_a_node_without_matrix_says_so(): void
    {
        $bo = $this->person('Bo');
        $kim = $this->on('b', fn () => $this->person('Kim'));
        $peer = DB::table('federation_peers')->first();

        // With no link box B gives no Matrix name and records no room.
        $refused = app(PeerLinkTransport::class)->ask(['link_id' => (string) Str::uuid(), 'server_id' => $this->ids['b']['server_id']],
            ['type' => 'matrix_id', 'from' => $this->at('bo', 'a'), 'to' => $this->at('kim', 'b')]);
        $this->assertNull($refused);
        $this->link($bo, $kim);
        $room = ['type' => 'matrix_room', 'from' => $this->at('bo', 'a'), 'to' => $this->at('kim', 'b')];
        // A room that is not on box A's homeserver is refused. Box A cannot bring Kim into a room of a third server.
        $this->assertNull(app(PeerLinkTransport::class)->ask(['link_id' => '', 'server_id' => $this->ids['b']['server_id']], $room + ['room_id' => '!x:elsewhere.test']));
        $this->assertSame(0, $this->on('b', fn () => DB::table('dm_conversations')->count()));
        $this->assertFalse(MessagePrivacy::onServer('@kim:elsewhere.test', self::MATRIX_NAMES['b'], '@'));
        $this->assertTrue(MessagePrivacy::onServer('@kim:'.self::MATRIX_NAMES['b'], self::MATRIX_NAMES['b'], '@'));
        $this->assertNotNull($peer);

        // Box B runs no Matrix. The conversation travels on the signed node link, and the page says it is not end-to-end.
        $this->matrix['b'] = false;
        $view = $this->actingAs($bo)->postJson('/messages', ['address' => $this->at('kim', 'b')])->assertCreated()->json('conversation');
        $this->assertSame([], $this->rooms['a']);
        $this->assertSame(['node_link', false], [$view['protection'], $view['encryption']['end_to_end']]);
        $this->actingAs($bo)->postJson("/messages/{$view['id']}/call")->assertStatus(409);
        $this->actingAs($bo)->postJson("/messages/{$view['id']}/messages", ['body' => 'Hello Kim'])->assertCreated();
        $this->assertSame('Hello Kim', $this->sent('message')[0]['body']);
    }
}
