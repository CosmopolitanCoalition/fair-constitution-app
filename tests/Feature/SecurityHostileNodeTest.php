<?php

namespace Tests\Feature;

use App\Domain\Engine\AttestedForwardedActor;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\FederationPeer;
use App\Models\StandingAttestation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\BrokerAuthorizationService;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\FederationSyncService;
use App\Services\Federation\ForwardedWriteRefused;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Federation\TransportService;
use App\Services\Identity\ActorIdentityService;
use App\Services\Identity\AttestationService;
use App\Services\Identity\AttestedActorContext;
use App\Services\Node\SelfAddress;
use App\Services\Replication\ReplicationOwner;
use App\Services\Replication\ReplicationTransport;
use App\Support\InstanceClass;
use Carbon\CarbonImmutable;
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
 * W-0658 (lane sec-hostile-node) - a hostile linked node.
 *
 * Other nodes are simulated: each holds a real Ed25519 key pair. A LINKED node has an approved row
 * here; a stranger has none. Each test makes an attempt a hostile node could make and checks the
 * refusal, its record, and that the record shows on the mesh health page:
 *
 *   1. every entry point of the peer channel refuses a node that is not linked;
 *   2. forged entries: a body changed after signing, a signature by another key, a claim to speak
 *      for a third node, an entry for a request the sender has no part in, a forwarded write that
 *      names another origin, a sync tail with a broken hash chain;
 *   3. replays: the same signed message again changes nothing; a stale time is refused; in the
 *      second signed form a used nonce and a request for another node are refused;
 *   4. a false answer to a proof question about a kept copy;
 *   5. bad bodies: too large, too deep, a wrong type in each field, an address of this machine in
 *      a field, HTML in a name;
 *   6. an attestation by a linked node for a person of this node is refused; a person from another
 *      node gets no operator flag; a grant by a node that is not linked now is refused;
 *   7. a node that was ended or removed is refused at once, also with requests signed before;
 *   8. a flood from one node is limited, and other nodes and local pages go on;
 *   9. a new key for a linked node is never accepted by the "accept at once" setting.
 *
 * Runs on the sqlite fixture connection. Nothing leaves the machine: outgoing calls are a faked
 * client. This node's own transport, capability, broker and audit services are stand-ins.
 */
class SecurityHostileNodeTest extends TestCase
{
    /**
     * Every entry point of the peer channel, as read from routes/federation.php and the reach
     * resolver: method, path, the signature mode, and what guards it beyond the signature.
     */
    private const ENTRY_POINTS = [
        ['GET', '/api/federation/identity', 'public', 'Our public identity. Open by design. Changes nothing.'],
        ['POST', '/api/federation/handshake', 'tofu', 'Key in the body. A new node or a new key waits for approval (JoinApproval).'],
        ['POST', '/api/federation/heartbeat', 'pinned', 'Liveness. Writes one time on the node row.'],
        ['GET', '/api/federation/audit-tail', 'pinned', 'Paged, server-capped read of the public tail.'],
        ['GET', '/api/federation/foundation/page', 'pinned', 'Paged read of the map foundation tables on an allow list.'],
        ['POST', '/api/federation/sync', 'pinned', 'Tail signature, schema and constitutional version, hash chain, authority per record.'],
        ['GET', '/api/federation/checkpoint', 'pinned', 'Latest signed head.'],
        ['POST', '/api/federation/flip', 'pinned', 'Authority flip manifest. Governed flow.'],
        ['POST', '/api/federation/flip/operational', 'pinned', 'Sealed keys, opened only by this node, fail closed.'],
        ['POST', '/api/federation/adopt', 'tofu', 'Join key adoption.'],
        ['POST', '/api/federation/write', 'pinned', 'Forwarded write: origin is the sender, authority here, attested actor homed at the issuer.'],
        ['POST', '/api/federation/operator/announce', 'pinned', 'Operator bindings checked against the binding server key.'],
        ['POST', '/api/federation/request-read-write', 'pinned', 'Recorded as an intake only.'],
        ['POST', '/api/federation/upgrade/consent', 'pinned', 'Standing checked by the service.'],
        ['POST', '/api/federation/cert-request', 'pinned', 'Broker authorization from gossiped facts.'],
        ['POST', '/api/federation/cert-grant', 'pinned', 'Grant checked against the authority key.'],
        ['POST', '/api/federation/role-grant', 'pinned', 'Grant checked against a linked authority key and addressed to this node.'],
        ['POST', '/api/federation/voice/token', 'pinned', 'Attestation by a linked issuer, device signature, single-use nonce.'],
        ['POST', '/api/federation/broker/credential-share', 'pinned', 'Opt-in per domain, sealed to this node.'],
        ['GET', '/api/federation/geodata/manifest', 'pinned', 'Signed manifest read.'],
        ['GET', '/api/federation/geodata/seed/page', 'pinned', 'Byte pages of the seed.'],
        ['POST', '/api/federation/join-link', 'pinned', 'Only the node a request was sent to decides it. Twice changes nothing.'],
        ['POST', '/api/federation/node-connect', 'tofu', 'Key in the body, checked against the stored key. Throttled.'],
        ['POST', '/api/federation/direct-message', 'pinned', 'Under an approved link. Twice changes nothing.'],
        ['POST', '/api/federation/consent-entry', 'pinned', 'Signed entry under a link. Twice changes nothing.'],
        ['GET', '/api/federation/linked-shares', 'pinned', 'Each item passes GrantedRead at read time. Throttled.'],
        ['GET', '/api/federation/linked-shares/file', 'pinned', 'Each file passes GrantedRead at read time. Throttled.'],
        ['POST', '/api/federation/replication', 'pinned', 'Sealed parts this node cannot open.'],
        ['GET', '/api/federation/node-read', 'pinned', 'Public summaries only. Throttled.'],
        ['GET', '/api/federation/post-reach', 'pinned', 'Posts offered under a link. Throttled.'],
        ['GET', '/api/federation/post-reach/file', 'pinned', 'Files of posts offered under a link. Throttled.'],
        ['POST', '/api/federation/relay', 'pinned', 'Relay over an approved link.'],
        ['POST', '/api/federation/private-network', 'pinned', 'Private network over an approved link. The join key is sealed to the box that asks. Throttled.'],
        // W-0508.
        ['POST', '/api/federation/hosted-inbox', 'pinned', 'Community link and a place below this one. Each request about an inbox is signed with the key of the person. Mail is sealed. Throttled.'],
        ['POST', '/api/federation/assistant-relay', 'pinned', 'Model calls under a shared key, with limits. Throttled.'],
        ['POST', '/api/federation/reach-notice', 'pinned', 'Signed reach document; the address moves only where SelfAddress::mayMove allows.'],
        // Lane S2 (wn-reach-check).
        ['POST', '/api/federation/reach-probe', 'pinned', 'Tries only the caller\'s own public address, only ports 80 and 443, only the open check path. Throttled.'],
        ['POST', '/api/federation/household-vote', 'pinned', 'Household proposals for members of this node. Throttled.'],
        ['POST', '/api/federation/resource-offer', 'pinned', 'Offers under a link. Twice changes nothing. Throttled.'],
        // Lane profile-card (W-0679).
        ['POST', '/api/federation/contact-exchange', 'pinned', 'Contact exchange under an approved person link. Handles sealed to this node, numbered, taken once. Throttled.'],
        // Lane credential-homes (W-0681).
        ['POST', '/api/federation/credential-home', 'pinned', 'Sealed owner key and credentials under a person link to the same account. Message id taken once. Throttled.'],
        // Lane node-block-receipts (W-0695).
        ['POST', '/api/federation/filing-answer', 'pinned', 'Answer to a filing this node carried: only from the node it went to, for a reference this node gave. Twice changes nothing. Throttled.'],
        // Lane shared-economy (W-0704): payments and the shared ledger read. SharedEconomyTest covers each refusal.
        ['POST', '/api/federation/shared-ledger', 'pinned', 'One payment under a link with the economy grant. The entry id is the key: twice posts once. Throttled.'],
        ['GET', '/api/federation/shared-ledger', 'pinned', 'Shared entries and one balance, under a link with the economy grant. Bounded pages. Throttled.'],
        // Lane media-copies (W-0754): post media copies. Each checks the link and the reader now. Throttled.
        ['GET', '/api/federation/post-media/permit', 'pinned', 'A sealed yes for one reader of one file, checked now under the link. Throttled.'],
        ['GET', '/api/federation/post-media/range', 'pinned', 'Bytes of one file for one reader, checked now under the link. Throttled.'],
        ['GET', '/api/federation/post-media/check', 'pinned', 'Which kept files are still offered under the link. Throttled.'],
        ['POST', '/api/federation/post-media/notice', 'pinned', 'Remove copies; only from the source node of the copies under an active link. Twice changes nothing. Throttled.'],
        // Lane node-watch-copies (W-0742, W-0668).
        ['POST', '/api/federation/node-watch', 'pinned', 'A watch ask under an approved link; decisions and ends only from the other side. Twice changes nothing. Throttled.'],
        ['GET', '/api/federation/node-watch/check', 'pinned', 'Answers only the node that watches under this wire id. Throttled.'],
        ['POST', '/api/federation/node-copy', 'pinned', 'Sealed chunks this node cannot open, under a link that allows storage, in the space the operator set. Throttled.'],
        // Lane home-shares (W-0723): calendar and task sync between two nodes of one person.
        ['POST', '/api/federation/own-sync', 'pinned', 'Person link and sync grant for the exact store. Bounded items. Twice changes nothing. Throttled.'],
        // Lane satellite-node (W-0726): the voice relay of a satellite node of the same person.
        ['POST', '/api/federation/voice-relay', 'pinned', 'Own-box person link and the grant to call the assistant. Bounded audio and text. Throttled.'],
        // Lane main-media: a satellite lists and plays the owner's own media library.
        ['POST', '/api/federation/main-media', 'pinned', 'Own-box person link and the grant to read the media library. Only the link person\'s folder; paths outside it refused. Throttled.'],
        // Work row W-0544: the stream repeater.
        ['POST', '/api/federation/repeater', 'pinned', 'A stream starts only under a permission the owner gave to that box, within its places and streams. Sealed addresses, never of this box itself. Withdrawn at any moment. Throttled.'],
        // Work row W-0545: a co-host of another box broadcasts a room of this box.
        ['POST', '/api/federation/cohost', 'pinned', 'Only the requests of the box the signature names. A broadcast is listed only after the host of the room allowed it; a refusal holds under a new ref. No stream key or address is taken. Bounded lists. Throttled.'],
        // lane authority-handover (W-0690)
        ['POST', '/api/federation/authority-handover', 'pinned', 'One place under a community link. Twice changes nothing. Throttled.'],
        // Lane mapserve (W-0794): the map baseline files. Read only.
        ['GET', '/api/federation/baseline/list', 'pinned', 'The signed list of the map baseline files. Read only. Throttled.'],
        ['GET', '/api/federation/baseline/file', 'pinned', 'Byte pages of one file named in the manifest; any other name is refused. Read only. Throttled.'],
        ['GET', '/.well-known/cga-reach', 'none', 'The signed reach document of this node, and the resolver. Read only.'],
    ];

    private const JOIN_WIRE = '/api/federation/join-link';

    private const HEARTBEAT = '/api/federation/heartbeat';

    private const HANDSHAKE = '/api/federation/handshake';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** The transports the handshake passed on to the transport service, per node. */
    private array $learnedTransports = [];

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
        // The attestation revocation list and the sync ledger, in the shape of the baseline schema.
        Schema::dropIfExists('attestation_revocations');
        Schema::create('attestation_revocations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('attestation_id');
            $t->uuid('issuer_server_id');
            $t->string('reason', 48)->nullable();
            $t->timestampTz('revoked_at');
            $t->text('signature');
            $t->uuid('source_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('sync_log');
        Schema::create('sync_log', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('peer_id')->nullable();
            $t->string('direction', 8);
            $t->string('payload_hash', 64);
            $t->string('peer_head_hash', 64)->nullable();
            $t->bigInteger('from_seq')->nullable();
            $t->bigInteger('to_seq')->nullable();
            $t->string('result', 32);
            $t->bigInteger('audit_seq')->nullable();
            $t->text('detail')->nullable();
            $t->timestampTz('created_at')->nullable();
            $t->bigInteger('seq')->nullable();
        });
        foreach (['peer_refusals', 'replication_holdings', 'replication_parts', 'replication_copies', 'join_approval_settings', 'consent_grants', 'consent_entries',
            'join_link_events', 'peer_links', 'join_requests', 'node_connections'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2026_12_18_130000_create_replication_tables',
            '2026_12_25_150000_create_node_connections', '2026_12_25_160000_join_approval', '2026_12_26_120000_peer_contact_times',
            '2027_01_05_130000_create_peer_refusals',
        ] as $m) {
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
            $m->shouldReceive('recordPeerTransports')->andReturnUsing(function (string $serverId, array $endpoints) {
                $this->learnedTransports[$serverId] = $endpoints;
            });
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
        Http::fake(['*' => Http::response(['state' => 'pending'], 200)]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        InstanceClass::flush();
        app(AttestedActorContext::class)->clear();
        parent::tearDown();
    }

    // ── The simulated nodes ──────────────────────────────────────────────────────────────────

    private function person(string $email, bool $operator = false, ?string $home = null): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'home_server_id' => $home, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another node with a real key pair. With a status it also has a row here; trust_established is linked. */
    private function node(string $name, ?string $status = 'trust_established'): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        if ($status !== null) {
            DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
                'public_key' => $node['public'], 'status' => $status, 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $node;
    }

    /** A detached signature of $message by the node's secret key, as the peer channel encodes it. */
    private function signBy(string $secret, string $message): string
    {
        return sodium_bin2base64(sodium_crypto_sign_detached($message, $secret), SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    /**
     * The node sends one signed request to this node. Options: method, at (time), sign_raw (the
     * bytes signed, to forge a body changed after signing), secret (another key), as (the server id
     * in the header), v2 with nonce and audience.
     */
    private function deliver(array $node, string $path, mixed $body = [], array $opt = []): TestResponse
    {
        $method = $opt['method'] ?? 'POST';
        $raw = $method === 'GET' ? '' : (is_string($body) ? $body : (string) json_encode($body, self::JSON));
        $at = $opt['at'] ?? now()->timestamp;
        $signed = $opt['sign_raw'] ?? $raw;
        $server = [
            'HTTP_X_FEDERATION_SERVER_ID' => $opt['as'] ?? $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ];
        if (! empty($opt['v2'])) {
            $nonce = $opt['nonce'] ?? bin2hex(random_bytes(16));
            $audience = $opt['audience'] ?? $this->ownServerId();
            $message = PeerSignatureV2::signingString($method, $path, $at, $nonce, $audience, $signed);
            $server['HTTP_X_FEDERATION_NONCE'] = $nonce;
            $server['HTTP_X_FEDERATION_AUDIENCE'] = $audience;
        } else {
            $message = FederationClient::signingString($method, $path, $at, $signed);
        }
        $server['HTTP_X_FEDERATION_SIGNATURE'] = $this->signBy($opt['secret'] ?? $node['secret'], $message);

        return $this->call($method, $path, server: $server, content: $method === 'GET' ? null : $raw);
    }

    private function ownServerId(): string
    {
        return app(InstanceIdentityService::class)->serverId();
    }

    /** The refusal rows with this reason. */
    private function refusals(string $reason): \Illuminate\Support\Collection
    {
        return DB::table('peer_refusals')->where('reason', $reason)->get();
    }

    /** The refusals the mesh health page shows to a person signed in here. */
    private function pageRefusals(User $reader): array
    {
        $data = $this->actingAs($reader)->getJson('/settings/mesh-health/data')->assertOk()->json();
        app('auth')->forgetGuards();

        return $data['refusals'] ?? [];
    }

    /** A join request from a node to a person of this node. */
    private function requestFor(string $email, string $wire, array $extra = []): array
    {
        return array_merge(['type' => 'request', 'wire_id' => $wire, 'kind' => 'person', 'target_ref' => $email, 'scopes' => ['calendar'], 'requester_name' => 'Kim'], $extra);
    }

    // ── 1. Every entry point ─────────────────────────────────────────────────────────────────

    public function test_every_entry_point_is_listed_and_refuses_a_node_that_is_not_linked(): void
    {
        $routes = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = '/'.ltrim($route->uri(), '/');
            $mode = null;
            foreach ($route->middleware() as $m) {
                if (is_string($m) && str_starts_with($m, 'federation.signed')) {
                    $mode = str_contains($m, ':') ? substr($m, strpos($m, ':') + 1) : 'pinned';
                }
            }
            if (str_starts_with($uri, '/api/federation/') && $mode !== null) {
                $routes[] = ['method' => in_array('POST', $route->methods(), true) ? 'POST' : 'GET', 'uri' => $uri, 'mode' => $mode];
            }
        }

        // The list in this file names every route it was written from, with the same mode.
        $byUri = [];
        foreach ($routes as $r) {
            $byUri[$r['method'].' '.$r['uri']] = $r['mode'];
        }
        foreach (self::ENTRY_POINTS as [$method, $path, $mode]) {
            if ($mode === 'none') {
                continue;
            }
            $this->assertArrayHasKey("$method $path", $byUri, "The entry point $method $path is no longer a route.");
            $this->assertSame($mode, $byUri["$method $path"], "The entry point $method $path changed its mode.");
        }

        // Every signed route, listed or added later, refuses a node that is not linked.
        $stranger = $this->node('Stranger node', null);
        $waiting = $this->node('Waiting node', 'handshake');
        $signed = 0;
        foreach ($routes as $r) {
            if ($r['mode'] === 'public') {
                continue;
            }
            $signed++;
            $body = $r['method'] === 'GET' ? [] : ['type' => 'request'];
            $this->deliver($stranger, $r['uri'], $body, ['method' => $r['method']])->assertUnauthorized();
            if ($r['mode'] === 'pinned') {
                $this->deliver($waiting, $r['uri'], $body, ['method' => $r['method']])->assertUnauthorized();
            }
        }
        $this->assertGreaterThan(30, $signed);
        // Each refusal is recorded. A stranger is not a known node, so its rows name no node.
        $this->assertGreaterThan(0, $this->refusals('unknown_node')->count());
        $this->assertNull($this->refusals('unknown_node')->first()->server_id);
        $this->assertGreaterThan(0, $this->refusals('not_linked')->where('server_id', $waiting['server_id'])->count());
        $this->assertGreaterThan(0, $this->refusals('bad_signature')->count(), 'A first contact with no key in its body is refused as a bad signature.');
    }

    // ── 2. Forged entries ────────────────────────────────────────────────────────────────────

    public function test_forged_entries_are_refused_recorded_and_shown(): void
    {
        $oak = $this->node('Oak node');
        $ash = $this->node('Ash node');
        $pine = $this->node('Pine node', null);
        $bo = $this->person('bo@example.test');

        // A body changed after signing.
        $wire = (string) Str::uuid();
        $this->deliver($oak, self::JOIN_WIRE, $this->requestFor('bo@example.test', $wire), ['sign_raw' => (string) json_encode($this->requestFor('bo@example.test', (string) Str::uuid()), self::JSON)])
            ->assertUnauthorized();
        $this->assertSame(0, DB::table('join_requests')->count());

        // A signature by another key under Oak's name.
        $this->deliver($oak, self::HEARTBEAT, [], ['secret' => $pine['secret']])->assertUnauthorized();
        // Oak signs with its own key and claims to be Ash.
        $this->deliver($oak, self::HEARTBEAT, [], ['as' => $ash['server_id']])->assertUnauthorized();
        // One row per node and path: the changed body (join link) and the other key (heartbeat) for Oak.
        $this->assertSame(2, $this->refusals('bad_signature')->where('server_id', $oak['server_id'])->count());
        $this->assertSame(1, $this->refusals('bad_signature')->where('server_id', $ash['server_id'])->count());

        // An entry for a request Oak has no part in: Bo asked Ash, and Oak sends the decision.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $ash['id'], 'target' => 'kim@ash.example.test', 'scopes' => ['calendar']])->assertOk();
        app('auth')->forgetGuards();
        $asked = DB::table('join_requests')->where('direction', 'outgoing')->first();
        $this->deliver($oak, self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $asked->wire_id, 'decision' => 'approved', 'scopes' => ['calendar'], 'decided_by_name' => 'Kim'])
            ->assertNotFound();
        $this->assertSame('pending', DB::table('join_requests')->where('id', $asked->id)->value('status'));
        $this->assertSame(0, DB::table('peer_links')->count());
        // The node the request went to decides it.
        $this->deliver($ash, self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $asked->wire_id, 'decision' => 'approved', 'scopes' => ['calendar'], 'decided_by_name' => 'Kim'])->assertOk();
        $this->assertSame('approved', DB::table('join_requests')->where('id', $asked->id)->value('status'));

        // A forwarded write that names Ash as its origin is refused before anything is read or filed.
        $this->deliver($oak, '/api/federation/write', ['form_id' => 'F-LEG-003', 'payload' => ['note' => 'x'], 'origin_server_id' => $ash['server_id'], 'idempotency_key' => 'k-1'])
            ->assertForbidden()->assertJsonPath('error', 'origin_is_not_the_sender');
        $this->assertSame(1, $this->refusals('refused_entry')->where('server_id', $oak['server_id'])->where('path', 'api/federation/write')->count());

        // A sync tail with a valid tail signature and a broken hash chain.
        $payload = ['kind' => 'test', 'n' => 1];
        $first = ['seq' => 1, 'prev_hash' => str_repeat('0', 64), 'payload' => $payload];
        $first['hash'] = AuditService::chainHash($first['prev_hash'], AuditService::canonicalJson($payload));
        $second = ['seq' => 2, 'prev_hash' => $first['hash'], 'payload' => ['kind' => 'test', 'n' => 2], 'hash' => str_repeat('f', 64)];
        $tail = ['schema_version' => (string) config('cga.schema_version', '1'), 'from_seq' => 1, 'to_seq' => 2, 'head_hash' => $second['hash'],
            'entries' => [$first, $second], 'records' => []];
        $tail['signature'] = $this->signBy($oak['secret'], FederationSyncService::tailCanonical($tail));
        $this->deliver($oak, '/api/federation/sync', $tail)->assertOk()->assertJsonPath('result', 'rejected_tamper');
        $this->assertSame(1, DB::table('sync_log')->where('result', 'rejected_tamper')->count());
        $this->assertSame('chain_recompute_failed', $this->refusals('sync_rejected')->first()->detail);

        // The mesh health page shows each refusal with the node, the time and the reason.
        $shown = $this->pageRefusals($bo);
        $reasons = array_column($shown, 'reason');
        foreach (['bad_signature', 'refused_entry', 'sync_rejected'] as $reason) {
            $this->assertContains($reason, $reasons);
        }
        $sync = collect($shown)->firstWhere('reason', 'sync_rejected');
        $this->assertSame('Oak node', $sync['name']);
        $this->assertNotNull($sync['last_at']);
    }

    // ── 3. Replays ───────────────────────────────────────────────────────────────────────────

    public function test_a_replayed_delivery_changes_nothing_and_a_stale_one_is_refused(): void
    {
        $oak = $this->node('Oak node');
        $this->person('bo@example.test');

        // The same signed message twice: one request, the same answer.
        $at = now()->timestamp;
        $wire = (string) Str::uuid();
        $this->deliver($oak, self::JOIN_WIRE, $this->requestFor('bo@example.test', $wire), ['at' => $at])->assertOk()->assertJsonPath('state', 'pending');
        $this->deliver($oak, self::JOIN_WIRE, $this->requestFor('bo@example.test', $wire), ['at' => $at])->assertOk()->assertJsonPath('state', 'pending');
        $this->assertSame(1, DB::table('join_requests')->count());

        // An old message, and one dated ahead, are refused.
        $old = $this->requestFor('bo@example.test', (string) Str::uuid());
        $this->deliver($oak, self::JOIN_WIRE, $old, ['at' => now()->timestamp - 3600])->assertUnauthorized();
        $this->deliver($oak, self::JOIN_WIRE, $old, ['at' => now()->timestamp + 3600])->assertUnauthorized();
        $this->assertSame(1, DB::table('join_requests')->count());
        $this->assertSame(1, $this->refusals('stale_time')->where('server_id', $oak['server_id'])->count());
        $this->assertSame(2, (int) $this->refusals('stale_time')->first()->count);

        // The second signed form: a nonce is taken once, and a request for another node is refused.
        $nonce = bin2hex(random_bytes(16));
        $this->deliver($oak, self::HEARTBEAT, [], ['v2' => true, 'nonce' => $nonce, 'at' => $at])->assertOk();
        $this->deliver($oak, self::HEARTBEAT, [], ['v2' => true, 'nonce' => $nonce, 'at' => $at])->assertUnauthorized();
        $this->assertSame(1, $this->refusals('replayed')->count());
        $this->deliver($oak, self::HEARTBEAT, [], ['v2' => true, 'audience' => (string) Str::uuid()])->assertUnauthorized();
        $this->assertSame(1, $this->refusals('wrong_audience')->count());
        $this->deliver($oak, self::HEARTBEAT, [], ['v2' => true, 'nonce' => 'short'])->assertUnauthorized();
        // A second-form signature cannot be passed off as a first-form one.
        $this->deliver($oak, self::HEARTBEAT, [], ['v2' => true])->assertOk();

        // When the operator requires the second form, a first-form request is refused.
        config(['cga.federation_require_v2' => true]);
        $this->deliver($oak, self::HEARTBEAT)->assertUnauthorized();
        $this->assertSame(1, $this->refusals('old_signature')->count());
        $this->deliver($oak, self::HEARTBEAT, [], ['v2' => true])->assertOk();

        // This node sends the second form when it is switched on: a fresh nonce and the receiver named.
        config(['cga.federation_sign_v2' => true]);
        app(FederationClient::class)->post($oak['url'], self::HEARTBEAT, ['ping' => 1]);
        $own = app(InstanceIdentityService::class);
        Http::assertSent(function (OutgoingRequest $r) use ($oak, $own) {
            if ($r->url() !== $oak['url'].self::HEARTBEAT || ! $r->hasHeader(PeerSignatureV2::NONCE_HEADER)) {
                return false;
            }
            $nonce = (string) $r->header(PeerSignatureV2::NONCE_HEADER)[0];
            $audience = (string) $r->header(PeerSignatureV2::AUDIENCE_HEADER)[0];
            $message = PeerSignatureV2::signingString('POST', self::HEARTBEAT, (int) $r->header('X-Federation-Timestamp')[0], $nonce, $audience, $r->body());

            return $audience === $oak['server_id'] && PeerSignatureV2::wellFormedNonce($nonce)
                && InstanceIdentityService::verify($own->publicKey(), $message, (string) $r->header('X-Federation-Signature')[0]);
        });
    }

    // ── 4. A false answer to a proof question ────────────────────────────────────────────────

    public function test_a_false_answer_to_a_proof_question_is_refused_recorded_and_shown(): void
    {
        $oak = $this->node('Oak node');
        $ann = $this->person('ann@example.test');
        $copyId = (string) Str::uuid();
        DB::table('replication_copies')->insert([
            'id' => $copyId, 'owner_type' => 'person', 'owner_id' => (string) $ann->id, 'created_by_user_id' => (string) $ann->id, 'store' => 'notes',
            'link_id' => (string) Str::uuid(), 'link_wire_id' => (string) Str::uuid(), 'holder_server_id' => $oak['server_id'], 'holder_name' => 'Oak node',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Two held parts, each with one proof question and its true answer.
        $truth = [];
        foreach ([1, 2] as $seq) {
            $partId = (string) Str::uuid();
            $truth[$partId] = hash('sha256', "answer-$seq");
            DB::table('replication_parts')->insert([
                'id' => $partId, 'copy_id' => $copyId, 'unit' => 'personal_notes', 'seq' => $seq, 'plain_sha' => str_repeat('a', 64), 'cipher_sha' => str_repeat('b', 64),
                'bytes' => 100, 'key_version' => 1, 'state' => 'held', 'proofs' => json_encode([[bin2hex(random_bytes(8)), 0, 16, $truth[$partId]]]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $lying = array_key_first($truth);
        // The holder answers the first question falsely and the second one truly.
        $this->app->instance(ReplicationTransport::class, new class($truth, $lying) implements ReplicationTransport
        {
            public function __construct(private array $truth, private string $lying) {}

            public function send(string $serverId, array $message): ?array
            {
                $part = (string) ($message['part'] ?? '');

                return ['state' => 'proof', 'hash' => $part === $this->lying ? str_repeat('0', 64) : ($this->truth[$part] ?? '')];
            }
        });

        $round = app(ReplicationOwner::class)->prove($copyId, 10);
        $this->assertSame([2, 1, 1], [$round['asked'], $round['good'], $round['bad']]);
        $this->assertSame('bad', DB::table('replication_parts')->where('id', $lying)->value('state'));
        $refused = $this->refusals('false_proof');
        $this->assertCount(1, $refused);
        $this->assertSame($oak['server_id'], $refused->first()->server_id);

        $shown = collect($this->pageRefusals($ann))->firstWhere('reason', 'false_proof');
        $this->assertSame('Oak node', $shown['name']);
    }

    // ── 5. Bad bodies ────────────────────────────────────────────────────────────────────────

    public function test_bad_bodies_change_nothing_and_do_not_crash(): void
    {
        $oak = $this->node('Oak node');
        $this->person('bo@example.test');

        // Too large: refused before it is read.
        config(['cga.federation_max_body_bytes' => 2048]);
        $this->deliver($oak, self::JOIN_WIRE, '{"pad":"'.str_repeat('a', 5000).'"}')->assertStatus(413);
        $this->assertSame(1, $this->refusals('too_large')->count());
        config(['cga.federation_max_body_bytes' => 33554432]);

        // Too deep: the body does not open, and the message is invalid.
        $deep = str_repeat('[', 800).str_repeat(']', 800);
        $this->deliver($oak, self::JOIN_WIRE, $deep)->assertStatus(422);
        $this->deliver($oak, '/api/federation/sync', $deep)->assertOk()->assertJsonPath('result', 'rejected_tamper');
        $this->deliver($oak, '/api/federation/sync', '123')->assertOk()->assertJsonPath('result', 'rejected_tamper');

        // A wrong type in each field: an answer below 500, and no row.
        $wire = (string) Str::uuid();
        foreach (['wire_id', 'type', 'kind', 'target_ref', 'requester_name', 'message', 'scopes'] as $field) {
            foreach ([['a' => ['b']], 'text', 17] as $wrong) {
                if (in_array($field, ['wire_id', 'type', 'kind'], true) && $wrong === 'text') {
                    continue;
                }
                if (in_array($field, ['target_ref', 'requester_name', 'message'], true) && ! is_array($wrong)) {
                    continue;
                }
                $body = $this->requestFor('bo@example.test', $wire, [$field => $wrong]);
                $status = $this->deliver($oak, self::JOIN_WIRE, $body)->getStatusCode();
                $this->assertLessThan(500, $status, "A wrong type in $field must not crash the request.");
                $this->assertGreaterThanOrEqual(400, $status, "A wrong type in $field must be refused.");
            }
        }
        $this->assertSame(0, DB::table('join_requests')->count());
        $this->assertGreaterThan(0, $this->refusals('bad_shape')->count() + $this->refusals('refused_entry')->count());

        // An address of this machine in a field: a linked node cannot move its address there.
        $handshake = fn (array $extra) => $this->deliver($oak, self::HANDSHAKE, array_merge(['server_id' => $oak['server_id'], 'public_key' => $oak['public'],
            'name' => 'Oak node', 'schema_version' => '1'], $extra));
        foreach (['http://127.0.0.1:6379', 'http://localhost:8080', 'http://2130706433:6379', 'http://0177.0.0.1', 'http://[::ffff:127.0.0.1]:80', 'file:///etc/passwd', 'http://10.0.0.5'] as $bad) {
            $handshake(['url' => $bad, 'transports' => [['transport' => 'https', 'url' => $bad, 'priority' => 200]]])->assertOk();
            $this->assertSame($oak['url'], DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('url'), "The node moved to $bad.");
            $this->assertSame([], $this->learnedTransports[$oak['server_id']] ?? [], "A transport to $bad was kept.");
        }
        // A move to another public address is kept, as before.
        $handshake(['url' => 'https://oak-new.example.test', 'transports' => [['transport' => 'https', 'url' => 'https://oak-new.example.test', 'priority' => 200]]])->assertOk();
        $this->assertSame('https://oak-new.example.test', DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('url'));
        $this->assertCount(1, $this->learnedTransports[$oak['server_id']]);
        foreach (['http://2130706433', 'http://0x7f.1', 'http://0177.0.0.1', 'http://[::ffff:127.0.0.1]', 'http://0:80', 'http://localhost'] as $here) {
            $this->assertTrue(SelfAddress::isThisMachine($here), "$here is this machine.");
        }
        foreach (['https://oak.example.test', 'http://192.168.1.5', 'http://100.64.0.3:8081'] as $there) {
            $this->assertFalse(SelfAddress::isThisMachine($there), "$there is not this machine.");
        }

        // HTML in a name is kept as plain text. Pages show it as text, never as markup.
        $html = '<script>alert(1)</script><img src=x onerror=alert(2)>';
        $this->deliver($oak, self::JOIN_WIRE, $this->requestFor('bo@example.test', (string) Str::uuid(), ['requester_name' => $html]))->assertOk();
        $this->assertSame($html, DB::table('join_requests')->value('requester_name'));
        $newcomer = $this->node('Newcomer node', null);
        $this->deliver($newcomer, self::HANDSHAKE, ['server_id' => $newcomer['server_id'], 'public_key' => $newcomer['public'], 'name' => $html, 'url' => $newcomer['url']])->assertOk();
        $bo = User::query()->where('email', 'bo@example.test')->firstOrFail();
        $page = $this->actingAs($bo)->getJson('/settings/mesh-health/data')->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertContains($html, array_column($page->json('nodes'), 'name'));
    }

    // ── 6. Roles and operator flags from another node ────────────────────────────────────────

    public function test_an_attestation_by_a_linked_node_does_not_make_a_person_here_or_an_operator(): void
    {
        $oak = $this->node('Oak node');
        $ann = $this->person('ann@example.test', true);
        $kim = $this->person('kim@example.test', false, $oak['server_id']);
        $resolver = app(AttestedForwardedActor::class);

        // Oak vouches for Ann, a person of this node, with roles of its choice.
        try {
            $resolver->resolve($this->attestedEnvelope($oak, $ann, ['R-04']));
            $this->fail('A linked node must not vouch for a person of this node.');
        } catch (ForwardedWriteRefused $e) {
            $this->assertSame(['issuer_is_not_the_home_of_the_subject', 403], [$e->reason, $e->status]);
        }
        $this->assertNull(app(AttestedActorContext::class)->attestedRolesFor($ann));

        // Oak vouches for Kim, whose home is Oak. The roles count for this one write. No operator flag.
        $resolved = $resolver->resolve($this->attestedEnvelope($oak, $kim, ['R-02']));
        $this->assertSame((string) $kim->id, (string) $resolved->id);
        $this->assertSame(['R-02'], app(AttestedActorContext::class)->attestedRolesFor($kim));
        app(AttestedActorContext::class)->clear();
        $this->assertFalse((bool) DB::table('users')->where('id', $kim->id)->value('is_operator'));
        $this->assertTrue((bool) DB::table('users')->where('id', $ann->id)->value('is_operator'));

        // Once Oak is no longer linked it vouches for nobody.
        DB::table('federation_peers')->where('server_id', $oak['server_id'])->update(['status' => 'departed']);
        try {
            $resolver->resolve($this->attestedEnvelope($oak, $kim, ['R-02']));
            $this->fail('A node that is not linked must not vouch for anyone.');
        } catch (ForwardedWriteRefused $e) {
            $this->assertSame('unknown_attestation_issuer', $e->reason);
        }

        // A grant by Oak (no longer linked), relayed by the linked Ash, is refused.
        $ash = $this->node('Ash node');
        $grant = ['type' => 'capability_grant', 'v' => 1, 'capability' => 'client.serve', 'authority_server_id' => $oak['server_id'], 'authority_pubkey' => $oak['public'],
            'peer_server_id' => $this->ownServerId(), 'peer_pubkey' => app(InstanceIdentityService::class)->publicKey(), 'expires_at' => now()->addDay()->timestamp];
        $this->deliver($ash, '/api/federation/role-grant', ['grant' => $grant, 'grant_signature' => $this->signBy($oak['secret'], AuditService::canonicalJson($grant))])
            ->assertForbidden();
        $this->assertSame(1, $this->refusals('refused_entry')->where('server_id', $ash['server_id'])->count());
    }

    /** A forwarded-write actor block: an attestation by $issuer for $subject, and the device's signature of one write. */
    private function attestedEnvelope(array $issuer, User $subject, array $roles): array
    {
        $device = sodium_crypto_sign_keypair();
        $devicePublic = sodium_bin2base64(sodium_crypto_sign_publickey($device), SODIUM_BASE64_VARIANT_ORIGINAL);
        $attestation = new StandingAttestation([
            'id' => (string) Str::uuid(), 'subject_user_id' => (string) $subject->id, 'device_public_key' => $devicePublic,
            'issuer_server_id' => $issuer['server_id'], 'roles' => $roles,
            'issued_at' => CarbonImmutable::now()->subMinute(), 'expires_at' => CarbonImmutable::now()->addHour(),
        ]);
        $signature = $this->signBy($issuer['secret'], app(AttestationService::class)->attestationCanonical($attestation));
        $form = 'F-LEG-003';
        $payload = ['note' => 'a forwarded filing'];
        $at = now()->timestamp;
        $action = ActorIdentityService::actionSigningString('POST', '/actor/write', $at,
            AuditService::canonicalJson(['form_id' => $form, 'payload' => $payload, 'subject_user_id' => (string) $subject->id]));

        return ['form_id' => $form, 'payload' => $payload, 'actor' => [
            'attestation' => [
                'id' => $attestation->id, 'subject_user_id' => (string) $subject->id, 'device_public_key' => $devicePublic,
                'issuer_server_id' => $issuer['server_id'], 'roles' => $roles,
                'issued_at' => $attestation->issued_at->getTimestamp(), 'expires_at' => $attestation->expires_at->getTimestamp(), 'signature' => $signature,
            ],
            'timestamp' => $at,
            'action_signature' => $this->signBy(sodium_crypto_sign_secretkey($device), $action),
        ]];
    }

    // ── 7. A node that was ended or removed ──────────────────────────────────────────────────

    public function test_a_node_that_was_ended_or_removed_is_refused_at_once(): void
    {
        $oak = $this->node('Oak node');
        $ash = $this->node('Ash node');
        $bo = $this->person('bo@example.test');
        $this->deliver($oak, self::HEARTBEAT)->assertOk();

        // A request signed before the link ended arrives after it.
        $signedBefore = now()->timestamp;
        DB::table('federation_peers')->where('server_id', $oak['server_id'])->update(['status' => 'departed']);
        $this->deliver($oak, self::HEARTBEAT, [], ['at' => $signedBefore])->assertUnauthorized();
        $this->deliver($oak, self::JOIN_WIRE, $this->requestFor('bo@example.test', (string) Str::uuid()), ['at' => $signedBefore])->assertUnauthorized();
        $this->assertSame(0, DB::table('join_requests')->count());

        // A node removed from this node is refused too. The record still names it.
        DB::table('federation_peers')->where('server_id', $ash['server_id'])->update(['deleted_at' => now()]);
        $this->deliver($ash, self::HEARTBEAT)->assertUnauthorized();

        $shown = $this->pageRefusals($bo);
        $this->assertSame('Oak node', collect($shown)->firstWhere('reason', 'not_linked')['name']);
        $this->assertSame('Ash node', collect($shown)->firstWhere('reason', 'unknown_node')['name']);
    }

    // ── 8. A flood ───────────────────────────────────────────────────────────────────────────

    public function test_a_flood_from_one_node_is_limited_and_local_work_goes_on(): void
    {
        config(['cga.federation_peer_requests_per_minute' => 5]);
        $oak = $this->node('Oak node');
        $ash = $this->node('Ash node');
        $bo = $this->person('bo@example.test');

        for ($i = 0; $i < 5; $i++) {
            $this->deliver($oak, self::HEARTBEAT)->assertOk();
        }
        $this->deliver($oak, self::HEARTBEAT)->assertStatus(429)->assertHeader('Retry-After');
        for ($i = 0; $i < 4; $i++) {
            $this->deliver($oak, self::HEARTBEAT)->assertStatus(429);
        }
        // The flood makes one record row, with its count.
        $flood = $this->refusals('flood');
        $this->assertCount(1, $flood);
        $this->assertSame(5, (int) $flood->first()->count);

        // Another node and the local pages are not counted with it.
        $this->deliver($ash, self::HEARTBEAT)->assertOk();
        $this->actingAs($bo)->getJson('/settings/mesh-health/data')->assertOk();
        app('auth')->forgetGuards();

        // The limit ends by itself after the minute.
        $this->travel(61)->seconds();
        $this->deliver($oak, self::HEARTBEAT)->assertOk();
    }

    // ── 9. A new key for a linked node ───────────────────────────────────────────────────────

    public function test_a_new_key_for_a_linked_node_waits_for_the_operators_even_when_the_community_accepts_at_once(): void
    {
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak node');
        $this->actingAs($op)->postJson('/settings/join-approval', ['kind' => 'community', 'target_id' => null, 'mode' => 'open'])->assertOk();
        app('auth')->forgetGuards();

        // A brand-new node is accepted at once, as the setting says.
        $fresh = $this->node('Fresh node', null);
        $this->deliver($fresh, self::HANDSHAKE, ['server_id' => $fresh['server_id'], 'public_key' => $fresh['public'], 'name' => 'Fresh node', 'url' => $fresh['url']])
            ->assertOk()->assertJsonPath('join.state', 'approved');

        // Someone presents Oak's id with another key. It waits; Oak's key stays pinned.
        $pair = sodium_crypto_sign_keypair();
        $impostor = ['secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)] + $oak;
        $this->deliver($impostor, self::HANDSHAKE, ['server_id' => $oak['server_id'], 'public_key' => $impostor['public'], 'name' => 'Oak node', 'url' => 'https://impostor.example.test'])
            ->assertOk()->assertJsonPath('join.state', 'pending');
        $this->assertSame($oak['public'], DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('public_key'));
        $this->assertSame($oak['url'], DB::table('federation_peers')->where('server_id', $oak['server_id'])->value('url'));
        $this->deliver($impostor, self::HEARTBEAT)->assertUnauthorized();
        $this->deliver($oak, self::HEARTBEAT)->assertOk();
    }
}
