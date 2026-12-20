<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Messages\PeerLinkTransport;
use App\Services\Node\AddressNotice;
use App\Services\Node\FirstRunLinks;
use App\Services\Node\ReachDocument;
use App\Services\Node\SelfAddress;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0612 and W-0613 (lane first-run-links).
 * The first run names the node for other nodes and turns links on. The reach document then answers
 * with that name. The outside address saved on the reach page is the address the reach document
 * gives and the address this node tells its peers. A linked node that posts a new signed reach
 * document moves its stored address, and the next delivery to it goes to the new address.
 * Runs on the sqlite fixture connection. The second node is a key pair and a faked HTTP client.
 */
class FirstRunLinksTest extends TestCase
{
    private const NOTICE = '/api/federation/reach-notice';

    protected function setUp(): void
    {
        parent::setUp();
        // The second account plane of a full node is not part of this fixture.
        Schema::dropIfExists('operator_accounts');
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
            $t->string('locale')->default('en');
            $t->timestampTz('terms_accepted_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The one settings row of the node: the setup columns, the node key and the links switch.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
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
            $t->uuid('server_id')->nullable();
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
        foreach ([
            '2026_12_17_100000_instance_settings_first_run',
            '2026_12_17_150000_instance_settings_tree_name',
            '2026_11_02_120000_create_personal_workspace_tables',
            '2026_12_12_140000_owned_credentials',
            '2026_12_17_140000_create_node_public_access',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Cache::flush();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function settings(): object
    {
        return DB::table('instance_settings')->first();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A node that finished setup, with links on and a link name. */
    private function setUpNode(): User
    {
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Smith home', 'setup_mode' => 'personal',
            'setup_completed_at' => now(), 'federation_enabled' => true, 'tree_name' => 'smith-home',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        config(['cga.federation_self_url' => 'https://old-home.example.test']);

        return $this->person('op@example.test', true);
    }

    /** A second node that this node trusts: its row here, and the keys it signs with. */
    private function otherNode(string $url): array
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
        }
        $pair = sodium_crypto_sign_keypair();
        $node = [
            'server_id' => (string) Str::uuid(),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'secret' => sodium_crypto_sign_secretkey($pair),
        ];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => 'Lake node', 'url' => $url,
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The signed reach document the other node serves. `$secret` signs it; the node's own key by default. */
    private function reachEnvelope(array $node, array $addresses, ?string $secret = null): array
    {
        $payload = json_encode([
            'protocol' => ReachDocument::PROTOCOL,
            'version' => ReachDocument::VERSION,
            'server_id' => $node['server_id'],
            'public_key' => $node['public'],
            'name' => 'lake',
            'addresses' => $addresses,
            'datastores' => [],
            'peers' => [],
            'issued_at' => now()->timestamp,
            'expires_at' => now()->timestamp + 3600,
        ], JSON_UNESCAPED_SLASHES);
        $signature = sodium_bin2base64(sodium_crypto_sign_detached($payload, $secret ?? $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return ['protocol' => ReachDocument::PROTOCOL, 'version' => ReachDocument::VERSION, 'server_id' => $node['server_id'], 'payload' => $payload, 'signature' => $signature];
    }

    /** The other node posts one signed request to this node. */
    private function fromNode(array $node, array $body): TestResponse
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::NOTICE, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', self::NOTICE, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    private function peerUrl(string $serverId): string
    {
        return (string) DB::table('federation_peers')->where('server_id', $serverId)->value('url');
    }

    public function test_a_default_link_name_is_made_from_the_host_name(): void
    {
        $this->assertSame('lake-house', FirstRunLinks::defaultName('Lake-House.example.test'));
        $this->assertSame('home', FirstRunLinks::label('home.example.org'));
        $this->assertSame('smith-home', FirstRunLinks::label('Smith Home'));
        // A local address, a bare number and a container id are not names a person chose.
        foreach (['localhost', '192.168.1.5', '[::1]', '3f2a9c1b7d8e', '2026', '', '***'] as $skip) {
            $this->assertNull(FirstRunLinks::label($skip), "[$skip] must give no name.");
        }
    }

    public function test_the_first_run_names_the_node_and_turns_links_on(): void
    {
        $host = 'http://smith-home.example.test';
        $this->postJson($host.'/api/setup/step/S1.1', ['locale' => 'en'])->assertOk();
        $this->postJson($host.'/api/setup/step/S1.2', ['node_kind' => 'full'])->assertOk();

        // The account page offers a name made from the host name the browser used.
        $this->get($host.'/setup/personal/account')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Setup/PersonalFirstRun')
            ->where('links.available', true)
            ->where('links.name', 'smith-home')
            ->where('links.saved', false)
            ->where('links.on', false));

        $form = ['name' => 'Olive Owner', 'email' => 'owner@example.test', 'password' => 'a-long-test-phrase',
            'password_confirmation' => 'a-long-test-phrase', 'timezone' => 'UTC', 'node_name' => 'Smith home'];
        // A name with spaces or signs is refused in plain words. Nothing is saved, and no account is made.
        $this->postJson($host.'/api/setup/step/S1.3', $form + ['link_name' => 'bad name!'])
            ->assertStatus(422)->assertJsonValidationErrors(['link_name']);
        $this->assertNull($this->settings()->tree_name);
        $this->assertSame(0, DB::table('users')->count());

        // An empty field takes the default. The node key is made and links turn on at this page.
        $this->postJson($host.'/api/setup/step/S1.3', $form)->assertOk();
        $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->actingAs($owner);
        $row = $this->settings();
        $this->assertSame('smith-home', $row->tree_name);
        $this->assertTrue((bool) $row->federation_enabled);
        $this->assertNotNull($row->server_id);
        $this->assertNotNull($row->public_key);
        // A typed name is kept in its stored form.
        $this->postJson($host.'/api/setup/step/S1.3', ['node_name' => 'Smith home', 'link_name' => 'Olive-Home'])->assertOk();
        $this->assertSame('olive-home', $this->settings()->tree_name);

        $this->postJson($host.'/api/setup/step/S1.4')->assertOk()->assertJsonPath('next', '/workspace');
        $row = $this->settings();
        $this->assertNotNull($row->setup_completed_at);
        $this->assertTrue((bool) $row->federation_enabled);

        // After the first run, the reach document answers with that name, signed by the node key.
        $envelope = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $this->assertTrue(InstanceIdentityService::verify((string) $row->public_key, $envelope['payload'], $envelope['signature']));
        $document = json_decode($envelope['payload'], true);
        $this->assertSame('olive-home', $document['name']);
        $this->assertSame((string) $row->server_id, $document['server_id']);
    }

    /**
     * W-0612 with the new first start (/first-start): the "Who" screen makes the owner and names the
     * box, and also names the node for other nodes and turns links on. After the run the reach
     * document answers with that name.
     */
    public function test_the_new_first_start_names_the_node_and_turns_links_on(): void
    {
        $host = 'http://lake-house.example.test';
        $this->assertNull(DB::table('instance_settings')->value('tree_name'));

        $this->postJson($host.'/first-start/who', ['name' => 'Olive Owner', 'box_name' => 'Lake house', 'sign_in' => 'password',
            'email' => 'owner@example.test', 'password' => 'a-long-test-phrase', 'password_confirmation' => 'a-long-test-phrase', 'timezone' => 'UTC'])
            ->assertOk()->assertJsonPath('box_name', 'Lake house');
        $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();

        // It has a name, the node key exists and links are on.
        $row = $this->settings();
        $this->assertSame('Lake house', $row->instance_name);
        $this->assertSame('lake-house', $row->tree_name);
        $this->assertTrue((bool) $row->federation_enabled);
        $this->assertNotNull($row->server_id);
        $this->assertNotNull($row->public_key);

        // The reach document answers with that name, signed by the node key.
        $envelope = $this->actingAs($owner)->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $this->assertTrue(InstanceIdentityService::verify((string) $row->public_key, $envelope['payload'], $envelope['signature']));
        $this->assertSame('lake-house', json_decode($envelope['payload'], true)['name']);
    }

    public function test_the_saved_outside_address_is_the_address_the_node_gives_and_tells_its_peers(): void
    {
        $op = $this->setUpNode();
        $lake = $this->otherNode('https://lake.example.test');
        Http::fake(fn () => Http::response(['state' => 'kept'], 200));

        // Before an address is saved, the node gives the address in its settings file.
        $this->assertSame('https://old-home.example.test', SelfAddress::url());
        $before = json_decode($this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json('payload'), true);
        $this->assertSame('https://old-home.example.test', $before['addresses'][0]['url']);

        // Only the node operator saves an address. A refused save tells nobody.
        $this->actingAs($this->person('ann@example.test'))->postJson('/node/reach', ['method' => 'address', 'host' => 'new-home.example.test'])->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs($op)->postJson('/node/reach', ['method' => 'address', 'host' => 'https://New-Home.example.test/'])
            ->assertOk()->assertJsonPath('stated_address', 'https://new-home.example.test');
        $this->assertSame('https://new-home.example.test', SelfAddress::url());

        // The reach document gives the saved address first.
        $envelope = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $document = json_decode($envelope['payload'], true);
        $this->assertSame([['transport' => 'https', 'url' => 'https://new-home.example.test']], $document['addresses']);

        // The linked node was told, at the address this node holds for it, with the signed document.
        $publicKey = (string) $this->settings()->public_key;
        Http::assertSent(function (OutgoingRequest $r) use ($publicKey) {
            if ($r->url() !== 'https://lake.example.test'.self::NOTICE || ! $r->hasHeader('X-Federation-Signature')) {
                return false;
            }
            $sent = json_decode($r->body(), true);
            $doc = json_decode((string) ($sent['payload'] ?? ''), true);

            return InstanceIdentityService::verify($publicKey, (string) $sent['payload'], (string) $sent['signature'])
                && ($doc['addresses'][0]['url'] ?? null) === 'https://new-home.example.test';
        });

        // Saving the same address again tells nobody again.
        $sent = count(Http::recorded());
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'address', 'host' => 'new-home.example.test'])->assertOk();
        $this->assertCount($sent, Http::recorded());

        // With links off, nobody is told.
        DB::table('instance_settings')->update(['federation_enabled' => false]);
        $this->assertSame(['told' => 0, 'failed' => 0, 'skipped' => 'links_off'], app(AddressNotice::class)->tellPeers());
    }

    public function test_a_linked_node_that_moves_gets_its_next_delivery_at_the_new_address(): void
    {
        $this->setUpNode();
        $lake = $this->otherNode('https://lake.example.test');
        Http::fake(fn () => Http::response(['ok' => true], 200));

        // A document signed with another key is refused. The stored address stays.
        $stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->fromNode($lake, $this->reachEnvelope($lake, [['transport' => 'https', 'url' => 'https://evil.example.test']], $stranger))
            ->assertStatus(422)->assertJsonPath('reason', 'signature');
        $this->assertSame('https://lake.example.test', $this->peerUrl($lake['server_id']));

        // A document that names a machine on a private network does not move a public peer there.
        $this->fromNode($lake, $this->reachEnvelope($lake, [['transport' => 'https', 'url' => 'https://192.168.1.20']]))
            ->assertOk()->assertJsonPath('state', 'kept');
        $this->assertSame('https://lake.example.test', $this->peerUrl($lake['server_id']));

        // A peer on this network may move inside it. No peer moves to this machine or to this node's own address.
        $this->assertTrue(SelfAddress::mayMove('http://box-b', 'http://box-c'));
        $this->assertFalse(SelfAddress::mayMove('http://box-b', 'http://localhost:8080'));
        $this->assertFalse(SelfAddress::mayMove('http://box-b', 'http://127.0.0.1'));
        $this->assertFalse(SelfAddress::mayMove('http://box-b', 'https://old-home.example.test'));

        // The signed document of the new address moves the stored address.
        $this->fromNode($lake, $this->reachEnvelope($lake, [['transport' => 'https', 'url' => 'https://lake-new.example.test/']]))
            ->assertOk()->assertJsonPath('state', 'kept');
        $this->assertSame('https://lake-new.example.test', $this->peerUrl($lake['server_id']));
        $metadata = json_decode((string) DB::table('federation_peers')->where('server_id', $lake['server_id'])->value('metadata'), true);
        $this->assertSame('lake', $metadata['reach']['name']);
        $this->assertSame('https://lake.example.test', $metadata['reach']['moved_from']);

        // The next delivery goes to the new address.
        $this->assertTrue(app(PeerLinkTransport::class)->deliver(['server_id' => $lake['server_id']], ['type' => 'test']));
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === 'https://lake-new.example.test'.PeerLinkTransport::WIRE_PATH);
        Http::assertNotSent(fn (OutgoingRequest $r) => str_starts_with($r->url(), 'https://lake.example.test/'));

        // A node this node does not trust cannot post a document at all.
        $unknown = ['server_id' => (string) Str::uuid(), 'public' => $lake['public'], 'secret' => $lake['secret']];
        $this->fromNode($unknown, $this->reachEnvelope($unknown, [['transport' => 'https', 'url' => 'https://other.example.test']]))->assertUnauthorized();
    }
}
