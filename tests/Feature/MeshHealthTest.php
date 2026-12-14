<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0619 - the mesh health page. A second node is simulated: a key pair, its row here, and a faked
 * HTTP client that is switched off and on. While it is off, the deliveries owed to it show as
 * waiting with its last error. Retry by the node operator delivers them when it is on again. A
 * person who is not the operator reads the page and cannot retry. The page data reads no large
 * table. Runs on the sqlite fixture connection.
 */
class MeshHealthTest extends TestCase
{
    private const JOIN_WIRE = '/api/federation/join-link';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** Whether the simulated second node answers. */
    private bool $up = true;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign messages between nodes.');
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
        // Stand-ins for the organizations module, in the shape JoinLinks reads.
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('org_staff_grants');
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests', 'node_connections'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_13_120000_create_households', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_25_150000_create_node_connections', '2026_12_26_120000_peer_contact_times'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // The second node answers every message while it is on, and does not answer at all while it is off.
        Http::fake(['*' => function () {
            if (! $this->up) {
                throw new ConnectionException('The simulated node is switched off.');
            }

            return Http::response(['state' => 'pending'], 200);
        }]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A second node that this node trusts: its row here, and the secret key it signs with. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The other node delivers one signed message to this node over the peer channel. */
    private function fromNode(array $node, string $path, array $body): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** Bo on this node asks Kim on the other node for a link, and the other node approves it. Returns the link row. */
    private function linkToOtherNode(User $bo, array $node): object
    {
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $node['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = DB::table('join_requests')->first();
        app('auth')->forgetGuards();
        $this->fromNode($node, self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $request->wire_id, 'decision' => 'approved', 'scopes' => ['calendar', 'datastore'], 'decided_by_name' => 'Kim'])->assertOk();

        return DB::table('peer_links')->first();
    }

    public function test_deliveries_wait_while_the_other_node_is_down_and_retry_delivers_them(): void
    {
        $oak = $this->otherNode('Oak node');
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test');
        $this->getJson('/settings/mesh-health/data')->assertUnauthorized();

        // The two nodes link while the other node is on. Both directions of contact are noted.
        $link = $this->linkToOtherNode($bo, $oak);
        $peer = DB::table('federation_peers')->where('id', $oak['id'])->first();
        $this->assertNotNull($peer->last_answer_at);
        $this->assertNotNull($peer->last_received_at);
        $this->assertNull($peer->last_error);

        // The other node stops. Bo shares his tasks with Kim and asks Lee for a second link. Both wait.
        $this->travel(1)->minutes();
        $this->up = false;
        $this->actingAs($bo)->postJson('/settings/sharing', ['link_id' => $link->id, 'what_type' => 'store', 'what_id' => 'tasks', 'verbs' => ['read'], 'days' => null])->assertOk();
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'lee@oak.example.test', 'scopes' => ['calendar']])->assertOk();
        $this->assertSame(1, DB::table('consent_entries')->whereNotNull('owed_server_id')->count());
        $this->assertSame(1, DB::table('join_requests')->whereNotNull('owed')->count());

        // Bo is not the operator. He reads the page and sees what waits, with the last error in plain words.
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = strtolower($q->sql);
        });
        $data = $this->actingAs($bo)->getJson('/settings/mesh-health/data')->assertOk()
            ->assertJsonPath('operator', false)->assertJsonPath('enabled', true)->assertJsonPath('waiting_total', 2)
            ->assertJsonCount(1, 'nodes')->assertJsonPath('nodes.0.name', 'Oak node')->assertJsonPath('nodes.0.state', 'linked')
            ->assertJsonPath('nodes.0.health', 'trouble')->assertJsonPath('nodes.0.waiting_count', 2)->assertJsonPath('nodes.0.can_retry', false)
            ->json();
        $this->assertSame(['consent', 'link_request'], array_column($data['nodes'][0]['waiting'], 'kind'));
        $this->assertStringContainsString('did not answer', (string) $data['nodes'][0]['last_error']);
        $this->assertNotNull($data['nodes'][0]['waiting'][0]['oldest']);
        // The page data reads no large table: no area table, no audit chain, and a person only by key.
        $this->assertNotSame([], $queries);
        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('jurisdictions', $sql);
            $this->assertStringNotContainsString('audit_log', $sql);
            if (str_contains($sql, 'from "users"')) {
                $this->assertMatchesRegularExpression('/"id" (=|in)/', $sql);
            }
        }

        // Bo may not retry. The page itself opens for him.
        $this->actingAs($bo)->postJson('/settings/mesh-health/retry')->assertForbidden();
        $this->actingAs($bo)->postJson("/settings/mesh-health/{$oak['id']}/retry")->assertForbidden();
        $this->actingAs($bo)->get('/settings/mesh-health', ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('component', 'Personal/MeshHealth')->assertJsonPath('props.mesh.waiting_total', 2);

        // The operator retries while the other node is still off. Retry is not refused. Nothing is delivered and nothing is lost.
        $this->actingAs($ann)->postJson("/settings/mesh-health/{$oak['id']}/retry")->assertOk()
            ->assertJsonPath('delivered', 0)->assertJsonPath('waiting_total', 2)->assertJsonPath('nodes.0.can_retry', true);

        // The other node is on again. Retry delivers both, and the node shows as answering.
        $this->travel(1)->minutes();
        $this->up = true;
        $this->actingAs($ann)->postJson("/settings/mesh-health/{$oak['id']}/retry")->assertOk()
            ->assertJsonPath('delivered', 2)->assertJsonPath('waiting_total', 0)
            ->assertJsonPath('nodes.0.waiting_count', 0)->assertJsonPath('nodes.0.health', 'good');
        $this->assertSame(0, DB::table('consent_entries')->whereNotNull('owed_server_id')->count());
        $this->assertSame(0, DB::table('join_requests')->whereNotNull('owed')->count());
    }

    public function test_retry_all_and_an_unknown_node(): void
    {
        $oak = $this->otherNode('Oak node');
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test');
        $this->linkToOtherNode($bo, $oak);

        // A request that waits for a node is sent again by Retry all.
        $this->up = false;
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'lee@oak.example.test', 'scopes' => ['calendar']])->assertOk();
        $this->actingAs($ann)->getJson('/settings/mesh-health/data')->assertOk()->assertJsonPath('operator', true)->assertJsonPath('waiting_total', 1);
        $this->up = true;
        $this->actingAs($ann)->postJson('/settings/mesh-health/retry')->assertOk()->assertJsonPath('delivered', 1)->assertJsonPath('waiting_total', 0);

        // A node that is not known and has nothing waiting is not found.
        $this->actingAs($ann)->postJson('/settings/mesh-health/'.Str::uuid().'/retry')->assertNotFound();
        // Retry all with nothing waiting is still allowed.
        $this->actingAs($ann)->postJson('/settings/mesh-health/retry')->assertOk()->assertJsonPath('delivered', 0);
    }

    public function test_a_node_that_is_not_known_yet_shows_its_waiting_connect_request(): void
    {
        $ann = $this->person('ann@example.test', true);
        $server = (string) Str::uuid();
        DB::table('node_connections')->insert([
            'id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'peer_server_id' => $server,
            'peer_name' => 'Pine node', 'peer_url' => 'https://pine.example.test', 'peer_public_key' => 'not-a-real-key', 'fingerprint' => '1234',
            'status' => 'pending', 'owed' => 'request', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($ann)->getJson('/settings/mesh-health/data')->assertOk()
            ->assertJsonPath('nodes.0.name', 'Pine node')->assertJsonPath('nodes.0.state', 'not_known_yet')
            ->assertJsonPath('nodes.0.waiting.0.kind', 'connect_request')->assertJsonPath('nodes.0.waiting.0.count', 1);
        // Retry for this node is not refused. The service of the connect step decides what to send.
        $this->actingAs($ann)->postJson("/settings/mesh-health/$server/retry")->assertOk();
    }
}
