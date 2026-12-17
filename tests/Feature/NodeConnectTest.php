<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\NodeConnect;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0614 - connect to another node with a fingerprint check. Runs on the sqlite fixture
 * connection. This node is the real node of the test. The other node is a key pair: its
 * messages to this node are signed with that key, and its answers come from a faked HTTP client.
 * Both nodes must show the same digits, the link needs both owners, and a changed key or a
 * refusal leaves no known-node row.
 */
class NodeConnectTest extends TestCase
{
    private const WIRE = '/api/federation/node-connect';

    private const OAK = 'https://oak.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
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
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('node_connections');
        (require base_path('database/migrations/2026_12_25_150000_create_node_connections.php'))->up();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        config(['cga.federation_self_url' => 'https://elm.example.test']);

        // The audit chain is a PostgreSQL statement. Here an append only returns an entry.
        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) $args[1]]));
        $this->app->instance(AuditService::class, $audit);

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A key pair: the public key as base64 and the secret key. */
    private function keys(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return ['public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'secret' => sodium_crypto_sign_secretkey($pair)];
    }

    /** The other node: an id and a key pair. */
    private function otherNode(): array
    {
        return ['server_id' => (string) Str::uuid()] + $this->keys();
    }

    private function myKey(): string
    {
        return app(InstanceIdentityService::class)->publicKey();
    }

    private function myId(): string
    {
        return app(InstanceIdentityService::class)->serverId();
    }

    /** The signed "where to reach me" document the other node serves. */
    private function reachEnvelope(array $node): array
    {
        $payload = (string) json_encode([
            'protocol' => 'cga-reach', 'version' => 1, 'server_id' => $node['server_id'], 'public_key' => $node['public'],
            'name' => 'oak.example', 'addresses' => [['transport' => 'https', 'url' => self::OAK]], 'datastores' => [], 'peers' => [],
            'issued_at' => now()->timestamp, 'expires_at' => now()->timestamp + 3600,
        ], JSON_UNESCAPED_SLASHES);

        return ['protocol' => 'cga-reach', 'version' => 1, 'server_id' => $node['server_id'], 'payload' => $payload,
            'signature' => sodium_bin2base64(sodium_crypto_sign_detached($payload, $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL)];
    }

    /** The other node sends one signed connect message to this node. $signer is the key pair that signs it. */
    private function fromNode(array $node, array $body, ?array $signer = null, ?string $headerId = null): TestResponse
    {
        $signer ??= $node;
        $body += ['server_id' => $node['server_id'], 'public_key' => $signer['public']];
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::WIRE, $at, $raw), $signer['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', self::WIRE, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $headerId ?? $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /**
     * Fakes the other node. It serves its document, takes the request, checks the digits on a
     * confirmation, and answers with a signed proof once its own owner has confirmed.
     */
    private function fakeOtherNode(array $node, bool &$ownerConfirmed): void
    {
        $envelope = $this->reachEnvelope($node);
        Http::fake(function (OutgoingRequest $r) use ($node, $envelope, &$ownerConfirmed) {
            if ($r->url() === self::OAK.'/.well-known/cga-reach') {
                return Http::response($envelope, 200);
            }
            if ($r->url() !== self::OAK.self::WIRE) {
                return Http::response([], 404);
            }
            $body = json_decode($r->body(), true) ?: [];
            if (($body['type'] ?? '') === 'confirm') {
                // The other node makes the digits from its own key and the key in the message.
                $theirs = NodeConnect::fingerprint($node['public'], (string) $body['public_key']);
                if ($theirs !== $body['fingerprint']) {
                    return Http::response(['state' => 'refused', 'reason' => 'mismatch'], 409);
                }
                if ($ownerConfirmed) {
                    $proof = sodium_crypto_sign_detached(NodeConnect::proofText($body['wire_id'], $theirs, $node['server_id']), $node['secret']);

                    return Http::response(['state' => 'approved', 'confirmed' => true, 'proof' => sodium_bin2base64($proof, SODIUM_BASE64_VARIANT_ORIGINAL)], 200);
                }
            }

            return Http::response(['state' => 'pending'], 200);
        });
    }

    public function test_both_nodes_make_the_same_digits_and_a_changed_key_makes_other_digits(): void
    {
        $a = $this->keys();
        $b = $this->keys();
        $c = $this->keys();

        $ab = NodeConnect::fingerprint($a['public'], $b['public']);
        $this->assertMatchesRegularExpression('/^\d{4}( \d{4}){5}$/', (string) $ab);
        // The order of the keys does not matter, so each node makes the same digits from its own side.
        $this->assertSame($ab, NodeConnect::fingerprint($b['public'], $a['public']));
        // Another key gives other digits.
        $this->assertNotSame($ab, NodeConnect::fingerprint($a['public'], $c['public']));
        $this->assertNull(NodeConnect::fingerprint('not a key', $a['public']));
        // Typed addresses become one base address. Other schemes and a password in the address are refused.
        $this->assertSame('https://oak.example.test', NodeConnect::baseUrl(' oak.example.test/ '));
        $this->assertSame('http://10.0.0.5:8080', NodeConnect::baseUrl('http://10.0.0.5:8080'));
        $this->assertNull(NodeConnect::baseUrl('ftp://oak.example.test'));
        $this->assertNull(NodeConnect::baseUrl('https://me:pw@oak.example.test'));
    }

    public function test_the_owner_connects_by_address_and_the_link_needs_both_owners(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $oak = $this->otherNode();
        $oakConfirmed = false;
        $this->fakeOtherNode($oak, $oakConfirmed);

        // Only the owner connects. Everyone signed in reads the list.
        $this->actingAs($bo)->postJson('/node/connect', ['address' => 'oak.example.test'])->assertStatus(422);
        $this->actingAs($bo)->getJson('/node/connect')->assertOk()->assertJsonPath('operator', false)->assertJsonCount(0, 'connections');

        $res = $this->actingAs($op)->postJson('/node/connect', ['address' => 'oak.example.test'])->assertOk();
        $row = DB::table('node_connections')->first();
        $this->assertSame(['outgoing', 'pending', strtolower($oak['server_id']), null], [$row->direction, $row->status, (string) $row->peer_server_id, $row->owed]);
        // This page shows the digits the other node makes from its own side.
        $res->assertJsonPath('connections.0.fingerprint', NodeConnect::fingerprint($oak['public'], $this->myKey()))
            ->assertJsonPath('connections.0.can_confirm', true);
        Http::assertSent(function (OutgoingRequest $r) use ($row) {
            $body = json_decode($r->body(), true) ?: [];

            return $r->url() === self::OAK.self::WIRE && $r->hasHeader('X-Federation-Signature') && ($body['type'] ?? '') === 'request'
                && $body['wire_id'] === $row->wire_id && $body['public_key'] === $this->myKey() && $body['url'] === 'https://elm.example.test';
        });
        // A second request to the same node waits for the first.
        $this->actingAs($op)->postJson('/node/connect', ['address' => 'https://oak.example.test'])->assertStatus(422);

        // This owner confirms. The other owner has not. There is no known node yet.
        $this->actingAs($op)->postJson("/node/connect/{$row->id}/confirm")->assertOk()
            ->assertJsonPath('connections.0.status', 'pending')->assertJsonPath('connections.0.confirmed_here', true)->assertJsonPath('connections.0.confirmed_there', false);
        $this->assertSame(0, DB::table('federation_peers')->count());
        $this->actingAs($op)->postJson("/node/connect/{$row->id}/confirm")->assertStatus(422);

        // The other owner confirms. Checking again brings the signed proof, and the link starts.
        $oakConfirmed = true;
        $this->actingAs($op)->postJson("/node/connect/{$row->id}/resend")->assertOk()->assertJsonPath('connections.0.status', 'approved');
        $peer = DB::table('federation_peers')->first();
        $this->assertSame([strtolower($oak['server_id']), $oak['public'], 'trust_established', self::OAK], [strtolower((string) $peer->server_id), $peer->public_key, $peer->status, $peer->url]);
        $this->assertSame(1, DB::table('federation_peers')->count());
    }

    public function test_a_request_from_another_node_shows_the_same_digits_and_waits_for_both(): void
    {
        $op = $this->person('op@example.test', true);
        $oak = $this->otherNode();
        $oakConfirmed = false;
        $this->fakeOtherNode($oak, $oakConfirmed);
        $wire = (string) Str::uuid();
        $request = ['type' => 'request', 'wire_id' => $wire, 'name' => 'Oak node', 'url' => self::OAK];

        // No signature, or a header that names another node, changes nothing.
        $this->postJson(self::WIRE, $request + ['server_id' => $oak['server_id'], 'public_key' => $oak['public']])->assertStatus(401);
        $this->fromNode($oak, $request, null, (string) Str::uuid())->assertStatus(422);
        $this->assertSame(0, DB::table('node_connections')->count());

        $this->fromNode($oak, $request)->assertOk()->assertJsonPath('state', 'pending');
        // The same request again makes no second row.
        $this->fromNode($oak, $request)->assertOk()->assertJsonPath('state', 'pending');
        $this->assertSame(1, DB::table('node_connections')->count());
        $row = DB::table('node_connections')->first();
        $this->assertSame('incoming', $row->direction);
        // This node shows the same digits as the other node.
        $this->actingAs($op)->getJson('/node/connect')->assertOk()
            ->assertJsonPath('connections.0.fingerprint', NodeConnect::fingerprint($oak['public'], $this->myKey()))
            ->assertJsonPath('connections.0.node', 'Oak node');
        app('auth')->forgetGuards();

        // The other owner confirms first. One confirmation is not a link.
        $fp = NodeConnect::fingerprint($oak['public'], $this->myKey());
        $this->fromNode($oak, ['type' => 'confirm', 'wire_id' => $wire, 'fingerprint' => $fp])->assertOk()->assertJsonPath('state', 'pending')->assertJsonMissingPath('proof');
        $this->assertSame(0, DB::table('federation_peers')->count());

        // This owner confirms. Now both did, so the link starts and the confirmation is sent.
        $this->actingAs($op)->postJson("/node/connect/{$row->id}/confirm")->assertOk()->assertJsonPath('connections.0.status', 'approved');
        $this->assertSame(1, DB::table('federation_peers')->where('status', 'trust_established')->count());
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === self::OAK.self::WIRE && (json_decode($r->body(), true)['type'] ?? '') === 'confirm');
        app('auth')->forgetGuards();

        // The other node asks again. The answer carries a proof signed with this node's key.
        $answer = $this->fromNode($oak, ['type' => 'confirm', 'wire_id' => $wire, 'fingerprint' => $fp])->assertOk()->assertJsonPath('state', 'approved')->json();
        $this->assertTrue(InstanceIdentityService::verify($this->myKey(), NodeConnect::proofText($wire, $fp, $this->myId()), (string) $answer['proof']));
    }

    public function test_a_changed_key_or_a_refusal_leaves_no_known_node(): void
    {
        $op = $this->person('op@example.test', true);
        $oak = $this->otherNode();
        $oakConfirmed = false;
        $this->fakeOtherNode($oak, $oakConfirmed);

        // The other node asks with one key, then confirms with another key.
        $wire = (string) Str::uuid();
        $this->fromNode($oak, ['type' => 'request', 'wire_id' => $wire, 'url' => self::OAK])->assertOk();
        $old = NodeConnect::fingerprint($oak['public'], $this->myKey());
        $changed = $this->keys();
        $new = NodeConnect::fingerprint($changed['public'], $this->myKey());
        $this->assertNotSame($old, $new);
        $this->fromNode($oak, ['type' => 'confirm', 'wire_id' => $wire, 'fingerprint' => $new], $changed)->assertStatus(409)->assertJsonPath('reason', 'key_changed');
        $row = DB::table('node_connections')->where('wire_id', $wire)->first();
        $this->assertSame(['refused', 'there', 'key_changed'], [$row->status, $row->refused_side, $row->reason]);
        $this->actingAs($op)->postJson("/node/connect/{$row->id}/confirm")->assertStatus(422);
        $this->assertSame(0, DB::table('federation_peers')->count());
        app('auth')->forgetGuards();

        // Digits that do not match end the request on the side that checks them.
        $wire = (string) Str::uuid();
        $this->fromNode($oak, ['type' => 'request', 'wire_id' => $wire, 'url' => self::OAK])->assertOk();
        $this->fromNode($oak, ['type' => 'confirm', 'wire_id' => $wire, 'fingerprint' => '0000 0000 0000 0000 0000 0000'])->assertStatus(409)->assertJsonPath('reason', 'mismatch');
        $this->assertSame('refused', DB::table('node_connections')->where('wire_id', $wire)->value('status'));
        $this->assertSame(0, DB::table('federation_peers')->count());

        // The owner says the digits do not match. The other node is told. No link is made.
        $wire = (string) Str::uuid();
        $this->fromNode($oak, ['type' => 'request', 'wire_id' => $wire, 'url' => self::OAK])->assertOk();
        $id = (string) DB::table('node_connections')->where('wire_id', $wire)->value('id');
        $this->actingAs($op)->postJson("/node/connect/$id/refuse", ['mismatch' => true])->assertOk();
        $row = DB::table('node_connections')->where('id', $id)->first();
        $this->assertSame(['refused', 'here', 'mismatch', null], [$row->status, $row->refused_side, $row->reason, $row->owed]);
        Http::assertSent(fn (OutgoingRequest $r) => (json_decode($r->body(), true)['type'] ?? '') === 'refuse' && (json_decode($r->body(), true)['wire_id'] ?? '') === $wire);
        // A confirmation after the refusal changes nothing.
        app('auth')->forgetGuards();
        $this->fromNode($oak, ['type' => 'confirm', 'wire_id' => $wire, 'fingerprint' => $old])->assertOk()->assertJsonPath('state', 'refused');
        $this->assertSame(0, DB::table('federation_peers')->count());

        // On the asking side: the digits this node made no longer match its key (a key that changed). Confirming ends the request. No link is made.
        $this->actingAs($op)->postJson('/node/connect', ['address' => self::OAK])->assertOk();
        $out = DB::table('node_connections')->where('direction', 'outgoing')->first();
        DB::table('node_connections')->where('id', $out->id)->update(['fingerprint' => '1111 1111 1111 1111 1111 1111']);
        $this->actingAs($op)->postJson("/node/connect/{$out->id}/confirm")->assertStatus(422);
        $this->assertSame(['refused', 'key_changed'], [DB::table('node_connections')->where('id', $out->id)->value('status'), DB::table('node_connections')->where('id', $out->id)->value('reason')]);
        $this->assertSame(0, DB::table('federation_peers')->count());
    }

    public function test_the_owner_switches_on_links_and_a_guest_gets_nothing(): void
    {
        DB::table('instance_settings')->update(['federation_enabled' => false]);
        $this->getJson('/node/connect')->assertUnauthorized();
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');

        $this->actingAs($op)->getJson('/node/connect')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('this_box.address', 'https://elm.example.test');
        $this->actingAs($op)->postJson('/node/connect', ['address' => self::OAK])->assertStatus(422);
        $this->actingAs($bo)->postJson('/node/connect/allow')->assertStatus(422)->assertJsonPath('enabled', false);
        $this->actingAs($op)->postJson('/node/connect/allow')->assertOk()->assertJsonPath('enabled', true);
        $this->assertNotSame('', $this->myKey());
    }

    /**
     * Lane join (W-0777): the address this node states to another node. A saved reach address wins
     * over the settings file. With neither, the home-network address, then the application address.
     * Never the host of the page request.
     */
    public function test_this_node_states_its_saved_reach_address(): void
    {
        Schema::dropIfExists('node_public_access');
        (require base_path('database/migrations/2026_12_17_140000_create_node_public_access.php'))->up();
        $connect = app(NodeConnect::class);
        $this->assertSame('https://elm.example.test', $connect->view(true)['this_box']['address'], 'the settings file before a reach address is saved');

        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'public_host' => 'reach.elm.example.org', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('https://reach.elm.example.org', $connect->view(true)['this_box']['address']);
        $this->assertSame('https://reach.elm.example.org', $connect->chain(true)['this_box']);

        DB::table('node_public_access')->delete();
        config(['cga.federation_self_url' => '', 'cga.lan_url' => 'http://192.168.1.20:8080', 'app.url' => 'http://localhost']);
        $this->assertSame('http://192.168.1.20:8080', $connect->view(true)['this_box']['address'], 'the home-network address, not localhost');

        // With no home-network address, the application address, never the host of the page request.
        config(['cga.lan_url' => '', 'app.url' => 'https://box.example.test']);
        $this->app->instance('request', \Illuminate\Http\Request::create('http://page.example.test/setup/walk/S3.3'));
        $this->assertSame('http://page.example.test', rtrim(url('/'), '/'), 'the page host is the request root here');
        $this->assertSame('https://box.example.test', $connect->view(true)['this_box']['address']);
        $this->assertSame('https://box.example.test', $connect->chain(true)['this_box']);
    }
}
