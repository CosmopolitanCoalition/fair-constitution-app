<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\ScreenContext;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Links\JoinLinks;
use App\Services\Node\NodeKits;
use App\Services\Node\RemoteRead;
use App\Services\OwnSync\OwnSync;
use App\Services\OwnSync\OwnSyncStores;
use App\Http\Controllers\Personal\MainBoxMediaController;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Flows\FlowSpeech;
use App\Services\Satellite\CatchUp;
use App\Services\Satellite\HomeSpeech;
use App\Services\Satellite\MainMedia;
use App\Services\Satellite\NodeKind;
use App\Services\Satellite\OwnBox;
use App\Services\Satellite\OwnPerson;
use App\Services\Satellite\VoiceRelay;
use App\Support\LightInstall;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane satellite-node (W-0722, W-0723, W-0726, ruling travel-box-shape 2026-12-14).
 *
 * Node A (the main node) is this app on the sqlite fixture connection. Node B (the satellite, the
 * box in the car) is a second in-memory sqlite database with the same tables, its own server id
 * and a real Ed25519 key pair. B runs the same JoinLinks, OwnSync, CatchUp and VoiceRelay code
 * and signs each request with its key through the real FederationClient. The HTTP layer is
 * faked: a request to A's address is handed to this app as the signed request it is. A message
 * from A to B is kept, and a join-link message is handed to B's JoinLinks by the test.
 *
 * What only two real boxes can prove: the network between them, a real car leaving and coming
 * back in reach, the speech engines on a real board, and the main node's assistant answering a
 * relayed request with a model.
 */
class SatelliteNodeTest extends TestCase
{
    private const A_URL = 'https://home.example.test';

    private const B_URL = 'https://car.example.test';

    private const EMAIL = 'ann@example.test';

    private array $b = [];

    private string $a = 'sqlite';

    private string $aServer = '';

    private User $annA;

    private string $annB = '';

    private FederationClient $bClient;

    private JoinLinks $bLinks;

    private OwnSync $bSync;

    /** Join-link messages A sent to B, in order. */
    private array $toB = [];

    /** True while A is out of reach. */
    private bool $aDown = false;

    /** How many requests reached A. */
    private int $aCalls = 0;

    /** How many requests were sent to A, reached or not. */
    private int $aAttempts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another node.');
        }
        $this->a = DB::getDefaultConnection();
        config(['database.connections.node_b' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $this->schema();
        $this->onB(fn () => $this->schema());

        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Home box', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->aServer = app(InstanceIdentityService::class)->serverId();
        $aPublic = app(InstanceIdentityService::class)->publicKey();

        $pair = sodium_crypto_sign_keypair();
        $this->b = ['server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        $this->onB(fn () => DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Car box', 'map_mode' => 'physical_earth',
            'time_mode' => 'real', 'server_id' => $this->b['server_id'], 'federation_enabled' => true, 'node_kind' => NodeKind::SATELLITE,
            'created_at' => now(), 'updated_at' => now()]));

        // Each node knows the other as a trusted node (the step on /node/connect).
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->b['server_id'], 'name' => 'Car box', 'url' => self::B_URL,
            'public_key' => $this->b['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        $this->onB(fn () => DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->aServer, 'name' => 'Home box', 'url' => self::A_URL,
            'public_key' => $aPublic, 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]));

        // Ann signs in on each node as herself, with the same email address.
        $this->annA = $this->person(self::EMAIL, true);
        $this->annB = $this->onB(fn () => (string) $this->person(self::EMAIL, true)->id);

        $identity = new class($this->b['server_id'], $this->b['public'], $this->b['secret']) extends InstanceIdentityService
        {
            public function __construct(private readonly string $sid, private readonly string $pub, private readonly string $sec) {}

            public function serverId(): string
            {
                return $this->sid;
            }

            public function publicKey(): string
            {
                return $this->pub;
            }

            public function sign(string $message): string
            {
                return sodium_bin2base64(sodium_crypto_sign_detached($message, $this->sec), SODIUM_BASE64_VARIANT_ORIGINAL);
            }
        };
        $this->bClient = new FederationClient($identity);
        $this->bLinks = new JoinLinks($this->bClient);
        $this->bSync = new OwnSync(new OwnSyncStores, $this->bClient, $identity);

        Http::fake(function (OutgoingRequest $req) {
            if (str_starts_with($req->url(), self::B_URL)) {
                $body = json_decode($req->body(), true);
                if (str_ends_with($req->url(), JoinLinks::WIRE_PATH) && is_array($body)) {
                    $this->toB[] = $body;
                }

                return Http::response(['state' => 'ok'], 200);
            }
            if (! str_starts_with($req->url(), self::A_URL)) {
                return Http::response(['state' => 'ok'], 200);
            }
            $this->aAttempts++;
            if ($this->aDown) {
                throw new ConnectionException('The main node is out of reach.');
            }
            $this->aCalls++;
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach (['X-Federation-Server-Id', 'X-Federation-Timestamp', 'X-Federation-Signature', PeerSignatureV2::NONCE_HEADER, PeerSignatureV2::AUDIENCE_HEADER] as $h) {
                if ($req->hasHeader($h)) {
                    $server['HTTP_'.strtoupper(str_replace('-', '_', $h))] = (string) $req->header($h)[0];
                }
            }
            $before = DB::getDefaultConnection();
            DB::setDefaultConnection($this->a);
            try {
                $res = $this->call($req->method(), substr($req->url(), strlen(self::A_URL)), server: $server, content: $req->body());
            } finally {
                DB::setDefaultConnection($before);
            }

            return Http::response($res->getContent(), $res->getStatusCode(), ['Content-Type' => 'application/json']);
        });
    }

    protected function tearDown(): void
    {
        VoiceRelay::$engineProbe = null;
        if ($this->mediaBase !== '') {
            $this->removeTree($this->mediaBase);
        }
        DB::setDefaultConnection($this->a);
        DB::purge('node_b');
        parent::tearDown();
    }

    // ── The two nodes ────────────────────────────────────────────────────────────────────────

    private function schema(): void
    {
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
        foreach (['organizations', 'org_staff_grants', 'instance_settings', 'federation_peers'] as $table) {
            Schema::dropIfExists($table);
        }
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
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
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
        foreach (['peer_refusals', 'join_approval_settings', 'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests',
            'own_sync_peers', 'own_sync_conflicts', 'own_sync_fields', 'own_sync_held', 'folder_share_settings', 'folder_share_logins'] as $table) {
            Schema::dropIfExists($table);
        }
        // The same order as OwnSyncTest. Both nodes get every table, so each side runs the full join and grant code.
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_26_120000_peer_contact_times', '2027_01_07_170000_create_folder_shares_and_own_sync',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_18_110000_create_consent_ledger', '2026_12_25_160000_join_approval', '2027_01_05_130000_create_peer_refusals',
            '2027_01_08_130000_satellite_node', '2026_12_18_180000_create_own_sync_held'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** Runs a step as node B: its database is the default connection while the step runs. */
    private function onB(callable $step): mixed
    {
        $before = DB::getDefaultConnection();
        DB::setDefaultConnection('node_b');
        app(NodeKits::class)->forget();
        try {
            return $step();
        } finally {
            DB::setDefaultConnection($before);
            app(NodeKits::class)->forget();
            \App\Support\CommunityMode::flush();
        }
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function peerIdOnB(): string
    {
        return $this->onB(fn () => (string) DB::table('federation_peers')->where('server_id', $this->aServer)->value('id'));
    }

    /** Hands every join-link message A sent to B to B's JoinLinks, as A's signed message would arrive. */
    private function deliverToB(): void
    {
        $messages = $this->toB;
        $this->toB = [];
        foreach ($messages as $body) {
            $this->onB(function () use ($body) {
                $peer = FederationPeer::query()->where('server_id', $this->aServer)->firstOrFail();
                $this->bLinks->receive($peer, $body);
            });
        }
    }

    /**
     * The whole join: Ann asks on B, approves on A, and B hears the approval.
     *
     * @return array{0: string, 1: string} the link id on A and the link id on B
     */
    private function join(): array
    {
        $problem = $this->onB(fn () => (new OwnBox($this->bLinks))->ask(User::query()->findOrFail($this->annB), $this->peerIdOnB()));
        $this->assertNull($problem, (string) $problem);
        $request = DB::table('join_requests')->where('direction', 'incoming')->where('status', 'pending')->first();
        $this->assertNotNull($request, 'The request reached the main node.');
        $this->actingAs($this->annA)->postJson("/node/links/requests/{$request->id}/decide", ['approve' => true])->assertOk();
        app('auth')->forgetGuards();
        $this->deliverToB();

        $linkA = (string) DB::table('peer_links')->where('join_request_id', $request->id)->value('id');
        $linkB = (string) $this->onB(fn () => DB::table('peer_links')->where('direction', 'outgoing')->where('status', 'active')->value('id'));

        return [$linkA, $linkB];
    }

    private function addEvent(string $userId, string $title): string
    {
        $cal = DB::table('personal_calendars')->where('user_id', $userId)->value('id');
        if ($cal === null) {
            $cal = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $userId, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        }
        $id = (string) Str::uuid();
        DB::table('personal_events')->insert(['id' => $id, 'user_id' => $userId, 'calendar_id' => $cal, 'title' => $title,
            'starts_at' => '2027-02-01 09:00:00', 'ends_at' => '2027-02-01 10:00:00', 'all_day' => false, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    // ── (a) The kind of the node ─────────────────────────────────────────────────────────────

    public function test_a_satellite_profile_turns_the_community_part_dormant_and_keeps_sign_in_messages_media_and_voice(): void
    {
        $kits = app(NodeKits::class);
        $this->assertSame(NodeKind::FULL, NodeKind::current());
        $this->assertTrue($kits->on('community'));

        // Operator correction 2026-12-14: the kind is chosen at the first setup. The kind page has no
        // switch, and no route changes the kind after the first run, for the owner or anyone else.
        $guest = $this->person('guest@example.test');
        $this->actingAs($guest)->postJson('/node/kind', ['kind' => 'satellite'])->assertStatus(405);
        $this->actingAs($this->annA)->postJson('/node/kind', ['kind' => 'satellite'])->assertStatus(405);
        $this->assertSame(NodeKind::FULL, NodeKind::current(), 'The refused request changed nothing.');

        // The first-run step sets the kind through the one service.
        $this->assertSame(['individual', 'household'], app(NodeKind::class)->set(NodeKind::SATELLITE, (string) $this->annA->id)['kits']);
        $this->actingAs($this->annA)->getJson('/node/kind/data')->assertOk()
            ->assertJsonPath('node.kind', 'satellite')->assertJsonPath('node.kits', ['individual', 'household']);

        $kits->forget();
        $this->assertSame(NodeKind::SATELLITE, NodeKind::current());
        // The community part is dormant through the existing switches: the kit is off and the dormant page says so.
        $this->assertFalse($kits->on('community'));
        $this->assertFalse($kits->on('organization'));
        $this->assertTrue($kits->on('household'));
        $this->assertTrue(LightInstall::active());
        $rows = collect($kits->rows())->keyBy('id');
        $this->assertTrue($rows['community']['dormant']);
        $this->assertSame(LightInstall::SATELLITE_SENTENCE, $rows['community']['note']);
        $this->assertSame('/node/community-dormant', $rows['community']['wake_href']);
        $this->actingAs($this->annA)->get('/node/community-dormant')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Node/CommunityDormant')->where('dormant', true)
                ->where('sentence_key', 'sat_dormant_sentence')->where('steps.0.href', '/node/kind'));
        $this->assertNull(\App\Support\CommunityMode::current(), 'No community runs here.');

        // Sign-in, messages and calls, the media player, the calendar, tasks and notes, and the voice path stay open.
        foreach (['/workspace/messages', '/workspace/media', '/workspace/calendar', '/workspace/tasks', '/workspace/notes', '/workspace/voice', '/node/kind', '/settings/own-sync'] as $path) {
            $this->assertNull($kits->blocks($path), "$path stays open on a satellite.");
        }
        $this->assertSame('organization', $kits->blocks('/organizations'));
        foreach (['calendar', 'tasks', 'assistant_memory', 'media_library', 'messages'] as $store) {
            $this->assertTrue($kits->storeOn($store), "$store stays on.");
        }

        // The page lists what a satellite runs and what it gets from the main node.
        $this->actingAs($this->annA)->get('/node/kind')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Node/Kind')->where('state.node.kind', 'satellite')
                ->where('state.node.runs', NodeKind::RUNS)->where('state.node.from_main', NodeKind::FROM_MAIN)->where('state.can_change', true));

        // Back to full through the service (a new first-run choice): the kits it had come back and nothing stays dormant.
        $this->assertSame('full', app(NodeKind::class)->set(NodeKind::FULL, (string) $this->annA->id)['kind']);
        $kits->forget();
        $this->assertTrue($kits->on('community'));
        $this->assertTrue($kits->on('organization'));
        $this->assertFalse(LightInstall::active());
    }

    public function test_a_full_node_is_unchanged(): void
    {
        $kits = app(NodeKits::class);
        $this->assertSame(NodeKind::FULL, NodeKind::current());
        $this->assertFalse($kits->state()['saved'], 'A node with no choice has no saved profile.');
        $this->assertFalse(LightInstall::active());
        $this->assertFalse(collect($kits->rows())->keyBy('id')['community']['dormant']);
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::effective());

        // Choosing full on a full node saves no profile and switches no kit.
        app(NodeKind::class)->set(NodeKind::FULL, (string) $this->annA->id);
        $kits->forget();
        $this->assertFalse($kits->state()['saved']);
        foreach (NodeKits::SWITCHABLE as $kit) {
            $this->assertTrue($kits->on($kit));
        }
        $this->actingAs($this->annA)->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Home')->where('node_kind', 'full'));
    }

    // ── (b) Join my main node ────────────────────────────────────────────────────────────────

    public function test_the_join_as_own_box_sets_the_three_grants_by_one_approval(): void
    {
        [$linkA, $linkB] = $this->join();

        // The main node: the link is the own box of the same person, a satellite.
        $a = DB::table('peer_links')->where('id', $linkA)->first();
        $this->assertTrue((bool) $a->own_box);
        $this->assertSame('satellite', $a->node_kind);
        $this->assertSame((string) $this->annA->id, (string) $a->target_id);

        // One approval wrote own-sync (calendar and tasks), media streaming and the voice relay.
        $grants = DB::table('consent_grants')->where('link_id', $linkA)->where('status', 'active')->orderBy('what_id')->pluck('what_id')->all();
        $this->assertSame(['assistant_memory', 'calendar', 'contacts', 'media_library', 'tasks'], $grants);
        $ledger = app(ConsentLedger::class);
        $satellite = ConsentLedger::party('person', null, $this->b['server_id']);
        $owner = ConsentLedger::person((string) $this->annA->id);
        $this->assertTrue($ledger->allowed($satellite, 'calendar', 'sync', $owner));
        $this->assertTrue($ledger->allowed($satellite, 'tasks', 'sync', $owner));
        $this->assertTrue($ledger->allowed($satellite, 'media_library', 'read', $owner));
        $this->assertTrue($ledger->allowed($satellite, 'assistant_memory', 'call', $owner));

        // The satellite: its link knows the main node is a full node.
        $b = $this->onB(fn () => DB::table('peer_links')->where('id', $linkB)->first());
        $this->assertTrue((bool) $b->own_box);
        $this->assertSame('full', $b->node_kind);

        // Own-sync works at once, with no second step.
        $event = $this->onB(fn () => $this->addEvent($this->annB, 'Dentist'));
        $result = $this->onB(fn () => $this->bSync->run(User::query()->findOrFail($this->annB), $linkB));
        $this->assertIsArray($result, is_string($result) ? $result : '');
        $this->assertSame('Dentist', DB::table('personal_events')->where('id', $event)->value('title'));

        // (e) Both pages show the person's nodes with their kinds.
        $nodes = (new OwnBox(app(JoinLinks::class)))->nodes($this->annA);
        $this->assertSame([[true, 'full'], [false, 'satellite']], array_map(fn ($n) => [$n['here'], $n['kind']], $nodes));
        $this->actingAs($this->annA)->getJson('/node/kind/data')->assertOk()->assertJsonPath('nodes.1.kind', 'satellite');
        app('auth')->forgetGuards();
        $onB = $this->onB(fn () => (new OwnBox($this->bLinks))->nodes(User::query()->findOrFail($this->annB)));
        $this->assertSame([[true, 'satellite'], [false, 'full']], array_map(fn ($n) => [$n['here'], $n['kind']], $onB));
    }

    public function test_a_box_the_owner_called_their_own_gets_the_same_person_with_no_second_approval(): void
    {
        foreach (['2026_12_25_150000_create_node_connections', '2026_12_30_230000_node_connections_own_box'] as $m) {
            Schema::dropIfExists($m === '2026_12_25_150000_create_node_connections' ? 'node_connections' : 'none');
            (require base_path("database/migrations/$m.php"))->up();
            $this->onB(fn () => (require base_path("database/migrations/$m.php"))->up());
        }
        $this->onB(fn () => DB::table('users')->delete());
        $connection = (string) Str::uuid();
        DB::table('node_connections')->insert(['id' => $connection, 'wire_id' => (string) Str::uuid(), 'direction' => 'incoming', 'peer_server_id' => $this->b['server_id'],
            'peer_public_key' => $this->b['public'], 'fingerprint' => '1', 'status' => 'approved', 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $own = new OwnPerson($this->bClient, app(RemoteRead::class));

        // A linked box with no mark, as a friend's box has, hears nothing about the person.
        $this->assertNull($this->onB(fn () => $own->find()));

        app(\App\Services\Household\HomeHousehold::class)->ensure((string) $this->annA->id);
        $this->assertTrue(app(OwnPerson::class)->mark($this->annA, $connection));
        $found = $this->onB(fn () => $own->find());
        $this->assertSame([self::EMAIL, (string) $this->annA->name], [$found['email'], $found['name']]);
        $this->assertSame([], array_intersect(array_keys($found), ['password', 'remember_token', 'token']));

        // The household comes with the person: the same id and the same name on the new box.
        $home = app(OwnBox::class)->householdRow((string) $this->annA->id);
        $this->assertNotNull($home);
        $this->assertSame([strtolower((string) $home->id), (string) $home->name], [$found['household_id'], $found['household']]);
        $this->assertSame(['', ''], [$found['place'], $found['place_id']], 'No place is kept on the main box here.');

        // The new box makes the person and asks. The main box says yes at once, with every grant.
        $ann = $this->onB(fn () => $this->person($found['email'], true));
        $this->assertNull($this->onB(fn () => (new OwnBox($this->bLinks))->ask($ann, $found['peer_id'])));
        $this->deliverToB();
        $link = DB::table('peer_links')->where('own_box', true)->where('status', 'active')->first();
        $this->assertNotNull($link);
        $this->assertSame(count(OwnBox::GRANTS), DB::table('consent_grants')->where('link_id', $link->id)->where('status', 'active')->count());
        $this->assertTrue($this->onB(fn () => DB::table('peer_links')->where('own_box', true)->where('status', 'active')->exists()));

        // The mark works one time.
        $this->assertNull(app(OwnPerson::class)->serve($this->b['server_id']));
        $this->assertFalse(app(OwnPerson::class)->mark($this->annA, $connection));
    }

    public function test_a_full_box_with_no_speech_engine_uses_the_other_box_of_the_person(): void
    {
        $this->onB(fn () => DB::table('instance_settings')->update(['node_kind' => NodeKind::FULL]));
        VoiceRelay::$engineProbe = fn () => false;
        $speech = new HomeSpeech($this->bClient);
        $this->app->instance(FlowSpeech::class, new class extends FlowSpeech
        {
            public function here(?string $text, bool $sample, ?string $voice, ?string $lang = null): string
            {
                return 'RIFF '.$text;
            }
        });
        // Linked as two boxes, and not as boxes of one person: nothing is spoken, and speech stays on this box.
        $this->assertNull($this->onB(fn () => $speech->ask('Hello', 'en')));
        $this->assertSame(VoiceRelay::HERE, $this->onB(fn () => VoiceRelay::effective()));

        $this->join();
        $this->assertSame('RIFF Hello', $this->onB(fn () => $speech->ask('Hello', 'en')));
        $this->assertSame(VoiceRelay::MAIN, $this->onB(fn () => VoiceRelay::effective()));
        $this->assertSame('Home box', $this->onB(fn () => MainMedia::offer(User::query()->findOrFail($this->annB)))['name']);
        VoiceRelay::$engineProbe = fn () => true;
        $this->assertSame(VoiceRelay::HERE, $this->onB(fn () => VoiceRelay::effective()), 'A box with its own engine uses it.');
    }

    public function test_a_request_that_names_another_person_is_not_an_own_box(): void
    {
        // Bo on B asks Ann's node with Ann's address, but Bo's own address is not Ann's.
        $bo = $this->onB(fn () => $this->person('bo@example.test'));
        $this->onB(fn () => $this->bLinks->send($bo, 'person', $this->peerIdOnB(), self::EMAIL, OwnBox::SCOPES, null, true));
        $request = DB::table('join_requests')->where('direction', 'incoming')->first();
        $this->assertNotNull($request);
        $this->assertFalse((bool) $request->own_box, 'The main node keeps the mark only for the same address.');
        $this->actingAs($this->annA)->postJson("/node/links/requests/{$request->id}/decide", ['approve' => true])->assertOk();
        $link = DB::table('peer_links')->where('join_request_id', $request->id)->first();
        $this->assertFalse((bool) $link->own_box);
        $this->assertSame(0, DB::table('consent_grants')->where('link_id', $link->id)->count(), 'No grant is written for a link to another person.');
    }

    public function test_a_link_to_another_person_is_refused_for_own_sync(): void
    {
        // A person link between two people (no own-box mark), with the sync grant given by hand.
        $wire = (string) Str::uuid();
        $linkA = (string) Str::uuid();
        $linkB = (string) Str::uuid();
        $scopes = json_encode(['calendar', 'datastore']);
        DB::table('peer_links')->insert(['id' => $linkA, 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'incoming', 'kind' => 'person',
            'target_id' => $this->annA->id, 'target_label' => 'Ann', 'requester_user_id' => null, 'requester_name' => 'Bo', 'peer_server_id' => $this->b['server_id'],
            'peer_name' => 'Car box', 'scopes' => $scopes, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->annA)->postJson("/settings/own-sync/{$linkA}/allow", ['store' => 'calendar'])->assertOk();
        app('auth')->forgetGuards();
        // The page lists no such link.
        $this->actingAs($this->annA)->getJson('/settings/own-sync/data')->assertOk()->assertJsonCount(0, 'links');
        app('auth')->forgetGuards();

        // Started from the main node: refused before anything is sent.
        $this->assertStringContainsString('not to your own box', (string) app(OwnSync::class)->run($this->annA, $linkA));

        // A box that marks its own side as an own box is still refused by the main node.
        $this->onB(fn () => DB::table('peer_links')->insert(['id' => $linkB, 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing',
            'kind' => 'person', 'target_id' => null, 'target_label' => self::EMAIL, 'requester_user_id' => $this->annB, 'requester_name' => 'Bo',
            'peer_server_id' => $this->aServer, 'peer_name' => 'Home box', 'scopes' => $scopes, 'status' => 'active', 'own_box' => true, 'created_at' => now(), 'updated_at' => now()]));
        $event = $this->onB(fn () => $this->addEvent($this->annB, 'Private'));
        $this->assertSame('Your other box refused the sync. Check the link on both boxes.', $this->onB(fn () => $this->bSync->run(User::query()->findOrFail($this->annB), $linkB)));
        $this->assertNull(DB::table('personal_events')->where('id', $event)->value('title'));
    }

    // ── (c) The catch-up ─────────────────────────────────────────────────────────────────────

    public function test_the_scheduled_catch_up_runs_after_the_main_node_returns_and_backs_off_while_it_is_away(): void
    {
        config(['satellite.catch_up.every_s' => 300, 'satellite.catch_up.backoff_base_s' => 60, 'satellite.catch_up.backoff_max_s' => 3600]);
        [, $linkB] = $this->join();
        $catchUp = new CatchUp($this->bSync);
        $state = fn () => $this->onB(fn () => DB::table('own_sync_peers')->where('link_id', $linkB)->first());

        // The car leaves. Ann adds an event in the car.
        $this->aDown = true;
        $event = $this->onB(fn () => $this->addEvent($this->annB, 'Tyres'));
        $this->assertSame(['synced' => 0, 'failed' => 1, 'waiting' => 0], $this->onB(fn () => $catchUp->tick()));
        $this->assertSame(1, (int) $state()->fail_count);

        // Before the wait is over nothing is tried.
        $calls = $this->aCalls;
        $this->travel(30)->seconds();
        $this->assertSame(['synced' => 0, 'failed' => 0, 'waiting' => 1], $this->onB(fn () => $catchUp->tick()));
        // After it, one try fails again and the wait doubles.
        $this->travel(31)->seconds();
        $this->assertSame(['synced' => 0, 'failed' => 1, 'waiting' => 0], $this->onB(fn () => $catchUp->tick()));
        $this->assertSame(2, (int) $state()->fail_count);
        $this->assertSame(120, CatchUp::delayAfter(2));
        $this->travel(60)->seconds();
        $this->assertSame(['synced' => 0, 'failed' => 0, 'waiting' => 1], $this->onB(fn () => $catchUp->tick()));
        $this->assertSame($calls, $this->aCalls, 'No request left the car while it waited.');

        // The page shows what waits.
        $status = $this->onB(fn () => app(CatchUp::class)->status(User::query()->findOrFail($this->annB)));
        $this->assertSame(1, $status['waiting']['calendar']);
        $this->assertSame(2, $status['fail_count']);

        // The car is home again: the next due tick syncs with no button, and the wait goes back to normal.
        $this->aDown = false;
        $this->travel(61)->seconds();
        $this->assertSame(['synced' => 1, 'failed' => 0, 'waiting' => 0], $this->onB(fn () => $catchUp->tick()));
        $this->assertSame('Tyres', DB::table('personal_events')->where('id', $event)->value('title'));
        $after = $state();
        $this->assertSame(0, (int) $after->fail_count);
        $this->assertNotNull($after->last_ok_at);
        $this->assertSame(300, CatchUp::delayAfter(0));
        $this->assertSame(['synced' => 0, 'failed' => 0, 'waiting' => 1], $this->onB(fn () => $catchUp->tick()));
        // The wait never passes the longest wait.
        $this->assertSame(3600, CatchUp::delayAfter(30));
    }

    // ── (d) Voice ────────────────────────────────────────────────────────────────────────────

    public function test_the_automatic_voice_choice_reads_the_host_and_the_installed_speech_engine(): void
    {
        // W-0550: a host with the memory and the cores, like an 8 GB helper box.
        config(['satellite.voice.memory_share' => 0.25, 'satellite.voice.appetite_mb' => 1, 'satellite.voice.min_cores' => 1]);
        app(NodeKind::class)->set(NodeKind::SATELLITE, (string) $this->annA->id);
        $this->assertSame('auto', VoiceRelay::choice());

        // No speech engine is installed here: the speech goes to the main node, and the page says so.
        VoiceRelay::$engineProbe = fn () => false;
        $this->assertSame(VoiceRelay::MAIN, VoiceRelay::effective());
        $this->assertTrue(VoiceRelay::sendsToMain());
        $this->assertSame(VoiceRelay::MAIN, VoiceRelay::view()['auto_would']);

        // The speech engine is installed and answers: this box makes the text itself.
        VoiceRelay::$engineProbe = fn () => true;
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::effective());
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::view()['auto_would']);

        // A host too small sends to the main node even with the engine there.
        config(['satellite.voice.appetite_mb' => 100000000]);
        $this->assertSame(VoiceRelay::MAIN, VoiceRelay::effective());

        // The owner's own choice of this box wins over the probe.
        VoiceRelay::$engineProbe = fn () => false;
        VoiceRelay::save(VoiceRelay::HERE);
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::effective());
        // A full node always processes speech itself.
        app(NodeKind::class)->set(NodeKind::FULL, (string) $this->annA->id);
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::effective());
    }

    public function test_the_voice_choice_follows_the_host_numbers_given_to_it(): void
    {
        config(['satellite.voice.memory_share' => 0.25, 'satellite.voice.appetite_mb' => 1000, 'satellite.voice.min_cores' => 4]);
        // A small board with 1 GB sends its speech to the main node.
        $this->assertSame(VoiceRelay::MAIN, VoiceRelay::decide(1024, 4));
        // A board with 8 GB and 4 cores processes speech itself.
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::decide(8192, 4));
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::decide(4096, 4));
        // Too few cores: the main node.
        $this->assertSame(VoiceRelay::MAIN, VoiceRelay::decide(8192, 2));
        // A larger appetite moves the bound with it.
        config(['satellite.voice.appetite_mb' => 3000]);
        $this->assertSame(VoiceRelay::MAIN, VoiceRelay::decide(8192, 4));
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::decide(16384, 4));

        // The setting: a full node always processes speech itself; a satellite follows the owner's choice.
        $this->assertSame(VoiceRelay::HERE, VoiceRelay::effective());
        app(NodeKind::class)->set(NodeKind::SATELLITE, (string) $this->annA->id);
        $this->actingAs($this->annA)->postJson('/node/kind/voice', ['choice' => 'main'])->assertOk()->assertJsonPath('state.voice.effective', 'main');
        $this->assertTrue(VoiceRelay::sendsToMain());
        $this->actingAs($this->annA)->postJson('/node/kind/voice', ['choice' => 'here'])->assertOk()->assertJsonPath('state.voice.effective', 'here');
        $this->actingAs($this->annA)->postJson('/node/kind/voice', ['choice' => 'loud'])->assertStatus(422);
        $guest = $this->person('guest@example.test');
        $this->actingAs($guest)->postJson('/node/kind/voice', ['choice' => 'main'])->assertForbidden();
    }

    public function test_the_voice_relay_sends_speech_to_the_main_node_and_the_reply_uses_the_named_voice(): void
    {
        $heard = new class implements Transcriber
        {
            public array $got = [];

            public function name(): string
            {
                return 'fake';
            }

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                $this->got[] = [strlen($pcm), $rate];

                return '';
            }
        };
        $spoke = new class implements Synthesizer
        {
            public array $voices = [];

            public function synthesize(string $text): array
            {
                return $this->synthesizeVoice($text, null);
            }

            public function synthesizeVoice(string $text, ?string $voice): array
            {
                $this->voices[] = $voice;

                return ['pcm' => str_repeat("\x00\x01", 800), 'rate' => 16000, 'width' => 2, 'channels' => 1];
            }
        };
        app()->instance(Transcriber::class, $heard);
        app()->instance(Synthesizer::class, $spoke);
        $relay = new VoiceRelay($this->bClient);
        $annB = fn () => User::query()->findOrFail($this->annB);

        // Before the join there is no main node to send to.
        $this->assertNull($this->onB(fn () => $relay->speak($annB(), 'Hello', 'en_GB-alba-medium')));

        $this->join();
        // The main node makes the speech in the voice the answer named.
        $wav = $this->onB(fn () => $relay->speak($annB(), 'It is ten past four.', 'en_GB-alba-medium'));
        $this->assertIsString($wav);
        $this->assertStringStartsWith('RIFF', $wav);
        $this->assertSame(['en_GB-alba-medium'], $spoke->voices);

        // A spoken request goes to the main node, which turns it into text. Silence is ignored there.
        $answer = $this->onB(fn () => $relay->turn($annB(), ['pcm' => str_repeat("\x00\x00", 1600), 'rate' => 16000], ['session' => 'car-1']));
        $this->assertSame('ignored', $answer['mode']);
        $this->assertSame([[3200, 16000]], $heard->got);

        // With the main node away, the box says it cannot reach the node.
        $this->aDown = true;
        $answer = $this->onB(fn () => $relay->turn($annB(), ['pcm' => str_repeat("\x00\x00", 1600), 'rate' => 16000], []));
        $this->assertSame('node_down', $answer['fault']);

        // The grant is the check: withdrawn, the main node refuses the relay.
        $this->aDown = false;
        DB::table('consent_grants')->where('what_id', 'assistant_memory')->update(['status' => 'withdrawn']);
        $this->assertNull($this->onB(fn () => $relay->speak($annB(), 'Hello', null)));
    }

    // ── (f) A typed question on a satellite with no model (lane typed-relay) ─────────────────

    /** What the main node's assistant was asked over the relay, in order. */
    private array $mainAsked = [];

    /** Lane wj-typed-acts: what the main node's stand-in adds to its answer, for example the record a command made. */
    private array $mainExtra = [];

    /** What the main node's stand-in does while it answers, for example a screen command. */
    private ?\Closure $mainRuns = null;

    /**
     * The satellite runs the real assistant with no model: it gets the assistant tables, and no
     * node model is set. The main node's assistant is a stand-in that answers as the owner's agent
     * program, the way the measured main box answered. Only the main node's database selects it.
     */
    private function typedRelayNodes(): void
    {
        $this->onB(function () {
            foreach (['2026_11_04_200000_create_node_choices_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
                '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
                '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_200000_create_user_sessions_table', '2026_12_13_100000_conversation_role_usage_summary',
                '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_130000_create_assistant_keyset', '2026_12_16_160000_create_coding_agent_tables',
                '2026_12_17_140000_coding_agent_answers_questions', '2026_12_22_100000_one_conversation_turns', '2027_01_02_110000_create_assistant_brain_voices'] as $m) {
                (require base_path("database/migrations/$m.php"))->up();
            }
        });
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null, 'satellite.typed.timeout_s' => 5, 'satellite.typed.history' => 12]);
        // The satellite signs with its own key, as in the voice relay test.
        app()->instance(VoiceRelay::class, new VoiceRelay($this->bClient));
        $record = function (array $asked): array {
            $this->mainAsked[] = $asked;

            if ($this->mainRuns !== null) {
                ($this->mainRuns)();
            }

            return $this->mainExtra;
        };
        app()->instance(AssistantService::class, new class($this->a, $record) extends AssistantService
        {
            public function __construct(private readonly string $mainDb, private readonly \Closure $record)
            {
                parent::__construct(app(AssistantAccess::class), app(AssistantTools::class), app(ScreenContext::class), app(ToolCatalog::class));
            }

            public function reply(string $userId, string $message, array $history = [], array $chat = []): array
            {
                if (DB::getDefaultConnection() !== $this->mainDb) {
                    return parent::reply($userId, $message, $history, $chat);
                }
                $extra = ($this->record)(['user' => $userId, 'message' => $message, 'history' => $history, 'chat' => $chat]);

                return $extra + ['text' => '17 times 23 is 391.', 'mode' => 'program', 'tool' => null, 'denied' => null,
                    'approval' => ['id' => (string) Str::uuid()], 'answered_by' => 'program', 'answered_model' => 'claude-code'];
            }
        });
    }

    /** One turn on the satellite as Ann, through the assistant, with the mark the drawer's typed turn sets. */
    private function askOnB(string $message, array $history = [], array $chat = ['relay' => true]): array
    {
        return $this->onB(fn () => app(AssistantService::class)->reply($this->annB, $message, $history, $chat));
    }

    /** @return list<array<string, mixed>> the bodies of the relayed requests that left the satellite */
    private function relayedBodies(): array
    {
        return Http::recorded(fn (OutgoingRequest $req) => str_ends_with($req->url(), VoiceRelay::WIRE_PATH))
            ->map(fn ($pair) => json_decode($pair[0]->body(), true))->values()->all();
    }

    public function test_a_typed_question_with_no_model_goes_to_the_main_node_and_names_it(): void
    {
        $this->typedRelayNodes();
        $this->join();
        $history = [['role' => 'user', 'text' => 'Hello', 'tool' => 'tasks'], ['role' => 'assistant', 'text' => 'Hi Ann'], ['role' => 'system', 'text' => 'not sent']];

        $out = $this->askOnB('What is the capital of France?', $history, ['relay' => true, 'screen' => ['path' => '/node', 'text' => 'secret page text']]);
        $this->assertSame('17 times 23 is 391.', $out['text']);
        $this->assertSame('main', $out['answered_by']);
        $this->assertSame('program', $out['answered_via']);
        $this->assertSame('claude-code', $out['answered_model']);
        // An approval card stays on the main node. Its id does not come back.
        $this->assertArrayNotHasKey('approval', $out);
        $this->assertArrayNotHasKey('relay_note', $out);

        // Exactly the link, the op, the words and the short history crossed. No screen, picture, file or device.
        $bodies = $this->relayedBodies();
        $this->assertCount(1, $bodies);
        $keys = array_keys($bodies[0]);
        sort($keys);
        $this->assertSame(['history', 'link', 'message', 'op'], $keys);
        $this->assertSame('typed', $bodies[0]['op']);
        $this->assertSame('What is the capital of France?', $bodies[0]['message']);
        $this->assertSame([['role' => 'user', 'text' => 'Hello'], ['role' => 'assistant', 'text' => 'Hi Ann']], $bodies[0]['history']);
        $this->assertStringNotContainsString('secret page text', json_encode($bodies[0]));

        // The main node answered as Ann, its own person, as a typed turn.
        $this->assertCount(1, $this->mainAsked);
        $this->assertSame((string) $this->annA->id, $this->mainAsked[0]['user']);
        $this->assertSame('typed', $this->mainAsked[0]['chat']['channel']);

        // The stored facts keep the main node's key, and never the answer.
        $this->assertSame(['answered_by' => 'main', 'answered_model' => 'claude-code', 'answered_via' => 'program'], OneConversation::answeredFacts($out));
    }

    /**
     * Lane wj-typed-acts: the main node runs a relayed typed turn with the fixed commands marked, as a typed turn of its
     * own, and the record a command made there comes back checked and marked as remote.
     */
    public function test_a_relayed_typed_turn_runs_the_commands_on_the_main_node_and_brings_back_its_card(): void
    {
        $this->typedRelayNodes();
        $this->join();
        $task = (string) Str::uuid();
        $this->mainExtra = ['text' => 'Added the task: Milk.', 'mode' => 'router', 'tool' => 'tasks', 'answered_by' => 'rules', 'answered_model' => null,
            'result' => ['kind' => 'task', 'id' => $task, 'title' => 'Milk', 'list' => 'Tasks', 'link' => '/workspace/tasks']];

        $out = $this->askOnB('What is the capital of France?', [], ['relay' => true, 'commands' => true]);
        $this->assertCount(1, $this->mainAsked);
        $this->assertTrue($this->mainAsked[0]['chat']['commands'] ?? false, 'The main node runs the fixed commands for a relayed typed turn.');
        $this->assertSame('typed', $this->mainAsked[0]['chat']['channel']);
        $this->assertSame('main', $out['answered_by']);
        $this->assertSame('Added the task: Milk.', $out['text']);
        $this->assertSame(['kind' => 'task', 'id' => $task, 'title' => 'Milk', 'list' => 'Tasks', 'link' => '/workspace/tasks', 'remote' => true], $out['result']);
    }

    public function test_a_title_asked_on_the_satellite_plays_on_the_satellite_and_reads_the_file_of_the_main_node(): void
    {
        $this->typedRelayNodes();
        $this->mediaLibraries();
        file_put_contents($this->mediaBase.'/ann/Music/Then.mp3', 'NEXT-SONG');
        $this->join();
        $act = fn (string $user) => \Illuminate\Support\Facades\Cache::get('jarvis:act:'.$user);
        // The stand-in of the main node does what "play Song" does there: it plays on "this screen".
        $this->mainRuns = fn () => \App\Services\Assistant\VoiceCommands::sendToScreen((string) $this->annA->id, 'media', 'open:audio:Music/Song.mp3');
        $this->assertSame('main', $this->askOnB('What is the capital of France?')['answered_by']);

        $this->assertNull($act((string) $this->annA->id), 'No screen of the main node plays what was asked on the satellite.');
        $got = $act($this->annB);
        $this->assertSame('media', $got['act']);
        $this->assertStringStartsWith('main:', $got['arg']);
        $this->assertSame([['path' => 'Music/Song.mp3', 'name' => 'Song', 'kind' => 'audio'], ['path' => 'Music/Then.mp3', 'name' => 'Then', 'kind' => 'audio']],
            json_decode(substr($got['arg'], 5), true));

        // A page opens on the satellite. An address of another site never does.
        foreach (['/workspace/calendar' => true, '//evil.example/x' => false, 'https://evil.example' => false] as $arg => $opens) {
            \Illuminate\Support\Facades\Cache::forget('jarvis:act:'.$this->annB);
            $this->mainRuns = fn () => \App\Services\Assistant\VoiceCommands::sendToScreen((string) $this->annA->id, 'nav', $arg);
            $this->askOnB('What is the capital of France?');
            $this->assertSame($opens ? $arg : null, $act($this->annB)['arg'] ?? null, $arg);
        }
    }

    public function test_a_typed_question_stays_on_the_satellite_when_it_has_a_model_or_the_owner_chose_this_box(): void
    {
        $this->typedRelayNodes();
        $this->join();

        // The satellite has a model of its own: it answers itself.
        config(['assistant.endpoint' => 'https://model.example.test/v1', 'assistant.model' => 'small-local', 'assistant.api_key' => 'k']);
        $out = $this->askOnB('What is the capital of France?');
        $this->assertSame('node', $out['answered_by']);
        config(['assistant.endpoint' => null, 'assistant.model' => null]);

        // The conversation chose the built-in rules.
        $this->assertSame('rules', $this->askOnB('What is the capital of France?', [], ['relay' => true, 'brain' => 'rules'])['answered_by']);

        // The owner chose "this box" for the assistant.
        $this->onB(fn () => VoiceRelay::save(VoiceRelay::HERE));
        $this->assertSame('rules', $this->askOnB('What is the capital of France?')['answered_by']);
        $this->onB(fn () => VoiceRelay::save(VoiceRelay::AUTO));

        // A turn the caller did not mark (a locked display, a picture) never leaves the box.
        $this->assertSame('rules', $this->askOnB('What is the capital of France?', [], [])['answered_by']);

        $this->assertSame([], $this->relayedBodies());
        $this->assertSame([], $this->mainAsked);

        // With the choice back on automatic and no model, the same question goes.
        $this->assertSame('main', $this->askOnB('What is the capital of France?')['answered_by']);
    }

    public function test_a_guest_never_relays_and_a_turn_the_rules_answer_stays_local(): void
    {
        $this->typedRelayNodes();
        $this->join();

        $guest = $this->askOnB('What is the capital of France?', [], ['relay' => true, 'guest_household' => (string) Str::uuid()]);
        $this->assertSame('rules', $guest['answered_by']);

        // A tool phrase runs the satellite's own tool.
        $task = $this->askOnB('Add a task buy milk');
        $this->assertSame('rules', $task['answered_by']);
        $this->assertSame('tasks', $task['tool']);

        $this->assertSame([], $this->relayedBodies());
        $this->assertSame([], $this->mainAsked);
    }

    public function test_the_satellite_answers_itself_with_a_note_when_the_main_node_does_not_answer(): void
    {
        $this->typedRelayNodes();

        // No own-box link yet: nothing is sent, and there is no main box to name.
        $alone = $this->askOnB('What is the capital of France?');
        $this->assertSame('rules', $alone['answered_by']);
        $this->assertArrayNotHasKey('relay_note', $alone);
        $this->assertSame([], $this->relayedBodies());

        $this->join();
        // The main node is out of reach. One try, no loop.
        $this->aDown = true;
        $down = $this->askOnB('What is the capital of France?');
        $this->assertSame('rules', $down['answered_by']);
        $this->assertSame('router', $down['mode']);
        $this->assertSame('main_unreachable', $down['relay_note']);
        $this->assertSame(['answered_by' => 'rules', 'answered_model' => null, 'relay_note' => 'main_unreachable'], OneConversation::answeredFacts($down));

        // The main node refuses: the grant to call the assistant was withdrawn there.
        $this->aDown = false;
        DB::table('consent_grants')->where('what_id', 'assistant_memory')->update(['status' => 'withdrawn']);
        $refused = $this->askOnB('What is the capital of France?');
        $this->assertSame('main_unreachable', $refused['relay_note']);
        $this->assertSame([], $this->mainAsked);
    }

    public function test_the_main_node_refuses_an_unsigned_or_unlinked_typed_relay(): void
    {
        $this->typedRelayNodes();
        $this->join();
        $body = ['link' => (string) Str::uuid(), 'op' => 'typed', 'message' => 'What is 17 times 23?', 'history' => []];

        // No signature.
        $status = $this->postJson(VoiceRelay::WIRE_PATH, $body)->getStatusCode();
        $this->assertContains($status, [401, 403]);

        // Signed by the satellite, but under a link that does not exist.
        $this->assertSame(403, $this->bClient->post(self::A_URL, VoiceRelay::WIRE_PATH, $body)->status());

        // Signed, under the real link, with no words.
        $wire = (string) $this->onB(fn () => DB::table('peer_links')->where('direction', 'outgoing')->where('status', 'active')->value('wire_id'));
        $this->assertSame(422, $this->bClient->post(self::A_URL, VoiceRelay::WIRE_PATH, ['link' => $wire, 'op' => 'typed', 'message' => ' '])->status());
        $this->assertSame([], $this->mainAsked);

        // A known key list: the main node's answer is "main", and only a known key of the main node is kept beside it.
        $this->assertContains('main', AssistantService::ANSWERED_BY);
        $this->assertSame(['answered_by' => 'main', 'answered_model' => null], OneConversation::answeredFacts(['answered_by' => 'main', 'answered_via' => 'Paris']));
        $this->assertSame(['answered_by' => 'main', 'answered_model' => null], OneConversation::answeredFacts(['answered_by' => 'main', 'answered_via' => 'main']));
        $this->assertSame(['answered_by' => 'rules', 'answered_model' => null], OneConversation::answeredFacts(['answered_by' => 'rules', 'relay_note' => 'Paris']));
    }

    // ── (g) The owner's own media library of the main box, on the satellite (lane main-media) ─────

    /** The folder that holds the test libraries. Removed after each test. */
    private string $mediaBase = '';

    /** Bo's id on the main node. */
    private string $boA = '';

    /**
     * Ann and Bo each connect a media folder on the main node. Ann's holds two playable files, a
     * folder, a hidden file and a text file. Bo's holds one film Ann must never reach.
     */
    private function mediaLibraries(bool $annHasOne = true): void
    {
        (require base_path('database/migrations/2026_12_03_140000_create_user_integrations_table.php'))->up();
        $this->mediaBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mmb_'.Str::random(10);
        $ann = $this->mediaBase.DIRECTORY_SEPARATOR.'ann';
        $bo = $this->mediaBase.DIRECTORY_SEPARATOR.'bo';
        foreach ([$ann.'/Films/Old', $ann.'/Music', $bo.'/Secret'] as $d) {
            mkdir(str_replace('/', DIRECTORY_SEPARATOR, $d), 0777, true);
        }
        file_put_contents($ann.'/Films/Film.mp4', 'FILM-BYTES-0123456789');
        file_put_contents($ann.'/Music/Song.mp3', 'SONG-BYTES');
        file_put_contents($ann.'/Films/notes.txt', 'not media');
        file_put_contents($ann.'/Films/.hidden.mp4', 'hidden');
        file_put_contents($bo.'/Secret/bo.mp4', 'BO-ONLY');
        // A link inside Ann's folder that leads to Bo's folder. Where the host cannot make one, the rest still runs.
        @symlink($bo, $ann.DIRECTORY_SEPARATOR.'Films'.DIRECTORY_SEPARATOR.'to-bo');

        $this->boA = (string) $this->person('bo@example.test')->id;
        $rows = [[$this->boA, $bo]];
        if ($annHasOne) {
            $rows[] = [(string) $this->annA->id, $ann];
        }
        foreach ($rows as [$user, $root]) {
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $user, 'provider' => 'media',
                'config' => json_encode(['root_path' => $root]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function removeTree(string $dir): void
    {
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_link($full) || ! is_dir($full)) {
                @unlink($full) || @rmdir($full);
            } else {
                $this->removeTree($full);
            }
        }
        @rmdir($dir);
    }

    /** The satellite's service, signing with the satellite's key. */
    private function bMedia(): MainMedia
    {
        return new MainMedia($this->bClient, app(PersonalMediaFolder::class));
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function listOnB(string $path): array
    {
        return $this->onB(fn () => $this->bMedia()->list(User::query()->findOrFail($this->annB), $path));
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function playOnB(string $path): array
    {
        return $this->onB(fn () => $this->bMedia()->play(User::query()->findOrFail($this->annB), $path));
    }

    private function wireOnB(): string
    {
        return (string) $this->onB(fn () => DB::table('peer_links')->where('direction', 'outgoing')->where('status', 'active')->value('wire_id'));
    }

    public function test_the_satellite_lists_the_owners_library_on_the_main_box_under_the_grant(): void
    {
        $this->mediaLibraries();
        $this->join();

        [$status, $top] = $this->listOnB('');
        $this->assertSame(200, $status, json_encode($top));
        $this->assertSame('', $top['path']);
        $this->assertSame([['Films', true, 'folder'], ['Music', true, 'folder']], array_map(fn ($i) => [$i['name'], $i['dir'], $i['kind']], $top['items']));

        // The same shape the Media page lists. Hidden names, links and files a player cannot open are left out.
        [$status, $films] = $this->listOnB('Films');
        $this->assertSame(200, $status);
        $this->assertSame('Films', $films['path']);
        $this->assertSame([
            ['art' => null, 'name' => 'Old', 'dir' => true, 'path' => 'Films/Old', 'kind' => 'folder', 'size' => null],
            ['art' => null, 'name' => 'Film.mp4', 'dir' => false, 'path' => 'Films/Film.mp4', 'kind' => 'video', 'size' => 21],
        ], $films['items']);
        $this->assertStringNotContainsString('BO-ONLY', json_encode($films));

        // Exactly the link, the op and the path crossed.
        $bodies = Http::recorded(fn (OutgoingRequest $req) => str_ends_with($req->url(), MainMedia::WIRE_PATH))->map(fn ($pair) => json_decode($pair[0]->body(), true))->values()->all();
        $keys = array_keys($bodies[1]);
        sort($keys);
        $this->assertSame(['link', 'op', 'path'], $keys);

        // The main box answers Ann's own satellite only while the grant stands.
        DB::table('consent_grants')->where('what_id', 'media_library')->update(['status' => 'withdrawn']);
        [$status, $refused] = $this->listOnB('');
        $this->assertSame(403, $status);
        $this->assertSame('c_personal.mmb_refused', $refused['message_key']);
    }

    public function test_the_main_box_refuses_an_unsigned_unknown_or_inactive_link_and_a_path_outside_the_library(): void
    {
        $this->mediaLibraries();
        $this->join();
        $body = ['link' => (string) Str::uuid(), 'op' => 'list', 'path' => ''];

        // No signature.
        $this->assertContains($this->postJson(MainMedia::WIRE_PATH, $body)->getStatusCode(), [401, 403]);
        // Signed by the satellite, under a link that does not exist.
        $this->assertSame(403, $this->bClient->post(self::A_URL, MainMedia::WIRE_PATH, $body)->status());
        // A request this route does not know.
        $wire = $this->wireOnB();
        $this->assertSame(422, $this->bClient->post(self::A_URL, MainMedia::WIRE_PATH, ['link' => $wire, 'op' => 'delete', 'path' => ''])->status());

        // Path traversal, an absolute path and a link that leads outside are refused by the one helper of the local page.
        foreach (['../bo/Secret', 'Films/../../bo/Secret', '..', $this->mediaBase.DIRECTORY_SEPARATOR.'bo', 'Films/to-bo', "Films\0"] as $path) {
            $res = $this->bClient->post(self::A_URL, MainMedia::WIRE_PATH, ['link' => $wire, 'op' => 'list', 'path' => $path]);
            $this->assertSame(404, $res->status(), $path);
            $this->assertStringNotContainsString('bo.mp4', $res->body());
        }
        [$status, $out] = $this->listOnB('../bo/Secret');
        $this->assertSame(404, $status);
        $this->assertSame('c_personal.mmb_not_found', $out['message_key']);

        // The link is ended on the main box: refused.
        DB::table('peer_links')->where('direction', 'incoming')->update(['status' => 'ended']);
        $this->assertSame(403, $this->bClient->post(self::A_URL, MainMedia::WIRE_PATH, ['link' => $wire, 'op' => 'list', 'path' => ''])->status());
    }

    public function test_another_persons_library_is_never_reachable(): void
    {
        // Ann has no library on the main box. Bo has one.
        $this->mediaLibraries(false);
        $this->join();
        $wire = $this->wireOnB();

        // A body that names Bo changes nothing: the link names the person.
        $res = $this->bClient->post(self::A_URL, MainMedia::WIRE_PATH, ['link' => $wire, 'op' => 'list', 'path' => 'Secret', 'user' => $this->boA, 'person' => $this->boA]);
        $this->assertSame(409, $res->status());
        $this->assertSame('no_library', $res->json('state'));
        $this->assertStringNotContainsString('bo.mp4', $res->body());
        $play = $this->bClient->post(self::A_URL, MainMedia::WIRE_PATH, ['link' => $wire, 'op' => 'play', 'path' => 'Secret/bo.mp4', 'user' => $this->boA]);
        $this->assertSame(409, $play->status());
        $this->assertArrayNotHasKey('address', (array) $play->json());

        [$status, $out] = $this->listOnB('Secret');
        $this->assertSame(409, $status);
        $this->assertSame('c_personal.mmb_no_library', $out['message_key']);

        // A link of Ann that is not an own-box link reads nothing.
        DB::table('peer_links')->where('direction', 'incoming')->update(['own_box' => false]);
        $this->assertSame('not_own_box', $this->bClient->post(self::A_URL, MainMedia::WIRE_PATH, ['link' => $wire, 'op' => 'list', 'path' => ''])->json('state'));
    }

    public function test_the_play_address_opens_that_one_file_on_the_main_box_and_ends(): void
    {
        $this->mediaLibraries();
        $this->join();
        config(['satellite.media.play_hours' => 6]);

        [$status, $out] = $this->playOnB('Films/Film.mp4');
        $this->assertSame(200, $status, json_encode($out));
        $this->assertSame('video', $out['kind']);
        $this->assertSame('Film.mp4', $out['name']);
        // The address is the main box as the satellite reaches it: the link's peer address.
        $this->assertMatchesRegularExpression('#^'.preg_quote(self::A_URL, '#').'/sound/out/[A-Za-z0-9]{48}$#', $out['address']);
        $path = substr($out['address'], strlen(self::A_URL));

        // The main box serves the file itself, and answers a byte range itself.
        $res = $this->get($path);
        $res->assertOk();
        $this->assertSame(realpath($this->mediaBase.'/ann/Films/Film.mp4'), $res->baseResponse->getFile()->getRealPath());
        $range = $this->get($path, ['Range' => 'bytes=0-3']);
        $this->assertSame(206, $range->getStatusCode());
        $this->assertSame('bytes 0-3/21', $range->headers->get('Content-Range'));

        // The address opens only that file: another token, a changed token or another file are refused.
        [, $song] = $this->playOnB('Music/Song.mp3');
        $this->assertNotSame($out['address'], $song['address']);
        $this->assertSame(realpath($this->mediaBase.'/ann/Music/Song.mp3'), $this->get(substr($song['address'], strlen(self::A_URL)))->baseResponse->getFile()->getRealPath());
        $this->get('/sound/out/'.str_repeat('x', 48))->assertNotFound();
        foreach (['Films/notes.txt', 'Films', '../bo/Secret/bo.mp4', 'Films/to-bo/Secret/bo.mp4', 'Films/Missing.mp4', ''] as $other) {
            [$status, $refused] = $this->playOnB($other);
            $this->assertContains($status, [404, 422], $other);
            $this->assertArrayNotHasKey('address', $refused);
        }

        // After the lifetime the address is closed.
        $this->travel(6 * 60 + 1)->minutes();
        $this->get($path)->assertNotFound();
    }

    public function test_on_the_satellite_only_the_owner_reaches_the_main_box_media_and_a_silent_main_box_is_said_plainly(): void
    {
        $this->mediaLibraries();
        $media = $this->onB(fn () => $this->bMedia());
        app()->instance(MainMedia::class, $media);

        // Before the join the owner has no main box link: refused, and nothing is sent.
        $annB = $this->onB(fn () => User::query()->findOrFail($this->annB));
        $this->onB(fn () => $this->actingAs($annB)->getJson('/workspace/media/main/browse')->assertForbidden()->assertJsonPath('message_key', 'c_personal.mmb_not_owner'));
        app('auth')->forgetGuards();

        $this->join();
        $calls = $this->aCalls;

        // Another person signed in on the satellite: 403 for the list and the address.
        $bo = $this->onB(fn () => $this->person('bo-car@example.test'));
        $this->onB(fn () => $this->actingAs($bo)->getJson('/workspace/media/main/browse?path=Films')->assertForbidden());
        $this->onB(fn () => $this->actingAs($bo)->postJson('/workspace/media/main/play', ['path' => 'Films/Film.mp4'])->assertForbidden());
        app('auth')->forgetGuards();
        $this->assertSame($calls, $this->aCalls, 'Nothing reached the main box for another person.');

        // The owner, through the satellite's controller.
        $req = Request::create('/workspace/media/main/browse', 'GET', ['path' => 'Films']);
        $req->setUserResolver(fn () => $annB);
        $list = $this->onB(fn () => (new MainBoxMediaController($media))->browse($req));
        $this->assertSame(200, $list->getStatusCode());
        $this->assertSame('Films/Film.mp4', $list->getData(true)['items'][1]['path']);
        $req = Request::create('/workspace/media/main/play', 'POST', ['path' => 'Films/Film.mp4']);
        $req->setUserResolver(fn () => $annB);
        $play = $this->onB(fn () => (new MainBoxMediaController($media))->play($req));
        $this->assertSame(200, $play->getStatusCode());
        $this->assertStringStartsWith(self::A_URL.'/sound/out/', $play->getData(true)['address']);

        // The main box is out of reach: one try, and a plain sentence.
        $this->aDown = true;
        $before = $this->aAttempts;
        $this->onB(fn () => $this->actingAs($annB)->getJson('/workspace/media/main/browse?path=Films')
            ->assertStatus(504)->assertJsonPath('message_key', 'c_personal.mmb_no_answer')->assertJsonPath('message', 'The main box did not answer. Try again later.'));
        app('auth')->forgetGuards();
        $this->assertSame($before + 1, $this->aAttempts, 'One try, no loop.');

        // The Media page offers the main box only on the satellite with the link.
        $this->assertSame(['name' => 'Home box'], $this->onB(fn () => MainMedia::offer($annB)));
        $this->assertNull($this->onB(fn () => MainMedia::offer($bo)));
        $this->assertNull(MainMedia::offer($this->annA), 'A full node offers no main box.');
        $this->actingAs($this->annA)->get('/workspace/media')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Media')->where('main_box', null));
    }
}
