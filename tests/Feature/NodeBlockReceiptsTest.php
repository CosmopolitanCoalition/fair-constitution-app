<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\BrokerAuthorizationService;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Federation\TransportService;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\CarriedFilings;
use App\Services\Mesh\FilingAnswers;
use App\Services\Mesh\PeerBlocked;
use App\Services\Mesh\PeerBlocks;
use App\Services\Notifier\Notifier;
use App\Support\InstanceClass;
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
 * Lane node-block-receipts (W-0691, W-0695).
 *
 * This node is "Elm node". Other nodes are simulated: each holds a real Ed25519 key pair and
 * speaks to this node through the real signed-request check. What this node sends out goes
 * through the real FederationClient and lands in a faked HTTP layer. Nothing leaves the machine.
 *
 *   W-0691  a block refuses the next sync, write, join and consent request, also a request signed
 *           before the block; it shows on the mesh health page with who, when, why and the count;
 *           nothing is sent to the blocked node and what waits for it is kept; unblock without the
 *           operator approval of a new key is refused.
 *   W-0695  a carried filing shows carried, then accepted; a refusal gives the inbox notice with
 *           the reason; a retry sends the same reference so nothing is filed twice; an answer with
 *           a wrong signature or an unknown reference changes nothing; the node that holds the
 *           place sends its answer as a signed message, again on a repeat, and files once.
 */
class NodeBlockReceiptsTest extends TestCase
{
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const ANSWER = '/api/federation/filing-answer';

    /** The audit events this node appended. */
    private array $audits = [];

    /** The notifier signals this node raised: [user id, source, title, body]. */
    private array $notices = [];

    /** The statuses the simulated node gives to the next forwarded writes, in order. 200 when empty. */
    private array $writeStatuses = [];

    /** True while the simulated origin node has no filing-answer route: a plain 404 without a state word. */
    private bool $answerRouteMissing = false;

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
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->nullable();
            $t->bigInteger('peer_head_seq')->nullable();
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The places and the record of forwarded writes, in the shape of the baseline schema.
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('authoritative_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('forwarded_writes');
        Schema::create('forwarded_writes', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('origin_server_id');
            $t->string('idempotency_key', 128);
            $t->string('form_id', 64);
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('status', 12)->default('pending');
            $t->bigInteger('audit_seq')->nullable();
            $t->string('result_hash', 128)->nullable();
            $t->string('citation', 255)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->unique(['origin_server_id', 'idempotency_key']);
        });
        foreach (['peer_blocks', 'carried_filings', 'filing_answers', 'peer_refusals', 'replication_holdings', 'replication_parts', 'replication_copies',
            'join_approval_settings', 'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests', 'node_connections',
            'user_two_factor', 'user_identities', 'signin_providers'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2026_12_18_130000_create_replication_tables',
            '2026_12_25_150000_create_node_connections', '2026_12_25_160000_join_approval', '2026_12_26_120000_peer_contact_times',
            '2027_01_05_130000_create_peer_refusals', '2027_01_07_130000_create_peer_blocks_and_carried_filings',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        InstanceClass::override(InstanceClass::PRODUCTION);

        // This node's own services that the approval path also touches. They are not under test here.
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(function (...$args) {
                $this->audits[] = (string) ($args[1] ?? '');

                return new AuditEntry;
            });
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
        $this->mock(Notifier::class, function ($m) {
            $m->shouldReceive('toPerson')->andReturnUsing(function (...$args) {
                $this->notices[] = [(string) $args[0], (string) $args[1], (string) ($args[3] ?? ''), (string) ($args[4] ?? '')];

                return null;
            });
        });
        // The faked HTTP layer of the other nodes. A forwarded write gets the next status in line.
        Http::fake(function (OutgoingRequest $req) {
            if (str_ends_with((string) parse_url($req->url(), PHP_URL_PATH), '/api/federation/write')) {
                $status = array_shift($this->writeStatuses) ?? 200;

                return Http::response($status === 200 ? ['status' => 'executed'] : ['error' => 'down'], $status);
            }
            if ($this->answerRouteMissing && str_ends_with((string) parse_url($req->url(), PHP_URL_PATH), self::ANSWER)) {
                return Http::response(['message' => 'Not Found'], 404);
            }

            return Http::response(['state' => 'recorded'], 200);
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        InstanceClass::flush();
        parent::tearDown();
    }

    // ── The simulated nodes and people ───────────────────────────────────────────────────────

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another node with a real key pair and a linked row here. */
    private function node(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The node sends one signed request here. Options: at (time), secret (another key), v2 and nonce. */
    private function deliver(array $node, string $path, array $body = [], array $opt = []): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = $opt['at'] ?? now()->timestamp;
        $server = ['HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (! empty($opt['v2'])) {
            $nonce = $opt['nonce'] ?? bin2hex(random_bytes(16));
            $audience = app(InstanceIdentityService::class)->serverId();
            $message = PeerSignatureV2::signingString('POST', $path, $at, $nonce, $audience, $raw);
            $server['HTTP_X_FEDERATION_NONCE'] = $nonce;
            $server['HTTP_X_FEDERATION_AUDIENCE'] = $audience;
        } else {
            $message = FederationClient::signingString('POST', $path, $at, $raw);
        }
        $server['HTTP_X_FEDERATION_SIGNATURE'] = sodium_bin2base64(sodium_crypto_sign_detached($message, $opt['secret'] ?? $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: $server, content: $raw);
    }

    /** True when this node signed the outgoing request with its own key, as the receiving node checks it. */
    private function signedByThisNode(OutgoingRequest $req): bool
    {
        $path = (string) parse_url($req->url(), PHP_URL_PATH);
        $message = FederationClient::signingString($req->method(), $path, (int) $req->header('X-Federation-Timestamp')[0], $req->body());
        $identity = app(InstanceIdentityService::class);

        return ($req->header('X-Federation-Server-Id')[0] ?? '') === $identity->serverId()
            && InstanceIdentityService::verify($identity->publicKey(), $message, (string) ($req->header('X-Federation-Signature')[0] ?? ''));
    }

    private function meshData(User $reader): array
    {
        $data = $this->actingAs($reader)->getJson('/settings/mesh-health/data')->assertOk()->json();
        app('auth')->forgetGuards();

        return $data;
    }

    private function nodeRow(array $data, array $node): array
    {
        return collect($data['nodes'])->firstWhere('server_id', $node['server_id']);
    }

    private function block(User $op, array $node, string $reason = 'It sends false records.'): TestResponse
    {
        $r = $this->actingAs($op)->postJson("/settings/mesh-health/{$node['id']}/block", ['reason' => $reason, 'password' => 'pw']);
        app('auth')->forgetGuards();

        return $r;
    }

    /** A place another node holds. */
    private function remotePlace(array $node, string $name = 'Elm Ward'): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'authoritative_server_id' => $node['server_id'], 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The person files a form for a place another node holds. */
    private function carry(User $by, string $place): TestResponse
    {
        $r = $this->actingAs($by)->postJson('/civic/carried-filings', [
            'form_id' => 'F-IND-002',
            'payload' => ['jurisdiction_id' => $place, 'display_name' => 'Ann'],
            // The actor block the person's device signed. The simulated node does not check it here.
            'actor' => ['attestation' => ['id' => (string) Str::uuid(), 'subject_user_id' => (string) $by->id], 'timestamp' => now()->timestamp, 'action_signature' => 'device-signature'],
        ]);
        app('auth')->forgetGuards();

        return $r;
    }

    private function filings(User $by): array
    {
        $r = $this->actingAs($by)->getJson('/civic/carried-filings')->assertOk()->json('filings');
        app('auth')->forgetGuards();

        return $r;
    }

    /** The forwarded writes this node sent, in order. */
    private function sentWrites(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (OutgoingRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/api/federation/write'))->values()->all();
    }

    // ── W-0691 Block a linked node ───────────────────────────────────────────────────────────

    public function test_a_block_refuses_every_kind_of_request_and_shows_on_the_health_page(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $oak = $this->node('Oak node');
        $ash = $this->node('Ash node');
        $this->deliver($oak, '/api/federation/heartbeat')->assertOk();
        $signedBefore = now()->timestamp;

        // Only the operator blocks, and only with the password again.
        $this->actingAs($bo)->postJson("/settings/mesh-health/{$oak['id']}/block", ['reason' => 'No.', 'password' => 'pw'])->assertForbidden();
        app('auth')->forgetGuards();
        $this->actingAs($op)->postJson("/settings/mesh-health/{$oak['id']}/block", ['reason' => 'No.', 'password' => 'wrong'])->assertStatus(422);
        app('auth')->forgetGuards();
        $this->assertFalse(PeerBlocks::blocks($oak['server_id']));
        $this->block($op, $oak)->assertOk()->assertJsonPath('done', 'blocked');
        $this->assertContains('peer.blocked', $this->audits);

        // The next sync, write, join and consent request each get the one answer.
        foreach (['/api/federation/sync', '/api/federation/write', '/api/federation/join-link', '/api/federation/consent-entry'] as $path) {
            $this->deliver($oak, $path, ['type' => 'request'])->assertForbidden()->assertJsonPath('message', PeerBlocks::ANSWER);
        }
        // A request signed before the block is refused too.
        $this->deliver($oak, '/api/federation/heartbeat', [], ['at' => $signedBefore])->assertForbidden();
        $this->assertSame(0, DB::table('join_requests')->count());
        // Another linked node goes on.
        $this->deliver($ash, '/api/federation/heartbeat')->assertOk();

        // The health page shows the block with who, when, why and the refused count, to anyone signed in.
        $data = $this->meshData($bo);
        $row = $this->nodeRow($data, $oak);
        $this->assertSame('Op', $row['block']['by']);
        $this->assertSame('It sends false records.', $row['block']['reason']);
        $this->assertNotNull($row['block']['at']);
        $this->assertSame(5, $row['block']['refused']);
        $this->assertFalse($row['can_unblock'], 'A person who is not the operator gets no button.');
        $this->assertNull($this->nodeRow($data, $ash)['block']);
        $this->assertSame('Oak node', collect($data['refusals'])->firstWhere('reason', 'blocked')['name']);
    }

    public function test_a_block_stops_sends_keeps_what_waits_refuses_queued_requests_and_tells_people(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $oak = $this->node('Oak node');
        // Bo has a link with Oak, and Oak has a join request waiting here.
        $wire = (string) Str::uuid();
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing',
            'kind' => 'person', 'target_label' => 'Kim', 'requester_user_id' => $bo->id, 'requester_name' => 'Bo', 'peer_server_id' => $oak['server_id'],
            'peer_name' => 'Oak node', 'scopes' => json_encode(['calendar']), 'status' => 'active', 'owed' => 'end', 'created_at' => now(), 'updated_at' => now()]);
        $waiting = (string) Str::uuid();
        DB::table('join_requests')->insert(['id' => $waiting, 'wire_id' => (string) Str::uuid(), 'direction' => 'incoming', 'kind' => 'person', 'target_id' => $bo->id,
            'target_label' => 'Bo', 'requester_name' => 'Kim', 'peer_server_id' => $oak['server_id'], 'peer_name' => 'Oak node', 'scopes' => json_encode(['calendar']),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        $this->block($op, $oak)->assertOk();

        // The request that waited is refused, and Oak is not told.
        $this->assertSame('refused', DB::table('join_requests')->where('id', $waiting)->value('status'));
        $this->assertNull(DB::table('join_requests')->where('id', $waiting)->value('owed'));
        // Bo is told what stops working.
        $this->assertCount(1, $this->notices);
        $this->assertSame((string) $bo->id, $this->notices[0][0]);
        $this->assertStringContainsString('Oak node', $this->notices[0][2]);

        // Nothing is signed or sent to Oak. The owed end of the link is kept for later.
        $before = count(Http::recorded());
        $thrown = false;
        try {
            app(FederationClient::class)->post($oak['url'], '/api/federation/join-link', ['type' => 'end']);
        } catch (PeerBlocked) {
            $thrown = true;
        }
        $this->assertTrue($thrown);
        app(JoinLinks::class)->resend(200, $oak['server_id']);
        $this->assertSame($before, count(Http::recorded()));
        $this->assertSame('end', DB::table('peer_links')->where('wire_id', $wire)->value('owed'));
        $waitingKinds = collect($this->nodeRow($this->meshData($bo), $oak)['waiting'])->pluck('kind')->all();
        $this->assertContains('link_end', $waitingKinds);
    }

    public function test_unblock_needs_the_operator_approval_of_a_new_key(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $oak = $this->node('Oak node');
        // The community accepts new members at once. An unblock still waits for an operator.
        $this->actingAs($op)->postJson('/settings/join-approval', ['kind' => 'community', 'target_id' => null, 'mode' => 'open'])->assertOk();
        app('auth')->forgetGuards();
        $this->block($op, $oak)->assertOk();

        // A person who is not the operator cannot ask; the operator asks with the password again.
        $this->actingAs($bo)->postJson("/settings/mesh-health/{$oak['id']}/unblock", ['password' => 'pw'])->assertForbidden();
        app('auth')->forgetGuards();
        $this->actingAs($op)->postJson("/settings/mesh-health/{$oak['id']}/unblock", ['password' => 'wrong'])->assertStatus(422);
        app('auth')->forgetGuards();
        $this->actingAs($op)->postJson("/settings/mesh-health/{$oak['id']}/unblock", ['password' => 'pw'])->assertOk()
            ->assertJsonPath('done', 'unblock_asked');
        app('auth')->forgetGuards();

        // The approval is a community node join with the pinned key, waiting. The block holds.
        $req = DB::table('join_requests')->where('peer_server_id', $oak['server_id'])->where('node_join', true)->first();
        $this->assertNotNull($req);
        $this->assertSame('pending', $req->status);
        $this->assertSame('community', $req->kind);
        $this->assertSame($oak['public'], $req->node_public_key);
        $this->deliver($oak, '/api/federation/heartbeat')->assertForbidden();
        $this->assertTrue($this->nodeRow($this->meshData($bo), $oak)['block']['unblock_waiting']);

        // A person who is not an operator cannot approve it.
        $this->assertNotNull(app(JoinLinks::class)->decide($bo, (string) $req->id, true, null, null));
        $this->deliver($oak, '/api/federation/heartbeat')->assertForbidden();

        // An operator approves it on the links page. The block ends and Oak is heard again.
        $this->assertNull(app(JoinLinks::class)->decide($op, (string) $req->id, true, null, null));
        $this->deliver($oak, '/api/federation/heartbeat')->assertOk();
        $this->assertNull($this->nodeRow($this->meshData($bo), $oak)['block']);
        $this->assertNotNull(DB::table('peer_blocks')->where('server_id', $oak['server_id'])->value('ended_at'));
    }

    // ── W-0695 A receipt for a filing carried to another node ────────────────────────────────

    public function test_a_carried_filing_shows_carried_then_accepted(): void
    {
        $ann = $this->person('ann@example.test');
        $oak = $this->node('Oak node');
        $place = $this->remotePlace($oak);

        $filing = $this->carry($ann, $place)->assertOk()->json('filing');
        $this->assertSame('waiting', $filing['shown']);
        $this->assertSame('Oak node', $filing['node']);
        $this->assertSame('Elm Ward', $filing['place']);
        $this->assertNotNull($filing['carried_at']);

        // The filing went to Oak signed by this node, with the reference as the idempotency key.
        $writes = $this->sentWrites();
        $this->assertCount(1, $writes);
        $this->assertSame($oak['url'].'/api/federation/write', $writes[0]->url());
        $this->assertTrue($this->signedByThisNode($writes[0]));
        $this->assertSame($filing['reference'], $writes[0]['idempotency_key']);
        $this->assertSame(app(InstanceIdentityService::class)->serverId(), $writes[0]['origin_server_id']);

        // Oak answers in a signed message. The receipt moves to accepted.
        $this->deliver($oak, self::ANSWER, ['reference' => $filing['reference'], 'state' => 'accepted'])->assertOk()->assertJsonPath('state', 'recorded');
        $this->assertSame('accepted', $this->filings($ann)[0]['shown']);
        // The same answer again changes nothing; a different answer is refused.
        $this->deliver($oak, self::ANSWER, ['reference' => $filing['reference'], 'state' => 'accepted'])->assertOk()->assertJsonPath('state', 'already');
        $this->deliver($oak, self::ANSWER, ['reference' => $filing['reference'], 'state' => 'refused', 'reason_code' => 'rejected'])->assertStatus(409);
        $this->assertSame('accepted', $this->filings($ann)[0]['shown']);
        $this->assertSame(0, DB::table('mail_messages')->count());
    }

    public function test_a_refusal_gives_an_inbox_notice_with_the_reason(): void
    {
        $ann = $this->person('ann@example.test');
        $oak = $this->node('Oak node');
        $filing = $this->carry($ann, $this->remotePlace($oak))->assertOk()->json('filing');

        $body = ['reference' => $filing['reference'], 'state' => 'refused', 'reason_code' => 'rejected', 'citation' => 'Art. II <b>2</b>'];
        $this->deliver($oak, self::ANSWER, $body)->assertOk();
        $this->deliver($oak, self::ANSWER, $body)->assertOk()->assertJsonPath('state', 'already');

        $shown = $this->filings($ann)[0];
        $this->assertSame('refused', $shown['shown']);
        $this->assertSame('The rules of that place did not allow this filing.', $shown['reason']);
        $this->assertSame('Art. II 2', $shown['citation']);
        // One message in the inbox of Ann's workspace, with the reason in plain words.
        $mail = DB::table('mail_messages')->where('user_id', $ann->id)->get();
        $this->assertCount(1, $mail);
        $this->assertStringContainsString('Oak node', $mail[0]->subject);
        $this->assertStringContainsString('The rules of that place did not allow this filing.', $mail[0]->body);
        $this->assertStringContainsString($filing['reference'], $mail[0]->body);
        $this->assertSame('node', $mail[0]->account);
        $this->assertFalse((bool) $mail[0]->is_read);
        // And one notifier signal.
        $this->assertCount(1, $this->notices);
        $this->assertSame((string) $ann->id, $this->notices[0][0]);
    }

    public function test_a_retry_sends_the_same_reference_and_files_nothing_twice(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $oak = $this->node('Oak node');
        $this->writeStatuses = [503, 200, 200];
        $filing = $this->carry($ann, $this->remotePlace($oak))->assertOk()->json('filing');
        $this->assertSame('not_carried', $filing['shown']);
        $this->assertTrue($filing['can_retry']);

        // Another person cannot send Ann's filing again.
        $this->actingAs($cy)->postJson("/civic/carried-filings/{$filing['id']}/retry")->assertStatus(422);
        app('auth')->forgetGuards();

        $this->actingAs($ann)->postJson("/civic/carried-filings/{$filing['id']}/retry")->assertOk();
        app('auth')->forgetGuards();
        $this->assertSame('waiting', $this->filings($ann)[0]['shown']);
        // While it waits for its answer, it cannot be sent again.
        $this->actingAs($ann)->postJson("/civic/carried-filings/{$filing['id']}/retry")->assertStatus(422);
        app('auth')->forgetGuards();

        // After the set time it shows "no answer yet" and can be sent again.
        $this->travel(CarriedFilings::waitMinutes() + 1)->minutes();
        $this->assertSame('no_answer', $this->filings($ann)[0]['shown']);
        $this->actingAs($ann)->postJson("/civic/carried-filings/{$filing['id']}/retry")->assertOk();
        app('auth')->forgetGuards();

        // Every send carried the same reference and the same body, so the other node files it once.
        $writes = $this->sentWrites();
        $this->assertCount(3, $writes);
        $this->assertSame([$filing['reference']], array_values(array_unique(array_map(fn ($w) => $w['idempotency_key'], $writes))));
        $this->assertSame(1, count(array_unique(array_map(fn ($w) => $w->body(), $writes))));
        $this->assertSame(1, DB::table('carried_filings')->count());

        // A late answer is still taken.
        $this->deliver($oak, self::ANSWER, ['reference' => $filing['reference'], 'state' => 'accepted'])->assertOk();
        $this->assertSame('accepted', $this->filings($ann)[0]['shown']);
        $this->actingAs($ann)->postJson("/civic/carried-filings/{$filing['id']}/retry")->assertStatus(422);
    }

    public function test_an_answer_with_a_wrong_signature_or_an_unknown_reference_changes_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $oak = $this->node('Oak node');
        $ash = $this->node('Ash node');
        $filing = $this->carry($ann, $this->remotePlace($oak))->assertOk()->json('filing');
        $accept = ['reference' => $filing['reference'], 'state' => 'accepted'];

        // A wrong signature, an unknown reference, and an answer from a node the filing did not go to.
        $this->deliver($oak, self::ANSWER, $accept, ['secret' => $ash['secret']])->assertUnauthorized();
        $this->deliver($oak, self::ANSWER, ['reference' => (string) Str::uuid(), 'state' => 'accepted'])->assertNotFound();
        $this->deliver($ash, self::ANSWER, $accept)->assertNotFound();
        $this->deliver($oak, self::ANSWER, ['reference' => 'not-a-reference', 'state' => 'accepted'])->assertStatus(422);
        $this->assertSame('waiting', $this->filings($ann)[0]['shown']);
        $this->assertSame(0, (int) DB::table('carried_filings')->value('answers'));
        // One record row for each node that sent an answer for a filing it does not hold.
        $refused = DB::table('peer_refusals')->where('reason', 'refused_entry')->where('detail', 'answer for an unknown filing reference')->get();
        $this->assertEqualsCanonicalizing([$oak['server_id'], $ash['server_id']], $refused->pluck('server_id')->all());
        $this->assertGreaterThan(0, DB::table('peer_refusals')->where('reason', 'bad_signature')->count());

        // A replayed answer in the second signed form is refused at the door.
        $nonce = bin2hex(random_bytes(16));
        $this->deliver($oak, self::ANSWER, $accept, ['v2' => true, 'nonce' => $nonce])->assertOk();
        $this->deliver($oak, self::ANSWER, $accept, ['v2' => true, 'nonce' => $nonce])->assertUnauthorized();

        // A blocked node's answer is refused with the one answer.
        $op = $this->person('op@example.test', true);
        $this->block($op, $oak)->assertOk();
        $this->deliver($oak, self::ANSWER, $accept)->assertForbidden();
    }

    public function test_the_node_that_holds_the_place_answers_in_a_signed_message_and_files_once(): void
    {
        $oak = $this->node('Oak node');
        $pine = $this->node('Pine node');
        $here = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $here, 'name' => 'Ash Ward', 'authoritative_server_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        $reference = (string) Str::uuid();
        // Oak's filing was filed here once before; its outcome is recorded under its reference.
        DB::table('forwarded_writes')->insert(['id' => (string) Str::uuid(), 'origin_server_id' => $oak['server_id'], 'idempotency_key' => $reference,
            'form_id' => 'F-IND-002', 'jurisdiction_id' => $here, 'status' => 'executed', 'audit_seq' => 7, 'result_hash' => 'h', 'created_at' => now(), 'updated_at' => now()]);
        $envelope = ['form_id' => 'F-IND-002', 'payload' => ['jurisdiction_id' => $here], 'actor' => null, 'origin_server_id' => $oak['server_id'], 'idempotency_key' => $reference];

        // Oak sends it again (a retry). The recorded outcome is returned; nothing is filed twice.
        // The answer is sent after each response. The resend afterwards finds nothing left owed.
        $this->deliver($oak, '/api/federation/write', $envelope)->assertOk()->assertJsonPath('status', 'executed');
        app(FilingAnswers::class)->deliverOwed();
        $this->deliver($oak, '/api/federation/write', $envelope)->assertOk();
        app(FilingAnswers::class)->deliverOwed();
        $this->assertSame(1, DB::table('forwarded_writes')->count());

        // The answer went to Oak as a signed message, once for each send, and is no longer owed.
        $answers = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_ends_with($r->url(), self::ANSWER))->values();
        $this->assertCount(2, $answers);
        $this->assertSame($oak['url'].self::ANSWER, $answers[0]->url());
        $this->assertTrue($this->signedByThisNode($answers[0]));
        $this->assertSame(['reference' => $reference, 'state' => 'accepted', 'reason_code' => null, 'citation' => null], $answers[0]->data());
        $this->assertSame(1, DB::table('filing_answers')->count());
        $this->assertFalse((bool) DB::table('filing_answers')->value('owed'));

        // A filing for a place this node does not hold is refused, and the refusal is answered too.
        $elsewhere = $this->remotePlace($pine, 'Pine Ward');
        $other = (string) Str::uuid();
        $this->deliver($oak, '/api/federation/write', ['payload' => ['jurisdiction_id' => $elsewhere], 'idempotency_key' => $other] + $envelope)->assertStatus(421);
        app(FilingAnswers::class)->deliverOwed();
        $refusal = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_ends_with($r->url(), self::ANSWER) && $r['reference'] === $other)->first();
        $this->assertNotNull($refusal);
        $this->assertSame('refused', $refusal['state']);
        $this->assertSame('misdirected', $refusal['reason_code']);
    }

    public function test_an_answer_stays_owed_when_the_origin_has_no_answer_route(): void
    {
        $oak = $this->node('Oak node');
        $here = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $here, 'name' => 'Ash Ward', 'authoritative_server_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        $reference = (string) Str::uuid();
        DB::table('forwarded_writes')->insert(['id' => (string) Str::uuid(), 'origin_server_id' => $oak['server_id'], 'idempotency_key' => $reference,
            'form_id' => 'F-IND-002', 'jurisdiction_id' => $here, 'status' => 'executed', 'audit_seq' => 7, 'result_hash' => 'h', 'created_at' => now(), 'updated_at' => now()]);
        $envelope = ['form_id' => 'F-IND-002', 'payload' => ['jurisdiction_id' => $here], 'actor' => null, 'origin_server_id' => $oak['server_id'], 'idempotency_key' => $reference];

        // An origin node without the answer route answers a plain 404. The answer stays owed.
        $this->answerRouteMissing = true;
        $this->deliver($oak, '/api/federation/write', $envelope)->assertOk();
        app(FilingAnswers::class)->deliverOwed();
        $this->assertTrue((bool) DB::table('filing_answers')->value('owed'));

        // Once that node has the route, the next resend delivers it.
        $this->answerRouteMissing = false;
        $this->assertSame(1, app(FilingAnswers::class)->deliverOwed());
        $this->assertFalse((bool) DB::table('filing_answers')->value('owed'));
    }

    public function test_a_filing_signed_for_another_person_is_not_carried(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $oak = $this->node('Oak node');
        $r = $this->actingAs($cy)->postJson('/civic/carried-filings', [
            'form_id' => 'F-IND-002',
            'payload' => ['jurisdiction_id' => $this->remotePlace($oak), 'display_name' => 'Ann'],
            'actor' => ['attestation' => ['id' => (string) Str::uuid(), 'subject_user_id' => (string) $ann->id], 'timestamp' => now()->timestamp, 'action_signature' => 'device-signature'],
        ]);
        $r->assertStatus(422);
        $this->assertSame(0, DB::table('carried_filings')->count());
        $this->assertSame([], $this->sentWrites());
    }
}

