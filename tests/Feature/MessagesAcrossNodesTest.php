<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Federation\FederationClient;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessageCourier;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane messages-across (W-0546, W-0548): messages by address between two linked nodes, and the
 * notice of a new message.
 *
 * The second node is simulated: a key pair that signs what it sends here, and a faked HTTP answer
 * for what this node sends there. It can be up, down, or refusing. The push sender is replaced by
 * one that records what it was given, so no test reaches a push service.
 *
 * Proven here: a message leaves only with an approved link AND a live grant; a message the other
 * node did not take is sent again by the sweep; a read mark comes back; a report crosses the link
 * in both directions; a block and a refusal stop delivery; a withdrawn grant refuses the next try;
 * a notice holds no text unless previews are on, and quiet hours hold it.
 * Runs on the sqlite fixture connection only.
 */
class MessagesAcrossNodesTest extends TestCase
{
    private const TREE = 'meck.nc.usa.earth';

    private const ROOT = 'worldofstatecraft.org';

    private const WIRE = '/api/federation/direct-message';

    private const KIM = 'kim@far.earth.worldofstatecraft.org';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** How the simulated other node answers a message: up, down or refused. */
    private string $peer = 'up';

    /** @var list<array<string, mixed>> what this node sent to the other node on the message path */
    private array $wire = [];

    /** The other node: its row id, its server id and the secret key it signs with. */
    private array $oak = [];

    private WebPushService $sender;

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

        // What the second node answers to what this node sends it.
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_starts_with($url, 'https://oak.example.test'.self::WIRE)) {
                $this->wire[] = (array) json_decode($request->body(), true);

                return match ($this->peer) {
                    'down' => Http::response([], 500),
                    'refused' => Http::response(['state' => 'refused'], 403),
                    default => Http::response(['state' => 'stored'], 200),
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

        $this->sender = new class extends WebPushService
        {
            /** @var list<array{endpoint: string, payload: array}> */
            public array $sent = [];

            public function send(array $subscription, array $payload): string
            {
                $this->sent[] = ['endpoint' => (string) ($subscription['endpoint'] ?? ''), 'payload' => $payload];

                return 'accepted';
            }
        };
        $this->app->instance(WebPushService::class, $this->sender);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        parent::tearDown();
    }

    /** A person of this node with an address of their own first name in the place of this node. */
    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        $name = ucfirst(strtok($email, '@'));
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('addresses')->insert([
            'id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => $id, 'name' => $name, 'local' => strtolower($name), 'sub' => '',
            'box_slug' => null, 'chain' => self::TREE, 'zone' => self::TREE, 'zone_kind' => 'tree', 'created_by' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /** One device of the person that takes notices. Returns its address at the push service. */
    private function device(User $u): string
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => (string) Str::uuid(), 'user_id' => (string) $u->id, 'endpoint_hash' => hash('sha256', $endpoint),
            'subscription' => Crypt::encryptString((string) json_encode(['endpoint' => $endpoint, 'keys' => ['p256dh' => 'k', 'auth' => 'a']])),
            'session_hash' => hash('sha256', 'session'), 'invitations' => true, 'messages' => true, 'clocks' => false, 'remind_minutes' => 60,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $endpoint;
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

    /** Link, grant and the conversation with Kim. Returns the conversation as the page sees it. */
    private function talkToKim(User $by): array
    {
        $this->grantMessages($by, $this->linkToKim($by));

        return $this->actingAs($by)->postJson('/messages', ['address' => 'Kim@far.earth'])->assertCreated()->json('conversation');
    }

    private function write(User $from, string $conversation, string $body): TestResponse
    {
        return $this->actingAs($from)->postJson("/messages/$conversation/messages", ['body' => $body]);
    }

    /** A message from Kim on the second node to this person. Returns the wire id. */
    private function fromKim(string $to, string $body): string
    {
        $wire = (string) Str::uuid();
        $this->fromOak(self::WIRE, ['type' => 'message', 'wire_id' => $wire, 'from' => self::KIM, 'from_label' => 'Kim', 'to' => $to, 'body' => $body])
            ->assertOk()->assertJsonPath('state', 'stored');

        return $wire;
    }

    /** @return list<array<string, mixed>> what this node sent on the message path, of one type */
    private function sentOfType(string $type): array
    {
        return array_values(array_filter($this->wire, fn ($e) => ($e['type'] ?? '') === $type));
    }

    private function courier(): MessageCourier
    {
        return app(MessageCourier::class);
    }

    public function test_a_message_is_delivered_retried_after_the_peer_was_down_and_read_state_returns(): void
    {
        $bo = $this->person('bo@example.test');
        $phone = $this->device($bo);

        // An approved link alone is not enough: the writer has not shared their messages yet.
        $link = $this->linkToKim($bo);
        $this->actingAs($bo)->postJson('/messages', ['address' => 'Kim@far.earth'])->assertStatus(409)->assertJsonPath('state', 'no_link');
        $this->grantMessages($bo, $link);
        $view = $this->actingAs($bo)->postJson('/messages', ['address' => 'Kim@far.earth'])->assertCreated()->json('conversation');
        $id = $view['id'];
        // The page says how this conversation travels: the signed node link, stored on both nodes.
        $this->assertSame(['node_link', true, true, false], [$view['protection'], $view['other_box'], $view['reachable'], $view['encryption']['end_to_end']]);

        // Delivered at once while the other node answers. The envelope goes to Kim's address and says who wrote.
        $this->write($bo, $id, 'Hello Kim')->assertCreated()->assertJsonPath('message.delivery', 'sent');
        $first = $this->sentOfType('message')[0];
        $this->assertSame(['Hello Kim', self::KIM, 'bo@'.self::TREE.'.'.self::ROOT], [$first['body'], $first['to'], $first['from']]);

        // The other node is down: the message waits here with a time for the next try.
        $this->peer = 'down';
        $failed = $this->write($bo, $id, 'Are you there?')->assertCreated()->json('message');
        $this->assertSame('failed', $failed['delivery']);
        $row = DB::table('dm_messages')->where('id', $failed['id'])->first();
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->next_try_at);
        // Before that time the sweep sends nothing.
        $this->peer = 'up';
        $tries = count($this->sentOfType('message'));
        $this->assertSame(0, $this->courier()->sweep());
        $this->assertCount($tries, $this->sentOfType('message'));
        // The other node is back and the time has come: the sweep delivers it, with the same wire id.
        $this->travel(2)->minutes();
        $this->assertSame(1, $this->courier()->sweep());
        $this->assertSame('sent', DB::table('dm_messages')->where('id', $failed['id'])->value('delivery'));
        $resent = $this->sentOfType('message');
        $this->assertSame(['Are you there?', (string) $row->wire_id], [end($resent)['body'], end($resent)['wire_id']]);
        $this->assertNull(DB::table('dm_messages')->where('id', $failed['id'])->value('next_try_at'));

        // Kim read both. The read mark comes back from her node and both messages show as read.
        $this->fromOak(self::WIRE, ['type' => 'read', 'up_to_wire_id' => (string) $row->wire_id, 'from' => self::KIM, 'to' => 'bo@'.self::TREE])->assertOk();
        $thread = $this->actingAs($bo)->getJson("/messages/$id")->assertOk()->json('messages');
        $this->assertSame(['read', 'read'], array_column($thread, 'delivery'));
        // A read mark from an address that is not in the conversation changes nothing.
        $this->fromOak(self::WIRE, ['type' => 'read', 'up_to_wire_id' => (string) $row->wire_id, 'from' => 'zed@far.earth.worldofstatecraft.org'])->assertNotFound();

        // Kim answers. Her message is stored as a marked copy in the same conversation, and Bo gets a notice with no text in it.
        $answer = $this->fromKim('bo@'.self::TREE, 'See you at six');
        $this->assertSame(1, DB::table('dm_conversations')->count());
        $copy = DB::table('dm_messages')->where('wire_id', $answer)->first();
        $this->assertSame([null, 'received'], [$copy->sender_user_id, $copy->delivery]);
        $this->assertStringNotContainsString('See you at six', (string) $copy->body_sealed);
        $this->assertCount(1, $this->sender->sent);
        $this->assertSame($phone, $this->sender->sent[0]['endpoint']);
        $this->assertSame('/messages?open='.$id, $this->sender->sent[0]['payload']['url']);
        $this->assertStringNotContainsString('See you at six', (string) json_encode($this->sender->sent[0]['payload']));
        $this->assertStringNotContainsString('See you at six', (string) DB::table('web_push_deliveries')->value('context'));

        // Bo reads it. His read mark goes to Kim's node and names her message.
        $this->actingAs($bo)->postJson("/messages/$id/read", ['seq' => (int) $copy->seq])->assertOk();
        $read = $this->sentOfType('read');
        $this->assertCount(1, $read);
        $this->assertSame([$answer, self::KIM], [$read[0]['up_to_wire_id'], $read[0]['to']]);
    }

    public function test_block_refusal_report_and_a_withdrawn_grant_work_across_the_link(): void
    {
        $bo = $this->person('bo@example.test');
        $op = $this->person('op@example.test', true);
        $id = $this->talkToKim($bo)['id'];
        $mine = $this->write($bo, $id, 'Buy my coins')->assertCreated()->json('message');

        // Kim reports Bo's message on her node. The report reaches the people who run this node, with a copy.
        $wire = (string) DB::table('dm_messages')->where('id', $mine['id'])->value('wire_id');
        $report = (string) Str::uuid();
        $this->fromOak(self::WIRE, ['type' => 'report', 'report_id' => $report, 'wire_id' => $wire, 'reason' => 'Spam', 'from' => self::KIM, 'from_label' => 'Kim'])
            ->assertOk()->assertJsonPath('state', 'stored');
        $this->fromOak(self::WIRE, ['type' => 'report', 'report_id' => $report, 'wire_id' => $wire, 'reason' => 'Spam', 'from' => self::KIM])->assertJsonPath('state', 'duplicate');
        $row = DB::table('dm_reports')->where('id', $report)->first();
        $this->assertSame([null, $this->oak['server_id'], (string) $bo->id], [$row->reporter_user_id, (string) $row->from_server_id, (string) $row->reported_user_id]);
        $seen = app(DirectMessages::class)->reports($op);
        $this->assertSame(['Spam', 'Buy my coins'], [$seen[0]['reason'], $seen[0]['copy']]);
        // Nobody else reads the reports.
        $this->assertSame([], app(DirectMessages::class)->reports($bo));

        // Bo reports a message of Kim. The report also goes to her node, by the wire id of her message, with no text of it.
        $hers = $this->fromKim('bo@'.self::TREE, 'Send me your password');
        $hersId = (string) DB::table('dm_messages')->where('wire_id', $hers)->value('id');
        $this->actingAs($bo)->postJson("/messages/$id/report", ['reason' => 'Asks for a password', 'message_id' => $hersId])
            ->assertCreated()->assertJsonPath('told_other_box', true);
        $told = $this->sentOfType('report');
        $this->assertSame([$hers, 'Asks for a password', self::KIM], [$told[0]['wire_id'], $told[0]['reason'], $told[0]['to']]);
        $this->assertStringNotContainsString('password', (string) ($told[0]['body'] ?? ''));

        // Kim's node refuses Bo. The message is marked refused and is never sent again.
        $this->peer = 'refused';
        $this->write($bo, $id, 'Hello?')->assertCreated()->assertJsonPath('message.delivery', 'refused');
        $count = count($this->sentOfType('message'));
        $this->travel(10)->minutes();
        $this->courier()->sweep();
        $this->assertCount($count, $this->sentOfType('message'));

        // Bo blocks Kim. Nothing leaves, and nothing from her address comes in.
        $this->peer = 'up';
        $this->actingAs($bo)->postJson("/messages/$id/block")->assertOk();
        $this->write($bo, $id, 'One more')->assertForbidden();
        $this->fromOak(self::WIRE, ['type' => 'message', 'wire_id' => (string) Str::uuid(), 'from' => self::KIM, 'to' => 'bo@'.self::TREE, 'body' => 'Let me in'])
            ->assertForbidden()->assertJsonPath('state', 'refused');
        $this->assertCount($count, $this->sentOfType('message'));

        // Unblocked. The other node is down when Bo writes, and then Bo withdraws the grant.
        $this->actingAs($bo)->deleteJson('/messages/blocks/'.DB::table('dm_blocks')->value('id'))->assertOk();
        $this->peer = 'down';
        $waiting = $this->write($bo, $id, 'Still there?')->assertCreated()->json('message');
        $this->assertSame('failed', $waiting['delivery']);
        $grant = (string) DB::table('consent_grants')->where('what_id', 'messages')->value('id');
        $this->actingAs($bo)->postJson("/settings/sharing/$grant/withdraw")->assertOk();

        // The other node is back, but the ended grant refuses the next try. Nothing leaves.
        $this->peer = 'up';
        $count = count($this->sentOfType('message'));
        $this->travel(10)->minutes();
        $this->assertSame(0, $this->courier()->sweep());
        $this->assertCount($count, $this->sentOfType('message'));
        $this->assertSame('failed', DB::table('dm_messages')->where('id', $waiting['id'])->value('delivery'));
        $this->assertFalse($this->actingAs($bo)->getJson("/messages/$id")->json('conversation.reachable'));
        $this->write($bo, $id, 'Anyone?')->assertStatus(409);
    }

    public function test_the_notice_respects_quiet_hours_the_preview_setting_and_mute(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->device($bo);
        $id = (string) $this->actingAs($ann)->postJson('/messages', ['address' => 'bo@'.self::TREE])->assertCreated()->json('conversation.id');
        $choices = ['messages' => true, 'calls' => true, 'reminders' => true, 'quiet_on' => true, 'quiet_from' => '22:00', 'quiet_until' => '07:00'];
        $this->actingAs($bo)->putJson('/settings/notifications', $choices)->assertOk()->assertJsonPath('settings.previews', false);

        // At night quiet hours hold the notice. The writer never waits for it.
        $this->travelTo(Carbon::parse('2026-12-20 23:30:00', 'UTC'));
        $this->write($ann, $id, 'Secret plan for Friday')->assertCreated();
        $this->assertSame([], $this->sender->sent);
        $held = DB::table('web_push_deliveries')->first();
        $this->assertSame('2026-12-21 07:00', Carbon::parse($held->available_at)->utc()->format('Y-m-d H:i'));

        // In the morning it goes out. Previews are off, so it holds no text and no name.
        $this->travelTo(Carbon::parse('2026-12-21 07:05:00', 'UTC'));
        app(AppNotificationService::class)->deliverBatch($this->sender);
        $this->assertCount(1, $this->sender->sent);
        $payload = $this->sender->sent[0]['payload'];
        $this->assertSame('You have a new message.', $payload['body']);
        $this->assertStringNotContainsString('Secret', (string) json_encode($payload));
        $this->assertStringNotContainsString('Ann', (string) json_encode($payload));

        // Bo turns previews on and quiet hours off. The next notice shows who wrote and the text.
        $this->actingAs($bo)->putJson('/settings/notifications', ['quiet_on' => false, 'previews' => true] + $choices)->assertOk()->assertJsonPath('settings.previews', true);
        $this->write($ann, $id, 'Lunch at noon?')->assertCreated();
        $this->assertCount(2, $this->sender->sent);
        $this->assertSame(['Ann', 'Lunch at noon?'], [$this->sender->sent[1]['payload']['title'], $this->sender->sent[1]['payload']['body']]);
        // The writer gets no notice of their own message.
        $this->device($ann);
        $this->write($ann, $id, 'Or one?')->assertCreated();
        $this->assertCount(3, $this->sender->sent);

        // A muted conversation raises no notice.
        $this->actingAs($bo)->postJson("/messages/$id/mute", ['on' => true])->assertOk();
        $this->write($ann, $id, 'Hello?')->assertCreated();
        $this->assertCount(3, $this->sender->sent);

        // A message that was taken back before its held notice goes out is not shown.
        $this->actingAs($bo)->postJson("/messages/$id/mute", ['on' => false])->assertOk();
        $this->actingAs($bo)->putJson('/settings/notifications', $choices + ['previews' => true])->assertOk();
        $this->travelTo(Carbon::parse('2026-12-21 23:00:00', 'UTC'));
        $gone = $this->write($ann, $id, 'Oops, wrong person')->assertCreated()->json('message.id');
        $this->actingAs($ann)->deleteJson("/messages/$id/messages/$gone")->assertOk();
        $this->travelTo(Carbon::parse('2026-12-22 07:05:00', 'UTC'));
        app(AppNotificationService::class)->deliverBatch($this->sender);
        $this->assertCount(3, $this->sender->sent);
    }

    /** W-0548: a call in a conversation rings the phone of the other person, and opens the conversation with the call. */
    public function test_a_call_in_a_conversation_rings_the_other_person_and_not_the_caller(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->device($ann);
        $this->device($bo);
        $id = (string) $this->actingAs($ann)->postJson('/messages', ['address' => 'bo@'.self::TREE])->assertCreated()->json('conversation.id');
        // At night a call still rings: quiet hours hold messages, not calls.
        $choices = ['messages' => true, 'calls' => true, 'reminders' => true, 'quiet_on' => true, 'quiet_from' => '22:00', 'quiet_until' => '07:00'];
        $this->actingAs($bo)->putJson('/settings/notifications', $choices)->assertOk();
        $this->travelTo(Carbon::parse('2026-12-20 23:30:00', 'UTC'));

        $this->actingAs($ann)->postJson("/messages/$id/call")->assertOk()->assertJsonPath('room', 'dm-'.$id);
        $this->assertCount(1, $this->sender->sent, 'One phone rings: the one of the person who is called.');
        $ring = $this->sender->sent[0]['payload'];
        $this->assertSame(['Incoming call', 'Someone is calling you.', 'call', '/messages?open='.$id.'&call=1'], [$ring['title'], $ring['body'], $ring['kind'], $ring['url']]);
        $this->assertTrue($ring['urgent']);
        $this->assertSame(['Open the call', 'Not now'], [$ring['answer'], $ring['dismiss']]);
        $this->assertStringNotContainsString('Ann', (string) json_encode($ring), 'Previews are off, so the notice names nobody.');

        // A second press in the same minute does not ring again. The person who answers rings nobody.
        $this->actingAs($ann)->postJson("/messages/$id/call")->assertOk();
        $this->actingAs($bo)->postJson("/messages/$id/call/token");
        $this->assertCount(1, $this->sender->sent);

        // With previews on the notice says who calls.
        $this->travelTo(Carbon::parse('2026-12-20 23:32:00', 'UTC'));
        $this->actingAs($bo)->putJson('/settings/notifications', ['previews' => true] + $choices)->assertOk();
        $this->actingAs($ann)->postJson("/messages/$id/call")->assertOk();
        $this->assertSame('Ann is calling you.', $this->sender->sent[1]['payload']['body']);

        // A person who switched calls off, or who muted the conversation, is not rung.
        $this->travelTo(Carbon::parse('2026-12-20 23:34:00', 'UTC'));
        $this->actingAs($bo)->putJson('/settings/notifications', ['calls' => false] + $choices)->assertOk();
        $this->actingAs($ann)->postJson("/messages/$id/call")->assertOk();
        $this->travelTo(Carbon::parse('2026-12-20 23:36:00', 'UTC'));
        $this->actingAs($bo)->putJson('/settings/notifications', $choices)->assertOk();
        $this->actingAs($bo)->postJson("/messages/$id/mute", ['on' => true])->assertOk();
        $this->actingAs($ann)->postJson("/messages/$id/call")->assertOk();
        $this->assertCount(2, $this->sender->sent);
    }
}
