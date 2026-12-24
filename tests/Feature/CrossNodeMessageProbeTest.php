<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Federation\FederationClient;
use App\Services\Mesh\Probes\CrossNodeMessageProbe;
use App\Services\Mesh\TwoNodeCheck;
use App\Services\Mesh\TwoNodeProbe;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Support\StoredText;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0546 - the message_relay step of the two-node check (CrossNodeMessageProbe). Runs on the
 * sqlite fixture connection, in the fixture of MessagesAcrossNodesTest. The second node is a key
 * pair that signs what it sends here, and a faked HTTP answer for what this node sends there.
 *
 * Proven here: the probe passes against a good node, fails with a plain reason against a node
 * that refuses, is skipped when no link or no grant exists, sends no message to a person, and
 * leaves every row of this node as it found it.
 */
class CrossNodeMessageProbeTest extends TestCase
{
    private const TREE = 'meck.nc.usa.earth';

    private const ROOT = 'worldofstatecraft.org';

    private const WIRE = '/api/federation/direct-message';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** How the simulated other node answers on its message path: up, down or refused. */
    private string $peer = 'up';

    /** @var list<array<string, mixed>> what this node sent to the other node on the message path */
    private array $wire = [];

    /** The other node: its row id, its server id and the secret key it signs with. */
    private array $oak = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign node messages.');
        }
        foreach (['org_memberships', 'org_staff_grants', 'organizations', 'instance_settings', 'federation_peers', 'matrix_identities', 'social_profiles',
            'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests',
            'web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        // Stand-ins for the organizations module, in the shape JoinLinks reads.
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
        // The device table points at jurisdictions. The smallest form is enough.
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
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Meck node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'tree_name' => self::TREE, 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        config([
            'cga.federation_self_url' => 'https://meck.example.test', 'cga.reach.mesh_roots' => [self::ROOT],
            'matrix.appservice.as_token' => null, 'matrix.appservice.hs_token' => null, 'messages.encryption' => 'auto',
            'messages.attachments.max_mb' => 1, 'messages.attachments.disk' => 'local', 'messages.group_max' => 50,
        ]);
        Cache::flush();
        Storage::fake('local');
        NotificationSettings::reset();
        WebPushService::reset();

        // The second node: trusted here, with its own signing key.
        $pair = sodium_crypto_sign_keypair();
        $this->oak = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert([
            'id' => $this->oak['id'], 'server_id' => $this->oak['server_id'], 'name' => 'Oak node', 'url' => 'https://oak.example.test',
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established',
            'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->farPlace($this->oak['server_id']);

        // What the second node answers. A working node finds no message for a read mark of an
        // unknown message and answers "unknown", as DirectMessageController does.
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_starts_with($url, 'https://oak.example.test'.self::WIRE)) {
                $body = (array) json_decode($request->body(), true);
                $this->wire[] = $body;

                return match ($this->peer) {
                    'down' => Http::response([], 500),
                    'refused' => Http::response(['state' => 'refused'], 403),
                    default => ($body['type'] ?? '') === 'read' ? Http::response(['state' => 'unknown'], 404) : Http::response(['state' => 'stored'], 200),
                };
            }
            if (str_starts_with($url, 'https://oak.example.test/api/federation/join-link')) {
                return Http::response(['state' => 'pending'], 200);
            }
            if (str_starts_with($url, 'https://oak.example.test/api/federation/consent-entry')) {
                return Http::response(['state' => 'ok'], 200);
            }

            return Http::response([], 404);
        });

        // No test reaches a push service.
        $this->app->instance(WebPushService::class, new class extends WebPushService
        {
            public function send(array $subscription, array $payload): string
            {
                return 'accepted';
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        parent::tearDown();
    }

    /** A person of this node with an address of their own first name in the place of this node. */
    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        $name = ucfirst(strtok($email, '@'));
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('addresses')->insert([
            'id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => $id, 'name' => $name, 'local' => strtolower($name), 'sub' => '',
            'box_slug' => null, 'chain' => self::TREE, 'zone' => self::TREE, 'zone_kind' => 'tree', 'created_by' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /** Addresses under "far.earth" resolve to the second node. */
    private function farPlace(string $server): void
    {
        $real = app(AddressBook::class);
        $this->app->instance(AddressBook::class, new class($real, $server) extends AddressBook
        {
            public function __construct(private readonly AddressBook $real, private readonly string $server) {}

            public function ready(): bool
            {
                return true;
            }

            public function mine(User $by): array
            {
                return $this->real->mine($by);
            }

            public function resolve(string $text, ?string $store = null): array
            {
                if (! str_ends_with(strtolower(trim($text)), '@far.earth')) {
                    return $this->real->resolve($text, $store);
                }
                $name = substr(trim($text), 0, (int) strpos(trim($text), '@'));

                return [
                    'address' => ['form' => 'mailbox', 'name' => $name, 'local' => strtolower($name), 'subs' => [], 'unique' => null, 'alias' => null, 'chain' => 'far.earth', 'labels' => ['far', 'earth'], 'root' => null],
                    'kind' => 'tree',
                    'text' => ['short' => $name.'@far.earth', 'full' => $name.'@far.earth.worldofstatecraft.org', 'web' => null],
                    'owner' => null,
                    'boxes' => [['server_id' => $this->server, 'name' => 'far.earth', 'tier' => 'tree', 'url' => 'https://oak.example.test', 'addresses' => [], 'datastores' => [], 'trust' => 'pinned']],
                    'stopped' => null,
                ];
            }
        });
    }

    /** The second node sends one signed request to this node. */
    private function fromOak(string $path, array $body): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $this->oak['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
        app('auth')->forgetGuards();

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $this->oak['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** The person asks Kim on the second node for a link that covers messages, and that node approves it. Returns the link id. */
    private function linkToKim(User $by): string
    {
        $this->actingAs($by)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $this->oak['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['messages']])->assertOk();
        $request = DB::table('join_requests')->where('requester_user_id', $by->id)->orderByDesc('created_at')->first();
        $this->fromOak('/api/federation/join-link', ['type' => 'decision', 'wire_id' => $request->wire_id, 'decision' => 'approved', 'scopes' => ['messages'], 'decided_by_name' => 'Kim'])->assertOk();

        return (string) DB::table('peer_links')->where('join_request_id', $request->id)->value('id');
    }

    /** The person shares their messages with the other side of the link: the grant in the consent ledger. */
    private function grantMessages(User $by, string $linkId): void
    {
        $this->actingAs($by)->postJson('/settings/sharing', ['link_id' => $linkId, 'what_type' => 'store', 'what_id' => 'messages', 'verbs' => ['read'], 'days' => null])->assertOk();
    }

    /** Link, grant, a conversation with Kim, one delivered message and one that waits because the other node was down. */
    private function talkToKim(User $by): void
    {
        $this->grantMessages($by, $this->linkToKim($by));
        $id = (string) $this->actingAs($by)->postJson('/messages', ['address' => 'Kim@far.earth'])->assertCreated()->json('conversation.id');
        $this->actingAs($by)->postJson("/messages/$id/messages", ['body' => 'Hello Kim'])->assertCreated()->assertJsonPath('message.delivery', 'sent');
        $this->peer = 'down';
        $this->actingAs($by)->postJson("/messages/$id/messages", ['body' => 'Are you there?'])->assertCreated()->assertJsonPath('message.delivery', 'failed');
    }

    /** Every row of the tables the probe could touch, to compare before and after. */
    private function snapshot(): array
    {
        $out = [];
        foreach (['dm_conversations', 'dm_members', 'dm_messages', 'dm_reports', 'consent_grants', 'consent_entries', 'peer_links', 'join_requests'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    private function probeAs(User $by): array
    {
        $out = app(CrossNodeMessageProbe::class)->probe(FederationPeer::query()->findOrFail($this->oak['id']), $by);
        self::assertStringContainsString("\x1e", $out['detail'], 'The detail is made with StoredText::of().');

        return ['detail' => StoredText::read($out['detail'])] + $out;
    }

    /** @return list<array<string, mixed>> what this node sent on the message path, of one type */
    private function sentOfType(string $type): array
    {
        return array_values(array_filter($this->wire, fn ($e) => ($e['type'] ?? '') === $type));
    }

    public function test_the_probe_passes_against_a_good_node_and_changes_no_row(): void
    {
        $bo = $this->person('bo@example.test');
        $this->talkToKim($bo);
        $this->peer = 'up';
        $before = $this->snapshot();
        $messages = count($this->sentOfType('message'));

        $this->assertInstanceOf(TwoNodeProbe::class, app(CrossNodeMessageProbe::class));
        $this->assertSame(TwoNodeCheck::PROBES['message_relay'], CrossNodeMessageProbe::class);
        $out = $this->probeAs($bo);
        $this->assertTrue($out['ok'], $out['detail']);
        $this->assertEmpty($out['skipped'] ?? false);
        $this->assertStringContainsString('route to Oak node, and 1 message waits for it.', $out['detail']);
        $this->assertStringContainsString('checked it and stored nothing', $out['detail']);
        $this->assertStringNotContainsString('Are you there', $out['detail']);

        // One signed read mark of a message that does not exist went out. No message went to Kim.
        $this->assertCount($messages, $this->sentOfType('message'));
        $reads = $this->sentOfType('read');
        $this->assertCount(1, $reads);
        $this->assertTrue(Str::isUuid((string) $reads[0]['up_to_wire_id']));
        $this->assertSame(0, DB::table('dm_messages')->where('wire_id', $reads[0]['up_to_wire_id'])->count());
        // The waiting message still waits, untouched, and no row was made or changed.
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_probe_fails_with_a_plain_reason_against_a_node_that_refuses(): void
    {
        $bo = $this->person('bo@example.test');
        $this->talkToKim($bo);
        $this->peer = 'refused';
        $before = $this->snapshot();

        $out = $this->probeAs($bo);
        $this->assertFalse($out['ok']);
        $this->assertEmpty($out['skipped'] ?? false);
        $this->assertStringContainsString('refused the signed test item (code 403, refused)', $out['detail']);

        // A node that does not answer is a fault too, with its own reason.
        $this->peer = 'down';
        $down = $this->probeAs($bo);
        $this->assertFalse($down['ok']);
        $this->assertStringContainsString('did not take the signed test item (code 500)', $down['detail']);
        $this->assertCount(2, $this->sentOfType('message'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_probe_is_skipped_when_no_route_exists_and_names_what_is_missing(): void
    {
        $bo = $this->person('bo@example.test');
        $before = $this->snapshot();

        $none = $this->probeAs($bo);
        $this->assertTrue($none['skipped']);
        $this->assertFalse($none['ok']);
        $this->assertStringContainsString('no active link to a person on Oak node', $none['detail']);
        $this->assertSame($before, $this->snapshot());

        // With the link but no grant of the messages, the grant is what is missing.
        $this->linkToKim($bo);
        $before = $this->snapshot();
        $noGrant = $this->probeAs($bo);
        $this->assertTrue($noGrant['skipped']);
        $this->assertStringContainsString('no live grant of your messages', $noGrant['detail']);
        $this->assertSame([], $this->wire);
        $this->assertSame($before, $this->snapshot());
    }
}
