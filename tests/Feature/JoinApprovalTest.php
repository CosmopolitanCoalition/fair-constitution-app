<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\BrokerAuthorizationService;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\MultiplexClient;
use App\Services\Federation\PeerService;
use App\Services\Federation\TransportService;
use App\Services\Household\Households;
use App\Support\InstanceClass;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0615 - a new node is approved by the body it joins. A node that reaches this node is not a
 * known node until the community operators, the household by its rule, the organization's agent
 * or membership delegate, or the person approves its join request. The owners of a body can set
 * it to accept at once; the next node is then known at once. A node that is already known stays
 * known. Runs on the sqlite fixture connection. The other nodes are key pairs; this node's own
 * transport, capability and audit services are stand-ins, and outgoing calls are a faked client.
 */
class JoinApprovalTest extends TestCase
{
    private const HANDSHAKE = '/api/federation/handshake';

    private const HEARTBEAT = '/api/federation/heartbeat';

    private const WIRE = '/api/federation/join-link';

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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // Stand-ins for the organizations module: the agent column and the delegation grants.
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
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->nullable();
            $t->bigInteger('peer_head_seq')->nullable();
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['join_approval_settings', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_160000_join_approval'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        InstanceClass::override(InstanceClass::PRODUCTION);

        // This node's own services that the handshake also touches. They are not under test here.
        $this->partialMock(InstanceIdentityService::class, function ($m) {
            $m->shouldReceive('handshakePayload')->andReturn(['server_id' => '00000000-0000-4000-8000-0000000000e1', 'public_key' => 'elm-key', 'name' => 'Elm node']);
        });
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->mock(TransportService::class, function ($m) {
            $m->shouldReceive('recordPeerTransports')->andReturnNull();
            $m->shouldReceive('selfEndpoints')->andReturn([]);
        });
        $this->mock(CapabilityService::class, function ($m) {
            $m->shouldReceive('recordPeerCapabilities')->andReturnNull();
            $m->shouldReceive('selfCapabilities')->andReturn([]);
        });
        $this->mock(BrokerAuthorizationService::class, function ($m) {
            $m->shouldReceive('ingest')->andReturn(0);
            $m->shouldReceive('wire')->andReturn([]);
        });
        Http::fake(['*' => Http::response(['state' => 'approved'], 200)]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        InstanceClass::flush();
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another node: its id, its name and address, and a key pair it signs with. */
    private function newNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();

        return ['server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
    }

    /** The same node with a new key pair. */
    private function newKey(array $node): array
    {
        $pair = sodium_crypto_sign_keypair();

        return ['secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)] + $node;
    }

    /** The node signs one request to this node. */
    private function signed(array $node, string $path, ?array $body): TestResponse
    {
        $raw = $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** The node introduces itself and names the body it asks to join. */
    private function handshake(array $node, array $join = []): TestResponse
    {
        return $this->signed($node, self::HANDSHAKE, ['server_id' => $node['server_id'], 'public_key' => $node['public'], 'name' => $node['name'],
            'url' => $node['url'], 'schema_version' => '1'] + ($join !== [] ? ['join' => $join] : []));
    }

    private function heartbeat(array $node): TestResponse
    {
        return $this->signed($node, self::HEARTBEAT, null);
    }

    private function known(array $node): bool
    {
        $peer = FederationPeer::query()->where('server_id', $node['server_id'])->first();

        return $peer !== null && $peer->isTrusted();
    }

    /** The join request of this node, newest first. */
    private function requestOf(array $node): object
    {
        return DB::table('join_requests')->where('peer_server_id', $node['server_id'])->where('node_join', true)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private function answer(User $by, string $requestId, bool $approve): TestResponse
    {
        return $this->actingAs($by)->postJson("/node/links/requests/$requestId/decide", ['approve' => $approve]);
    }

    private function told(array $node, string $wireId, string $decision): \Closure
    {
        return function (OutgoingRequest $r) use ($node, $wireId, $decision) {
            $body = json_decode($r->body(), true) ?: [];

            return $r->url() === $node['url'].self::WIRE && $r->hasHeader('X-Federation-Signature')
                && ($body['type'] ?? null) === 'decision' && ($body['wire_id'] ?? null) === $wireId && ($body['decision'] ?? null) === $decision;
        };
    }

    public function test_a_new_node_waits_until_a_community_operator_approves(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $oak = $this->newNode('Oak node');

        $this->handshake($oak)->assertOk()->assertJsonPath('join.state', 'pending')->assertJsonPath('server_id', '00000000-0000-4000-8000-0000000000e1');
        $this->assertFalse($this->known($oak));
        $this->assertSame('handshake', DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('status'));
        $this->heartbeat($oak)->assertUnauthorized();
        $row = $this->requestOf($oak);
        $this->assertSame(['incoming', 'community', 'pending', $oak['public'], 'Oak node'], [$row->direction, $row->kind, $row->status, $row->node_public_key, $row->requester_name]);

        // The same handshake again makes no second request.
        $this->handshake($oak)->assertOk()->assertJsonPath('join.wire_id', $row->wire_id);
        $this->assertSame(1, DB::table('join_requests')->count());

        // A person who is not an operator does not decide. The operator does.
        $this->answer($bo, $row->id, true)->assertStatus(422);
        $this->assertFalse($this->known($oak));
        $this->actingAs($op)->getJson('/node/links')->assertOk()->assertJsonPath('waiting.0.node_join', true)->assertJsonPath('waiting.0.node', 'Oak node');
        $this->answer($op, $row->id, true)->assertOk();
        $this->assertTrue($this->known($oak));
        $this->assertSame($oak['public'], DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('public_key'));
        app('auth')->forgetGuards();
        $this->heartbeat($oak)->assertOk();

        // The decision is recorded with who and when, and the node is told.
        $row = DB::table('join_requests')->where('id', $row->id)->first();
        $this->assertSame(['approved', (string) $op->id], [$row->status, (string) $row->decided_by_user_id]);
        $this->assertNotNull($row->decided_at);
        $this->assertSame((string) $op->id, (string) DB::table('join_link_events')->where('wire_id', $row->wire_id)->where('event', 'approved')->value('actor_user_id'));
        $this->assertSame(1, DB::table('peer_links')->where('wire_id', $row->wire_id)->where('status', 'active')->count());
        Http::assertSent($this->told($oak, $row->wire_id, 'approved'));
    }

    public function test_a_household_decides_by_its_own_rule(): void
    {
        $ann = $this->person('ann@example.test');
        $gus = $this->person('gus@example.test');
        $kid = $this->person('kid@example.test');
        $cy = $this->person('cy@example.test');
        $home = app(Households::class)->home($ann->id);
        foreach ([[$gus, 'adult', false], [$kid, 'child', true]] as [$who, $role, $minor]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home->id, 'user_id' => $who->id, 'role' => $role, 'is_minor' => $minor,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $join = ['kind' => 'household', 'target_ref' => 'ann@example.test', 'scopes' => ['calendar']];

        // "The head decides": an adult, a child and a stranger do not.
        $a = $this->newNode('Node A');
        $this->handshake($a, $join)->assertOk()->assertJsonPath('join.state', 'pending');
        $r = $this->requestOf($a);
        $this->assertSame((string) $home->id, (string) $r->target_id);
        foreach ([$gus, $kid, $cy] as $other) {
            $this->answer($other, $r->id, true)->assertStatus(422);
        }
        $this->assertFalse($this->known($a));
        $this->answer($ann, $r->id, true)->assertOk();
        $this->assertTrue($this->known($a));

        // "Any adult may act": the adult decides. The child still does not.
        DB::table('households')->where('id', $home->id)->update(['decision_rule' => 'any_adult']);
        $b = $this->newNode('Node B');
        $this->handshake($b, $join)->assertOk();
        $r = $this->requestOf($b);
        $this->answer($kid, $r->id, true)->assertStatus(422);
        $this->answer($gus, $r->id, true)->assertOk();
        $this->assertTrue($this->known($b));
        $this->assertSame((string) $gus->id, (string) DB::table('join_requests')->where('id', $r->id)->value('decided_by_user_id'));

        // "All adults decide together": one yes is recorded and the node waits for the others.
        DB::table('households')->where('id', $home->id)->update(['decision_rule' => 'adults_together']);
        $c = $this->newNode('Node C');
        $this->handshake($c, $join)->assertOk();
        $r = $this->requestOf($c);
        $this->answer($gus, $r->id, true)->assertOk();
        $this->assertSame('pending', DB::table('join_requests')->where('id', $r->id)->value('status'));
        $this->assertFalse($this->known($c));
        $this->assertSame(1, DB::table('join_link_events')->where('wire_id', $r->wire_id)->where('event', 'assented')->where('actor_user_id', $gus->id)->count());
        $this->answer($ann, $r->id, true)->assertOk();
        $this->assertSame('approved', DB::table('join_requests')->where('id', $r->id)->value('status'));
        $this->assertTrue($this->known($c));

        // One adult refuses: the node stays unknown, gets no link, and is owed no message.
        $d = $this->newNode('Node D');
        $this->handshake($d, $join)->assertOk();
        $r = $this->requestOf($d);
        $this->answer($gus, $r->id, false)->assertOk();
        $row = DB::table('join_requests')->where('id', $r->id)->first();
        $this->assertSame(['refused', null], [$row->status, $row->owed]);
        $this->assertFalse($this->known($d));
        $this->assertSame(0, DB::table('peer_links')->where('wire_id', $r->wire_id)->count());
        app('auth')->forgetGuards();
        $this->heartbeat($d)->assertUnauthorized();
    }

    public function test_an_organization_decides_by_its_agent_or_a_membership_delegate(): void
    {
        $dee = $this->person('dee@example.test');
        $eli = $this->person('eli@example.test');
        $fay = $this->person('fay@example.test');
        $cy = $this->person('cy@example.test');
        $op = $this->person('op@example.test', true);
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Elm Bakers', 'agent_user_id' => $dee->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$eli, 'membership'], [$fay, 'profile']] as [$who, $task]) {
            DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $who->id, 'task' => $task, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        $a = $this->newNode('Node A');
        $this->handshake($a, ['kind' => 'organization', 'target_ref' => $org])->assertOk()->assertJsonPath('join.state', 'pending');
        $r = $this->requestOf($a);
        // Another task is not enough. A stranger and a node operator do not decide for the organization.
        foreach ([$fay, $cy, $op] as $other) {
            $this->answer($other, $r->id, true)->assertStatus(422);
        }
        $this->assertFalse($this->known($a));
        $this->answer($eli, $r->id, true)->assertOk();
        $this->assertTrue($this->known($a));

        $b = $this->newNode('Node B');
        $this->handshake($b, ['kind' => 'organization', 'target_ref' => $org])->assertOk();
        $this->answer($dee, $this->requestOf($b)->id, true)->assertOk();
        $this->assertTrue($this->known($b));
    }

    public function test_one_person_decides_for_themselves(): void
    {
        $kim = $this->person('kim@example.test');
        $ann = $this->person('ann@example.test');
        $op = $this->person('op@example.test', true);

        $a = $this->newNode('Node A');
        $this->handshake($a, ['kind' => 'person', 'target_ref' => 'kim@example.test'])->assertOk()->assertJsonPath('join.state', 'pending');
        $r = $this->requestOf($a);
        $this->answer($ann, $r->id, true)->assertStatus(422);
        $this->answer($op, $r->id, true)->assertStatus(422);
        $this->assertFalse($this->known($a));
        $this->answer($kim, $r->id, true)->assertOk();
        $this->assertTrue($this->known($a));

        // A body this node does not hold: nothing is written and the node stays unknown.
        $b = $this->newNode('Node B');
        app('auth')->forgetGuards();
        $this->handshake($b, ['kind' => 'person', 'target_ref' => 'nobody@example.test'])->assertOk()->assertJsonPath('join.state', 'not_found');
        $this->assertNull(FederationPeer::query()->where('server_id', $b['server_id'])->first());
        $this->assertSame(0, DB::table('join_requests')->where('peer_server_id', $b['server_id'])->count());
    }

    public function test_the_owners_switch_a_place_to_accept_at_once(): void
    {
        $ann = $this->person('ann@example.test');
        $gus = $this->person('gus@example.test');
        $cy = $this->person('cy@example.test');
        $op = $this->person('op@example.test', true);
        $home = app(Households::class)->home($ann->id);
        DB::table('households')->where('id', $home->id)->update(['decision_rule' => 'any_adult']);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home->id, 'user_id' => $gus->id, 'role' => 'adult', 'is_minor' => false,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $set = fn (User $by, string $kind, ?string $id, string $mode) => $this->actingAs($by)->postJson('/settings/join-approval', ['kind' => $kind, 'target_id' => $id, 'mode' => $mode]);

        // Only an owner changes the setting. An adult who may decide is not an owner. Neither is a stranger.
        $set($gus, 'household', $home->id, 'open')->assertStatus(422);
        $set($cy, 'household', $home->id, 'open')->assertStatus(422);
        $this->assertSame(0, DB::table('join_approval_settings')->count());
        $set($ann, 'household', $home->id, 'open')->assertOk()
            ->assertJsonPath('bodies.1.kind', 'household')->assertJsonPath('bodies.1.mode', 'open')->assertJsonPath('bodies.1.history.0.by', 'Ann');
        $set($ann, 'household', $home->id, 'open')->assertStatus(422);
        $this->actingAs($ann)->get('/settings/join-approval')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/JoinApproval')->where('initial.bodies.1.mode', 'open'));

        // The next node is accepted at once, with Ann recorded as the one who allowed it.
        app('auth')->forgetGuards();
        $a = $this->newNode('Node A');
        $this->handshake($a, ['kind' => 'household', 'target_ref' => 'ann@example.test'])->assertOk()->assertJsonPath('join.state', 'approved');
        $this->assertTrue($this->known($a));
        $this->heartbeat($a)->assertOk();
        $r = $this->requestOf($a);
        $this->assertSame(['approved', (string) $ann->id], [$r->status, (string) $r->decided_by_user_id]);
        $this->assertSame(1, DB::table('join_link_events')->where('wire_id', $r->wire_id)->where('event', 'accepted_by_setting')->where('actor_user_id', $ann->id)->count());
        $this->assertSame(1, DB::table('peer_links')->where('wire_id', $r->wire_id)->where('status', 'active')->count());

        // Ask first again: the next node waits.
        $set($ann, 'household', $home->id, 'approve')->assertOk();
        app('auth')->forgetGuards();
        $b = $this->newNode('Node B');
        $this->handshake($b, ['kind' => 'household', 'target_ref' => 'ann@example.test'])->assertOk()->assertJsonPath('join.state', 'pending');
        $this->assertFalse($this->known($b));
        $this->assertSame(['open', 'approve'], DB::table('join_approval_settings')->where('target_id', $home->id)->orderBy('seq')->pluck('mode')->all());
        $this->assertSame(2, DB::table('join_approval_settings')->where('changed_by_user_id', $ann->id)->count());

        // The community setting belongs to the node operators. It covers a person's request too.
        $set($cy, 'community', null, 'open')->assertStatus(422);
        $set($op, 'community', null, 'open')->assertOk();
        $this->actingAs($cy)->postJson('/node/links/requests', ['kind' => 'community', 'scopes' => ['members']])->assertOk();
        $this->assertSame('approved', DB::table('join_requests')->where('requester_user_id', $cy->id)->value('status'));
        $this->assertSame((string) $op->id, (string) DB::table('join_requests')->where('requester_user_id', $cy->id)->value('decided_by_user_id'));
    }

    public function test_a_known_node_stays_known_and_a_new_key_waits(): void
    {
        $op = $this->person('op@example.test', true);
        $oak = $this->newNode('Oak node');
        // Oak was a known node before this feature, with an active link.
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $oak['server_id'], 'name' => 'Oak node', 'url' => $oak['url'],
            'public_key' => $oak['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        $wire = (string) Str::uuid();
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'incoming', 'kind' => 'community',
            'target_label' => 'Elm node', 'requester_name' => 'Oak node', 'peer_server_id' => $oak['server_id'], 'peer_name' => 'Oak node',
            'scopes' => json_encode(['members']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        // The database update changes no link and no known node.
        (require base_path('database/migrations/2026_12_25_160000_join_approval.php'))->up();
        $this->assertSame('active', DB::table('peer_links')->where('wire_id', $wire)->value('status'));

        // The same key: still known, no request.
        $this->handshake($oak)->assertOk()->assertJsonMissingPath('join');
        $this->assertTrue($this->known($oak));
        $this->assertSame(0, DB::table('join_requests')->count());

        // A new key under the same name waits. The old key stays pinned until the approval.
        $swapped = $this->newKey($oak);
        $this->handshake($swapped)->assertOk()->assertJsonPath('join.state', 'pending');
        $this->assertSame($oak['public'], DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('public_key'));
        $this->heartbeat($oak)->assertOk();
        $this->heartbeat($swapped)->assertUnauthorized();
        $this->answer($op, $this->requestOf($oak)->id, true)->assertOk();
        app('auth')->forgetGuards();
        $this->assertSame($swapped['public'], DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('public_key'));
        $this->heartbeat($swapped)->assertOk();
        $this->assertSame('active', DB::table('peer_links')->where('wire_id', $wire)->value('status'));

        // A new key that names one person still goes to the operators. That person cannot accept it.
        $kim = $this->person('kim@example.test');
        $third = $this->newKey($oak);
        $this->handshake($third, ['kind' => 'person', 'target_ref' => 'kim@example.test'])->assertOk()->assertJsonPath('join.state', 'pending');
        $r = DB::table('join_requests')->where('peer_server_id', $oak['server_id'])->where('status', 'pending')->first();
        $this->assertSame('community', $r->kind);
        $this->answer($kim, $r->id, true)->assertStatus(422);
        $this->assertSame($swapped['public'], DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('public_key'));

        // A request that waits for one person cannot replace a key that this node pinned in the meantime.
        $ash = $this->newNode('Ash node');
        app('auth')->forgetGuards();
        $this->handshake($ash, ['kind' => 'person', 'target_ref' => 'kim@example.test'])->assertOk()->assertJsonPath('join.state', 'pending');
        $r = $this->requestOf($ash);
        DB::table('federation_peers')->where('server_id', $ash['server_id'])->update(['status' => 'trust_established', 'public_key' => 'pinned-by-this-node']);
        $this->answer($kim, $r->id, true)->assertStatus(422);
        $this->assertSame('pending', DB::table('join_requests')->where('id', $r->id)->value('status'));
        $this->assertSame('pinned-by-this-node', DB::table('federation_peers')->where('server_id', $ash['server_id'])->value('public_key'));
    }

    public function test_this_node_asks_another_node_and_lands_its_answer(): void
    {
        $bo = $this->person('bo@example.test');
        $oak = $this->newNode('Oak node');
        $pine = $this->newNode('Pine node');
        foreach ([$oak, $pine] as $n) {
            DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $n['server_id'], 'name' => $n['name'], 'url' => $n['url'],
                'public_key' => $n['public'], 'status' => 'discovered', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        }
        $sent = [];
        $answers = [
            $oak['server_id'] => ['state' => 'pending', 'wire_id' => (string) Str::uuid()],
            $pine['server_id'] => ['state' => 'approved', 'wire_id' => (string) Str::uuid(), 'scopes' => ['members'], 'decided_by_name' => 'Kim'],
        ];
        $nodes = [$oak['server_id'] => $oak, $pine['server_id'] => $pine];
        $this->mock(MultiplexClient::class, function ($m) use (&$sent, $answers, $nodes) {
            $m->shouldReceive('reach')->andReturnUsing(function (string $serverId, string $method, string $path, array $payload) use (&$sent, $answers, $nodes) {
                $sent[$serverId] = $payload;

                return new ClientResponse(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'server_id' => $serverId, 'public_key' => $nodes[$serverId]['public'], 'name' => $nodes[$serverId]['name'], 'join' => $answers[$serverId],
                ])));
            });
        });
        $peers = app(PeerService::class);

        // The handshake names the body. The other node waits to decide.
        $peers->initiateHandshake(FederationPeer::query()->where('server_id', $oak['server_id'])->firstOrFail(), ['kind' => 'household', 'target_ref' => 'kim@oak.example.test', 'scopes' => ['calendar']], (string) $bo->id);
        $this->assertSame(['household', 'kim@oak.example.test', ['calendar']], [$sent[$oak['server_id']]['join']['kind'], $sent[$oak['server_id']]['join']['target_ref'], $sent[$oak['server_id']]['join']['scopes']]);
        $wire = $answers[$oak['server_id']]['wire_id'];
        $row = DB::table('join_requests')->where('wire_id', $wire)->first();
        $this->assertSame(['outgoing', 'pending', (string) $bo->id], [$row->direction, $row->status, (string) $row->requester_user_id]);
        $this->assertSame(0, DB::table('peer_links')->count());

        // Later the other node sends its signed decision. It lands on the request.
        $this->signed($oak, self::WIRE, ['type' => 'decision', 'wire_id' => $wire, 'decision' => 'approved', 'scopes' => ['calendar'], 'decided_by_name' => 'Kim'])
            ->assertOk()->assertJsonPath('state', 'approved');
        $this->assertSame('active', DB::table('peer_links')->where('wire_id', $wire)->value('status'));

        // A node that accepts at once answers in the handshake, and the link is made at once.
        $peers->initiateHandshake(FederationPeer::query()->where('server_id', $pine['server_id'])->firstOrFail());
        $this->assertSame('community', $sent[$pine['server_id']]['join']['kind']);
        $pineWire = $answers[$pine['server_id']]['wire_id'];
        $this->assertSame('approved', DB::table('join_requests')->where('wire_id', $pineWire)->value('status'));
        $this->assertSame(['members'], json_decode((string) DB::table('peer_links')->where('wire_id', $pineWire)->value('scopes'), true));
    }
}
