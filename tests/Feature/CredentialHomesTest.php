<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\Homes\HeldCredentials;
use App\Services\Credentials\Homes\HomeWire;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Integrations\Integrations;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane credential-homes (W-0681) - the owner's credential key synced to the nodes the owner chooses.
 *
 * Two sides, both run by the same code:
 *   the origin   this node keeps the credentials; the owner makes node B a home; B is a simulated
 *                node with a real key pair, reached through a faked HTTP client.
 *   the holder   this node is chosen as a home; node A is a simulated origin with a real key pair
 *                that signs its messages through the real signing string.
 * Node C is a linked node that the owner did not choose.
 *
 * Runs on the sqlite fixture connection. One database plays the side under test. Nothing leaves
 * the machine: every outgoing call is a faked client.
 */
class CredentialHomesTest extends TestCase
{
    private const WIRE = '/api/federation/credential-home';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** How the simulated nodes answer: 'ok', or 'down' for a node that cannot be reached. */
    private string $mode = 'ok';

    /** The answer the simulated origin gives to a pull. */
    private ?array $pullAnswer = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another node.');
        }
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->uuid('home_server_id')->nullable();
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('federation_peers');
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['credential_home_messages', 'credential_home_uses', 'credential_home_copies', 'credential_home_keys', 'credential_authorities',
            'credential_home_sent', 'credential_homes', 'peer_refusals', 'sign_in_tries', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_200000_create_user_sessions_table', '2026_12_12_230000_credential_types', '2026_12_17_170000_create_join_requests_and_peer_links',
            '2026_12_26_120000_peer_contact_times', '2027_01_05_100000_create_sign_in_tries', '2027_01_05_130000_create_peer_refusals',
            '2027_01_07_110000_create_credential_homes',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // A bad signature from a known node is also written to the audit chain. The chain is not under test here.
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });

        // The simulated nodes. A home takes a store and a removal. The origin answers a pull and takes use lines.
        // The outside service's token address answers a renewal.
        Http::fake(function (OutgoingRequest $r) {
            if ($this->mode === 'down') {
                throw new ConnectionException('The node cannot be reached.');
            }
            if (str_ends_with($r->url(), '/oauth/token')) {
                return Http::response(['access_token' => 'tok-'.'renewed', 'refresh_token' => 'ref-'.'two', 'expires_in' => 3600], 200);
            }
            $body = json_decode($r->body(), true) ?: [];

            return match ($body['type'] ?? null) {
                'store' => Http::response(['state' => 'stored', 'count' => count($body['entries'] ?? [])], 200),
                'remove' => Http::response(['state' => 'removed', 'keys' => 1, 'copies' => 1], 200),
                'pull' => Http::response($this->pullAnswer ?? ['state' => 'not_found'], $this->pullAnswer ? 200 : 404),
                'use' => Http::response(['state' => 'recorded', 'count' => count($body['uses'] ?? [])], 200),
                default => Http::response(['state' => 'invalid'], 422),
            };
        });
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email, ?string $id = null): User
    {
        $id ??= (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another node with a real key pair. With a status it is a known node here. */
    private function node(string $name, ?string $status = 'trust_established'): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        if ($status !== null) {
            DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
                'public_key' => $node['public'], 'status' => $status, 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $node;
    }

    /** An approved person link between the owner here and the same account on the other node. Returns the row. */
    private function personLink(User $owner, array $node, string $direction = 'outgoing', ?string $wire = null): object
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => $wire ?? (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => $direction, 'kind' => 'person',
            'target_id' => $direction === 'incoming' ? $owner->id : null, 'target_label' => $owner->name,
            'requester_user_id' => $direction === 'outgoing' ? $owner->id : null, 'requester_name' => $owner->name,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode(['messages']),
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('peer_links')->where('id', $id)->first();
    }

    /** The signed headers and body of one message from a node, so a test can send the same bytes twice. */
    private function signed(array $node, array $body, ?string $secret = null): array
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::WIRE, $at, $raw), $secret ?? $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return [$raw, [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ]];
    }

    private function send(array $signed): TestResponse
    {
        [$raw, $server] = $signed;

        return $this->call('POST', self::WIRE, server: $server, content: $raw);
    }

    private function fromNode(array $node, array $body): TestResponse
    {
        return $this->send($this->signed($node, ['msg_id' => (string) Str::uuid()] + $body));
    }

    /** The box key pair of a node, from its signing secret, as libsodium seals to it. */
    private function boxPair(string $ed25519Secret): string
    {
        $x = sodium_crypto_sign_ed25519_sk_to_curve25519($ed25519Secret);

        return sodium_crypto_box_keypair_from_secretkey_and_publickey($x, sodium_crypto_box_publickey_from_secretkey($x));
    }

    /** Opens a sealed owner key with one node's key pair. Null when it does not open. */
    private function openFor(array $node, string $sealed): ?array
    {
        $plain = sodium_crypto_box_seal_open(sodium_base642bin($sealed, SODIUM_BASE64_VARIANT_ORIGINAL), $this->boxPair($node['secret']));

        return $plain === false ? null : json_decode($plain, true);
    }

    /** @return list<array<string, mixed>> the bodies of the messages sent to one node */
    private function sentTo(array $node): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (OutgoingRequest $r) => $r->url() === $node['url'].self::WIRE)
            ->map(fn (OutgoingRequest $r) => json_decode($r->body(), true) ?: [])->values()->all();
    }

    /** A value that looks like a key, made of pieces. */
    private static function secretValue(string $tag): string
    {
        return implode('-', ['test', 'key', $tag, str_repeat('x', 12)]);
    }

    /** The owner on this node, with one stored key and one connection that uses it. */
    private function ownerWithConnection(): array
    {
        $owner = $this->person('ann@example.test');
        $value = self::secretValue('n8n');
        $secretId = PersonalSecrets::keep($owner->id, 'n8n key', 'n8n', $value);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $owner->id, 'provider' => 'n8n',
            'config' => json_encode(['base_url' => 'http://192.0.2.10:5678']), 'secret_id' => $secretId, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return [$owner, $secretId, $value];
    }

    private function addHome(User $owner, object $link, string $password = 'pw', array $extra = []): TestResponse
    {
        return $this->actingAs($owner)->postJson('/connections/homes', ['link_id' => $link->id, 'selection' => 'all', 'password' => $password] + $extra);
    }

    /** A payload as an origin node builds it for this node: the owner key sealed to this node, and the sealed entries. */
    private function storeFromOrigin(User $owner, object $link, string $ownerKey, string $wire, array $entries, array $connections): array
    {
        return [
            'type' => 'store', 'wire_id' => $wire, 'link' => $link->wire_id, 'owner' => $owner->id,
            'sealed_key' => HomeWire::sealOwnerKey(app(InstanceIdentityService::class)->publicKey(), $ownerKey, $owner->id, $wire),
            'complete' => true, 'entries' => $entries, 'connections' => $connections,
        ];
    }

    private function entry(string $ownerKey, string $id, string $name, string $provider, string $kind, string $plain, int $version, array $grants = [], ?string $expires = null): array
    {
        $sealed = CredentialVault::sealWithOwnerKey($ownerKey, $id, $plain);
        $row = (object) ['id' => $id, 'name' => $name, 'provider' => $provider, 'kind' => $kind, 'credential_type' => null, 'hint' => null,
            'ciphertext' => $sealed['ciphertext'], 'wrapped_key' => $sealed['wrapped_key'], 'expires_at' => $expires];

        return HomeWire::entry($row, $grants, null, $version);
    }

    // ── The origin: choosing a home ──────────────────────────────────────────────────────────

    public function test_a_chosen_home_gets_a_key_only_it_can_open_and_a_node_not_chosen_gets_nothing(): void
    {
        [$owner, $secretId, $value] = $this->ownerWithConnection();
        $b = $this->node('Birch node');
        $c = $this->node('Cedar node');
        $linkB = $this->personLink($owner, $b);
        $this->personLink($owner, $c);

        // Both linked nodes can be chosen. Nothing is sent before the owner confirms.
        $this->actingAs($owner)->getJson('/connections/homes/data')->assertOk()->assertJsonCount(2, 'state.choices');
        $this->addHome($owner, $linkB, 'wrong')->assertStatus(422);
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('credential_homes')->count());

        $this->addHome($owner, $linkB)->assertOk()
            ->assertJsonPath('state.homes.0.node', 'Birch node')->assertJsonPath('state.homes.0.status', 'active')
            ->assertJsonPath('state.homes.0.held', 1)->assertJsonCount(1, 'state.choices');

        // One signed message went to B. The secret is not in it in the clear.
        $toB = $this->sentTo($b);
        $this->assertCount(1, $toB);
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === $b['url'].self::WIRE && $r->hasHeader('X-Federation-Signature'));
        $this->assertStringNotContainsString($value, (string) json_encode($toB));
        $msg = $toB[0];
        $this->assertSame('store', $msg['type']);
        $this->assertSame($owner->id, $msg['owner']);
        $this->assertSame($linkB->wire_id, $msg['link']);
        $this->assertSame([strtolower($secretId)], array_column($msg['entries'], 'id'));
        $this->assertSame('n8n', $msg['connections'][0]['provider']);

        // B's key opens the owner key, and the owner key opens the credential. C's key opens nothing.
        $opened = $this->openFor($b, $msg['sealed_key']);
        $this->assertNotNull($opened);
        $this->assertSame($owner->id, $opened['owner']);
        $ownerKey = base64_decode($opened['key'], true);
        $this->assertSame($value, CredentialVault::openWithOwnerKey((object) $msg['entries'][0], $ownerKey));
        $this->assertNull($this->openFor($c, $msg['sealed_key']));

        // C was not chosen: no message went there and no home names it.
        $this->assertSame([], $this->sentTo($c));
        $this->assertSame(0, DB::table('credential_homes')->where('peer_server_id', $c['server_id'])->count());
        $this->assertSame(0, DB::table('credential_home_keys')->count(), 'The origin keeps no copy row for anyone.');

        // The same node twice is refused.
        $this->addHome($owner, $linkB)->assertStatus(422);
    }

    public function test_removing_a_home_shows_the_answer_and_an_unreachable_or_unlinked_node_gives_the_warning(): void
    {
        [$owner] = $this->ownerWithConnection();
        $b = $this->node('Birch node');
        $c = $this->node('Cedar node');
        $linkB = $this->personLink($owner, $b);
        $linkC = $this->personLink($owner, $c);
        $this->addHome($owner, $linkB)->assertOk();
        $home = (string) DB::table('credential_homes')->where('peer_server_id', $b['server_id'])->value('id');

        // B answers that it deleted the key and the copies.
        $this->actingAs($owner)->deleteJson("/connections/homes/$home")->assertOk()
            ->assertJsonPath('result', 'confirmed')->assertJsonPath('state.homes.0.status', 'removed')->assertJsonPath('state.homes.0.may_remain', false);
        $this->assertSame('remove', $this->sentTo($b)[1]['type']);

        // B is chosen again, then cannot be reached when it is removed.
        $this->addHome($owner, $linkB)->assertOk();
        $again = (string) DB::table('credential_homes')->where('peer_server_id', $b['server_id'])->where('status', 'active')->value('id');
        $this->mode = 'down';
        $this->actingAs($owner)->deleteJson("/connections/homes/$again")->assertOk()->assertJsonPath('result', 'unconfirmed');
        $row = DB::table('credential_homes')->where('id', $again)->first();
        $this->assertSame('removing', $row->status);
        $this->assertSame('remove', $row->owed, 'The removal is sent again later.');
        $shown = collect($this->actingAs($owner)->getJson('/connections/homes/data')->json('state.homes'))->firstWhere('id', $again);
        $this->assertTrue($shown['may_remain']);

        // C becomes a home, then this node stops trusting C: C is removed as a home at once, with the warning.
        $this->mode = 'ok';
        $this->addHome($owner, $linkC)->assertOk();
        DB::table('federation_peers')->where('server_id', $c['server_id'])->update(['status' => 'departed']);
        $sentBefore = count($this->sentTo($c));
        $shownC = collect($this->actingAs($owner)->getJson('/connections/homes/data')->json('state.homes'))->firstWhere('server_id', $c['server_id']);
        $this->assertSame('removed', $shownC['status']);
        $this->assertSame('unlinked', $shownC['removal']);
        $this->assertTrue($shownC['may_remain']);
        $this->assertSame($sentBefore, count($this->sentTo($c)), 'A node that is not trusted is not called.');
    }

    public function test_a_renewed_token_on_the_renewing_node_reaches_the_home(): void
    {
        $owner = $this->person('ann@example.test');
        $b = $this->node('Birch node');
        $linkB = $this->personLink($owner, $b);
        $appSecret = PersonalSecrets::keep($owner->id, 'mastodon app', 'mastodon', self::secretValue('app'));
        $tokenId = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', $owner->id, $tokenId, (string) json_encode(['access_token' => 'tok-'.'old', 'refresh_token' => 'ref-'.'one', 'expires_at' => time() - 60]))
            + ['id' => $tokenId, 'user_id' => $owner->id, 'name' => 'oauth:mastodon', 'provider' => 'mastodon', 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $owner->id,
                'expires_at' => now()->subMinute(), 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $owner->id, 'provider' => 'mastodon', 'secret_id' => $appSecret, 'enabled' => true,
            'config' => json_encode(['base_url' => 'https://203.0.113.9', 'client_id' => 'client-one', '_token_id' => $tokenId]), 'created_at' => now(), 'updated_at' => now()]);
        $this->addHome($owner, $linkB)->assertOk()->assertJsonPath('state.homes.0.held', 2);

        // This node renews the token. The new sealed value goes to B at once.
        $this->assertNotNull(app(Integrations::class)->client($owner->id, 'mastodon'));
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === 'https://203.0.113.9/oauth/token');
        $toB = $this->sentTo($b);
        $this->assertCount(2, $toB);
        $first = collect($toB[0]['entries'])->firstWhere('id', $tokenId);
        $second = collect($toB[1]['entries'])->firstWhere('id', $tokenId);
        $this->assertGreaterThan($first['version'], $second['version']);
        $ownerKey = base64_decode($this->openFor($b, $toB[1]['sealed_key'])['key'], true);
        $tokens = json_decode((string) CredentialVault::openWithOwnerKey((object) $second, $ownerKey), true);
        $this->assertSame('tok-'.'renewed', $tokens['access_token']);
    }

    // ── The holder: this node is the chosen home ─────────────────────────────────────────────

    public function test_the_chosen_node_keeps_the_copy_the_connection_works_there_and_removal_stops_it(): void
    {
        $owner = $this->person('ann@example.test');
        $friend = $this->person('bo@example.test');
        $a = $this->node('Aspen node');
        $c = $this->node('Cedar node');
        $link = $this->personLink($owner, $a, 'incoming');
        $ownerKey = random_bytes(32);
        $wire = (string) Str::uuid();
        $credentialId = (string) Str::uuid();
        $value = self::secretValue('held');
        $grant = (object) ['grantee_type' => 'user', 'grantee_id' => $friend->id, 'uses' => json_encode(['connect']), 'expires_at' => null, 'revoked_at' => null];
        $store = $this->storeFromOrigin($owner, $link, $ownerKey, $wire,
            [$this->entry($ownerKey, $credentialId, 'n8n key', 'n8n', 'api_key', $value, 1000, [$grant])],
            [['provider' => 'n8n', 'secret_id' => $credentialId, 'config' => ['base_url' => 'http://192.0.2.10:5678']]]);

        // No signature, a wrong signature and a node that is not linked are refused before anything is read.
        $this->call('POST', self::WIRE, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($store))->assertUnauthorized();
        $this->send($this->signed($a, ['msg_id' => (string) Str::uuid()] + $store, $c['secret']))->assertUnauthorized();
        $this->fromNode($this->node('Stranger node', null), $store)->assertUnauthorized();
        $this->assertSame(0, DB::table('credential_home_keys')->count());

        $first = $this->signed($a, ['msg_id' => (string) Str::uuid()] + $store);
        $this->send($first)->assertOk()->assertJsonPath('state', 'stored')->assertJsonPath('count', 1);
        $this->assertSame(1, DB::table('credential_home_keys')->count());
        $this->assertSame(1, DB::table('credential_home_copies')->count());
        $this->assertStringNotContainsString(base64_encode($ownerKey), (string) DB::table('credential_home_keys')->value('sealed_key'), 'The owner key is kept sealed.');

        // The owner signs in here: the same connection works with no secret entered again.
        $this->actingAs($owner);
        $this->assertSame($value, app(Integrations::class)->load($owner->id, 'n8n', 'connect')['secret']);
        $this->assertSame(1, DB::table('credential_uses')->where('credential_id', $credentialId)->where('outcome', 'ok')->count());
        $this->assertSame(1, DB::table('credential_home_uses')->count());
        // The grant came with the credential: the friend may connect, not more. A stranger may not.
        $row = app(HeldCredentials::class)->row($credentialId);
        $access = app(CredentialAccess::class);
        $this->assertTrue($access->mayUse($friend->id, $row, 'connect'));
        $this->assertFalse($access->mayUse($friend->id, $row, 'routines'));
        $this->assertNull($access->open((string) Str::uuid(), $row, 'connect'));

        // The same signed message again changes nothing, and the replay is recorded.
        $this->send($first)->assertOk()->assertJsonPath('state', 'already');
        $this->assertSame(1, DB::table('credential_home_copies')->count());
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'replayed')->where('server_id', $a['server_id'])->count());

        // An ended link refuses a new message.
        DB::table('peer_links')->where('id', $link->id)->update(['status' => 'ended']);
        $this->fromNode($a, $store)->assertForbidden()->assertJsonPath('state', 'no_link');
        DB::table('peer_links')->where('id', $link->id)->update(['status' => 'active']);

        // The use lines reach the origin: the owner's use and the refused try.
        $this->assertSame(2, app(HeldCredentials::class)->reportUses());
        $use = collect($this->sentTo($a))->firstWhere('type', 'use');
        $this->assertSame($credentialId, $use['uses'][0]['credential_id']);
        $this->assertSame(0, DB::table('credential_home_uses')->count());

        // The origin removes this home: the key, the copy and the connection made here go, and the connection stops.
        $this->fromNode($a, ['type' => 'remove', 'wire_id' => $wire])->assertOk()
            ->assertJsonPath('state', 'removed')->assertJsonPath('keys', 1)->assertJsonPath('copies', 1);
        $this->assertSame(0, DB::table('credential_home_keys')->count());
        $this->assertSame(0, DB::table('credential_home_copies')->count());
        $this->assertSame(0, DB::table('user_integrations')->where('user_id', $owner->id)->count());
        $this->assertNull(app(Integrations::class)->load($owner->id, 'n8n', 'connect'));
        // An old store for the removed home never makes the copy again.
        $this->fromNode($a, $store)->assertStatus(409)->assertJsonPath('state', 'removed');
        $this->assertSame(0, DB::table('credential_home_copies')->count());
    }

    public function test_a_store_for_another_account_or_sealed_for_another_node_is_refused(): void
    {
        $owner = $this->person('ann@example.test');
        $other = $this->person('bo@example.test');
        $a = $this->node('Aspen node');
        $c = $this->node('Cedar node');
        $link = $this->personLink($owner, $a, 'incoming');
        $ownerKey = random_bytes(32);
        $wire = (string) Str::uuid();
        $entries = [$this->entry($ownerKey, (string) Str::uuid(), 'n8n key', 'n8n', 'api_key', self::secretValue('x'), 1)];

        // The link names Ann here. A store for Bo under it is refused.
        $forBo = $this->storeFromOrigin($other, $link, $ownerKey, $wire, $entries, []);
        $this->fromNode($a, $forBo)->assertForbidden()->assertJsonPath('state', 'not_owner');
        // A key sealed for node C does not open here.
        $wrongSeal = ['sealed_key' => HomeWire::sealOwnerKey($c['public'], $ownerKey, $owner->id, $wire)] + $this->storeFromOrigin($owner, $link, $ownerKey, $wire, $entries, []);
        $this->fromNode($a, $wrongSeal)->assertStatus(422)->assertJsonPath('state', 'invalid');
        $this->assertSame(0, DB::table('credential_home_keys')->count());
        $this->assertGreaterThan(0, DB::table('peer_refusals')->where('reason', 'refused_entry')->count());
    }

    public function test_a_home_that_does_not_renew_asks_the_origin_for_the_renewed_token(): void
    {
        $owner = $this->person('ann@example.test');
        $a = $this->node('Aspen node');
        $link = $this->personLink($owner, $a, 'incoming');
        $ownerKey = random_bytes(32);
        $wire = (string) Str::uuid();
        $appId = (string) Str::uuid();
        $tokenId = (string) Str::uuid();
        $old = (string) json_encode(['access_token' => 'tok-'.'old', 'refresh_token' => 'ref-'.'one', 'expires_at' => time() - 60]);
        $store = $this->storeFromOrigin($owner, $link, $ownerKey, $wire, [
            $this->entry($ownerKey, $appId, 'mastodon app', 'mastodon', 'api_key', self::secretValue('app'), 10),
            $this->entry($ownerKey, $tokenId, 'oauth:mastodon', 'mastodon', 'oauth', $old, 10, [], now()->subMinute()->toIso8601String()),
        ], [['provider' => 'mastodon', 'secret_id' => $appId, 'config' => ['base_url' => 'https://203.0.113.9', 'client_id' => 'client-one', '_token_id' => $tokenId]]]);
        $this->fromNode($a, $store)->assertOk()->assertJsonPath('count', 2);

        // The origin renews. This node asks it and keeps the newer sealed value.
        $fresh = (string) json_encode(['access_token' => 'tok-'.'fresh', 'refresh_token' => 'ref-'.'one', 'expires_at' => time() + 3600]);
        $this->pullAnswer = ['state' => 'current', 'entry' => $this->entry($ownerKey, $tokenId, 'oauth:mastodon', 'mastodon', 'oauth', $fresh, 20, [], now()->addHour()->toIso8601String())];
        $this->assertNotNull(app(Integrations::class)->client($owner->id, 'mastodon'));
        $pull = collect($this->sentTo($a))->firstWhere('type', 'pull');
        $this->assertSame($tokenId, $pull['credential_id']);
        Http::assertNotSent(fn (OutgoingRequest $r) => str_ends_with($r->url(), '/oauth/token'));
        $this->assertSame(20, (int) DB::table('credential_home_copies')->where('credential_id', $tokenId)->value('version'));
    }

    // ── The origin: messages from a home ─────────────────────────────────────────────────────

    public function test_the_origin_answers_a_pull_records_uses_and_refuses_an_ended_home(): void
    {
        [$owner, $secretId] = $this->ownerWithConnection();
        $b = $this->node('Birch node');
        $c = $this->node('Cedar node');
        $this->addHome($owner, $this->personLink($owner, $b))->assertOk();
        $wire = (string) DB::table('credential_homes')->where('peer_server_id', $b['server_id'])->value('wire_id');

        $this->fromNode($b, ['type' => 'pull', 'wire_id' => $wire, 'credential_id' => $secretId])->assertOk()
            ->assertJsonPath('state', 'current')->assertJsonPath('entry.id', strtolower($secretId));
        // C holds no home of this owner: it gets nothing.
        $this->fromNode($c, ['type' => 'pull', 'wire_id' => $wire, 'credential_id' => $secretId])->assertForbidden();

        $this->fromNode($b, ['type' => 'use', 'wire_id' => $wire, 'uses' => [
            ['credential_id' => $secretId, 'actor' => $owner->id, 'use' => 'connect', 'outcome' => 'ok', 'at' => now()->toIso8601String()],
            ['credential_id' => (string) Str::uuid(), 'actor' => $owner->id, 'use' => 'connect', 'outcome' => 'ok'],
        ]])->assertOk()->assertJsonPath('count', 1);
        $this->assertSame('On Birch node', DB::table('credential_uses')->where('credential_id', $secretId)->value('detail'));

        // The owner removed the home: a pull is refused.
        $home = (string) DB::table('credential_homes')->where('wire_id', $wire)->value('id');
        $this->actingAs($owner)->deleteJson("/connections/homes/$home")->assertOk();
        $this->fromNode($b, ['type' => 'pull', 'wire_id' => $wire, 'credential_id' => $secretId])->assertForbidden();
    }
}
