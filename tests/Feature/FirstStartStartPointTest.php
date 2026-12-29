<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Backup\BackupStore;
use App\Services\Backup\PeopleBackup;
use App\Services\Federation\FederationClient;
use App\Services\Federation\FederationDiscoveryService;
use App\Services\FirstStart\BoxFinder;
use App\Services\FirstStart\StartPointAccess;
use App\Services\Links\NodeConnect;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane start-point (S3): the start point of the first start. Runs on the sqlite fixture
 * connection. The network and the other box are faked: the home network answers through
 * Http::fake, the other box is a key pair whose answers come from the faked client and whose
 * messages to this box are signed with that key (as NodeConnectTest).
 *
 * Covered: the bounds of the home-network search, who may call the pre-owner addresses, the join
 * request with its approval and its refusal, the backup listing (folder and file), the restore run
 * as a queued job with its visible state, and the guard for a box that already has an owner.
 */
class FirstStartStartPointTest extends TestCase
{
    use \Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;

    private const BASE = '/first-start/start-point';

    private const WIRE = '/api/federation/node-connect';

    private const OAK = 'https://oak.example.test';

    private const HOME = '192.168.50.23';

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other box.');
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
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('first_run')->nullable();
            $t->uuid('first_run_owner_id')->nullable();
            $t->string('node_kind', 16)->nullable();
            $t->text('node_kind_kits')->nullable();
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
        (require base_path('database/migrations/2026_11_02_120000_create_personal_workspace_tables.php'))->up();
        // Lane S7: the run of the first start, so the join and the restore are walked inside it.
        // Lane GF7: the first start is a guided flow; its runs are rows of flow_runs.
        Schema::dropIfExists('first_start_runs');
        Schema::dropIfExists('flow_runs');
        (require base_path('database/migrations/2027_01_13_100000_create_flow_runs_table.php'))->up();
        \App\Services\FirstStart\FirstStart::forget();
        // A fresh box: links are off, no account, the first run is open.
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm box', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()).'/fssp-'.getmypid().'-'.Str::random(8);
        mkdir($this->tmp, 0700, true);
        config([
            'cga.federation_self_url' => 'https://elm.example.test',
            'cga.lan_url' => null,
            'cga.federation_lan_discovery' => true,
            'cga.federation_lan_discovery_ports' => ['8080'],
            'cga.first_start.max_subnets' => 1,
            'cga.first_start.find_seconds' => 10,
            'cga.first_start.backup_roots' => [$this->tmp.'/drive'],
            'backup.root' => $this->tmp.'/backups', 'backup.people_dir' => $this->tmp.'/backups/people', 'backup.batch_rows' => 2,
            'backup.seal_key' => 'the-seal-key-of-the-old-box-0123456789',
        ]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) $args[1]]));
        $this->app->instance(AuditService::class, $audit);

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->home();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('flow_runs');
        \App\Services\FirstStart\FirstStart::forget();
        (new BackupStore)->remove($this->tmp);
        @(new BackupStore)->remove(storage_path('app/first-start/uploads'));
        parent::tearDown();
    }

    /** The next requests come from a device on the home network. */
    private function home(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => self::HOME]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    // ── Who may call ────────────────────────────────────────────────────────────────────────

    public function test_only_the_first_visitor_on_the_home_network_or_the_owner_may_act(): void
    {
        Http::fake();
        // Anyone reads the public identity of the box. Nothing else.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->getJson(self::BASE.'/state')->assertOk()->assertJsonPath('box.name', 'Elm box')->assertJsonPath('box.kind', 'full')
            ->assertJsonPath('owner_exists', false)->assertJsonPath('can_act', false)->assertJsonPath('home_network', false);
        // From outside the home network every action is refused, before an owner exists too.
        $this->postJson(self::BASE.'/find')->assertForbidden();
        $this->postJson(self::BASE.'/join', ['address' => self::OAK])->assertForbidden();
        $this->getJson(self::BASE.'/backups?place=folder')->assertForbidden();
        $this->postJson(self::BASE.'/restore', ['backup' => str_repeat('a', 40)])->assertForbidden();

        // A private socket address with a public hop, or a tunnel header, is not the home network.
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5', 'HTTP_X_FORWARDED_FOR' => '192.168.50.4, 198.51.100.7']);
        $this->postJson(self::BASE.'/find')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5', 'HTTP_CF_CONNECTING_IP' => '192.168.50.4']);
        $this->postJson(self::BASE.'/find')->assertForbidden();
        $this->assertFalse(StartPointAccess::privateAddress('169.254.169.254'));
        $this->assertFalse(StartPointAccess::privateAddress('100.64.1.1'));
        $this->assertTrue(StartPointAccess::privateAddress('fd00::1'));

        // On the home network the first visitor may act.
        $this->home();
        $this->getJson(self::BASE.'/state')->assertOk()->assertJsonPath('can_act', true)->assertJsonPath('home_network', true);

        // Once an account exists, the first visitor is gone: only the signed-in owner acts.
        $this->person('bo@example.test');
        $this->getJson(self::BASE.'/state')->assertOk()->assertJsonPath('owner_exists', true)->assertJsonPath('can_act', false);
        $this->postJson(self::BASE.'/join', ['address' => self::OAK])->assertForbidden();
        $this->getJson(self::BASE.'/backups?place=folder')->assertForbidden();
        $this->actingAs($this->person('bo2@example.test'))->getJson(self::BASE.'/backups?place=folder')->assertForbidden();
        $this->actingAs($this->person('op@example.test', true))->getJson(self::BASE.'/backups?place=folder')->assertOk();
    }

    // ── Find a box ──────────────────────────────────────────────────────────────────────────

    public function test_the_search_reads_only_the_home_range_and_shows_what_each_box_reports(): void
    {
        $kitchen = (string) Str::uuid();
        Http::fake(function (OutgoingRequest $r) use ($kitchen) {
            if ($r->url() === 'http://192.168.50.7:8080/.well-known/cga-federation') {
                return Http::response(['protocol' => 'cga-federation', 'version' => 1, 'server_id' => $kitchen, 'name' => 'Kitchen box',
                    'node_kind' => 'full', 'accepting_joins' => true, 'federation_self_url' => 'https://kitchen.example.test'], 200);
            }
            if ($r->url() === 'http://192.168.50.9:8080/.well-known/cga-federation') {
                // A box that gives no name and no kind is shown by its address only.
                return Http::response(['protocol' => 'cga-federation', 'server_id' => (string) Str::uuid()], 200);
            }
            if ($r->url() === 'http://192.168.50.11:8080/.well-known/cga-federation') {
                return Http::response(['protocol' => 'something-else', 'server_id' => (string) Str::uuid(), 'name' => 'Printer'], 200);
            }

            return Http::response('', 404);
        });

        $res = $this->postJson(self::BASE.'/find')->assertOk()->assertJsonPath('looked_at', ['192.168.50.0/24'])->assertJsonPath('error', null);
        $boxes = collect($res->json('boxes'))->keyBy('address');
        $this->assertSame(['http://192.168.50.7:8080', 'http://192.168.50.9:8080'], $boxes->keys()->sort()->values()->all());
        $this->assertSame(['Kitchen box', 'full', 'https://kitchen.example.test', strtolower($kitchen)],
            [$boxes['http://192.168.50.7:8080']['name'], $boxes['http://192.168.50.7:8080']['kind'], $boxes['http://192.168.50.7:8080']['stated_address'], $boxes['http://192.168.50.7:8080']['server_id']]);
        $this->assertSame([null, null], [$boxes['http://192.168.50.9:8080']['name'], $boxes['http://192.168.50.9:8080']['kind']]);

        // Bounds: one /24 of the caller, the one sweep port, the well-known path only, nothing else.
        $sent = [];
        Http::assertSent(function (OutgoingRequest $r) use (&$sent) {
            $sent[] = $r->url();

            return true;
        });
        $this->assertLessThanOrEqual(256, count($sent));
        foreach ($sent as $url) {
            $this->assertMatchesRegularExpression('#^http://192\.168\.50\.\d{1,3}:8080/\.well-known/cga-federation$#', $url);
        }
    }

    public function test_the_search_limits_its_ranges_and_its_time_and_refuses_reserved_typed_addresses(): void
    {
        Http::fake(fn () => Http::response('', 404));
        // At most four ranges, whatever the setting says. Public, loopback and repeated addresses are left out.
        config(['cga.first_start.max_subnets' => 9]);
        $finder = new class(app(FederationDiscoveryService::class)) extends BoxFinder
        {
            protected function ownAddresses(): array
            {
                return ['127.0.0.1', '8.8.8.8', '10.0.0.4', '10.0.0.9', '10.0.1.4', '172.16.5.5', '192.168.9.9', '192.168.10.1'];
            }
        };
        $this->assertSame(['192.168.50.0/24', '10.0.0.0/24', '10.0.1.0/24', '172.16.5.0/24'], $finder->subnets(self::HOME));

        // The app runs in a container and the installer wrote the home address: the home range goes first,
        // and the range of the container is not searched, also when the box's own screen asks.
        config(['cga.lan_url' => 'http://192.168.1.50:8080']);
        $inside = new class(app(FederationDiscoveryService::class)) extends BoxFinder
        {
            public array $own = ['127.0.0.1', '172.18.0.5'];

            protected function ownAddresses(): array
            {
                return $this->own;
            }
        };
        $this->assertSame(['192.168.1.0/24'], $inside->subnets('172.18.0.1'));
        $this->assertSame(['192.168.1.0/24', '192.168.50.0/24'], $inside->subnets(self::HOME));
        // The app runs on the box itself: every network of the box counts.
        $inside->own = ['192.168.1.50', '10.0.0.4'];
        $this->assertSame(['192.168.1.0/24', '10.0.0.0/24'], $inside->subnets(null));
        // Without the installer's address the ranges stay as they were.
        config(['cga.lan_url' => null]);
        $inside->own = ['172.18.0.5'];
        $this->assertSame(['172.18.0.0/24'], $inside->subnets('172.18.0.1'));
        config(['cga.first_start.find_seconds' => 999]);
        $this->assertSame(30, app(BoxFinder::class)->budget());

        // A sweep whose deadline has passed sends nothing.
        $this->assertSame([], app(FederationDiscoveryService::class)->discoverOnLan('192.168.50.0/24', microtime(true) - 1));
        Http::assertNothingSent();

        // A typed loopback, link-local or shared address is never read.
        foreach (['127.0.0.1:8080', 'http://169.254.169.254', 'http://100.64.0.1:8080', 'http://[::1]:8080'] as $typed) {
            $this->postJson(self::BASE.'/find', ['address' => $typed])->assertOk()->assertJsonPath('error', 'no_box')->assertJsonPath('boxes', []);
        }
        Http::assertNothingSent();
        $this->postJson(self::BASE.'/find', ['address' => 'ftp://box'])->assertOk()->assertJsonPath('error', 'address');
    }

    public function test_a_typed_home_address_is_read_once_per_form(): void
    {
        $id = (string) Str::uuid();
        Http::fake(function (OutgoingRequest $r) use ($id) {
            return $r->url() === 'http://192.168.50.40:8080/.well-known/cga-federation'
                ? Http::response(['protocol' => 'cga-federation', 'server_id' => $id, 'name' => 'Den', 'node_kind' => 'satellite'], 200)
                : Http::response('', 404);
        });
        $this->postJson(self::BASE.'/find', ['address' => '192.168.50.40'])->assertOk()
            ->assertJsonPath('error', null)->assertJsonPath('boxes.0.address', 'http://192.168.50.40:8080')
            ->assertJsonPath('boxes.0.name', 'Den')->assertJsonPath('boxes.0.kind', 'satellite');
        // https, then http, then http on the sweep port: three reads at most.
        Http::assertSentCount(3);
    }

    // ── Join ────────────────────────────────────────────────────────────────────────────────

    private function keys(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return ['public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'secret' => sodium_crypto_sign_secretkey($pair)];
    }

    private function fakeOak(array $node, bool &$ownerConfirmed): void
    {
        $payload = (string) json_encode([
            'protocol' => 'cga-reach', 'version' => 1, 'server_id' => $node['server_id'], 'public_key' => $node['public'],
            'name' => 'oak.example', 'addresses' => [['transport' => 'https', 'url' => self::OAK]], 'datastores' => [], 'peers' => [],
            'issued_at' => now()->timestamp, 'expires_at' => now()->timestamp + 3600,
        ], JSON_UNESCAPED_SLASHES);
        $envelope = ['protocol' => 'cga-reach', 'version' => 1, 'server_id' => $node['server_id'], 'payload' => $payload,
            'signature' => sodium_bin2base64(sodium_crypto_sign_detached($payload, $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL)];
        Http::fake(function (OutgoingRequest $r) use ($node, $envelope, &$ownerConfirmed) {
            if ($r->url() === self::OAK.'/.well-known/cga-reach') {
                return Http::response($envelope, 200);
            }
            if ($r->url() !== self::OAK.self::WIRE) {
                return Http::response([], 404);
            }
            $body = json_decode($r->body(), true) ?: [];
            if (($body['type'] ?? '') === 'confirm' && $ownerConfirmed) {
                $theirs = NodeConnect::fingerprint($node['public'], (string) $body['public_key']);
                $proof = sodium_crypto_sign_detached(NodeConnect::proofText($body['wire_id'], $theirs, $node['server_id']), $node['secret']);

                return Http::response(['state' => 'approved', 'confirmed' => true, 'proof' => sodium_bin2base64($proof, SODIUM_BASE64_VARIANT_ORIGINAL)], 200);
            }

            return Http::response(['state' => 'pending'], 200);
        });
    }

    /** The other box sends one signed connect message to this box. */
    private function fromOak(array $node, array $body): TestResponse
    {
        $body += ['server_id' => $node['server_id'], 'public_key' => $node['public']];
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::WIRE, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', self::WIRE, server: [
            'REMOTE_ADDR' => '198.51.100.20', 'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'HTTP_X_FEDERATION_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    public function test_a_box_without_an_owner_asks_to_join_and_the_link_starts_on_approval(): void
    {
        $oak = ['server_id' => (string) Str::uuid()] + $this->keys();
        $oakConfirmed = false;
        $this->fakeOak($oak, $oakConfirmed);

        // The request goes out. Links were off: the request switches them on, as the owner's button does.
        $res = $this->postJson(self::BASE.'/join', ['address' => self::OAK])->assertOk()->assertJsonPath('stage', 'compare')->assertJsonPath('error', null);
        $row = DB::table('node_connections')->first();
        $this->assertSame(['outgoing', 'pending', null, null], [$row->direction, $row->status, $row->started_by_user_id, $row->owed]);
        $this->assertTrue((bool) DB::table('instance_settings')->value('federation_enabled'));
        $mine = (string) DB::table('instance_settings')->value('public_key');
        $res->assertJsonPath('connection.fingerprint', NodeConnect::fingerprint($oak['public'], $mine));
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === self::OAK.self::WIRE && (json_decode($r->body(), true)['type'] ?? '') === 'request');

        // The person here says the digits match. No link until the other owner approves.
        $this->postJson(self::BASE."/join/{$row->id}/confirm")->assertOk()->assertJsonPath('stage', 'waiting');
        $this->assertSame([null, null], [DB::table('node_connections')->value('confirmed_by_user_id'), DB::table('node_connections')->value('confirmed_by_name')]);
        $this->assertSame(0, DB::table('federation_peers')->count());
        $this->getJson(self::BASE."/join/{$row->id}")->assertOk()->assertJsonPath('stage', 'waiting');

        // The owner of the other box approves on its own page. The next read, a few seconds later, learns it.
        $oakConfirmed = true;
        $this->travel(10)->seconds();
        $this->getJson(self::BASE."/join/{$row->id}")->assertOk()->assertJsonPath('stage', 'joined')
            ->assertJsonPath('peer_id', (string) DB::table('federation_peers')->value('id'));
        $peer = DB::table('federation_peers')->first();
        $this->assertSame([strtolower($oak['server_id']), 'trust_established', self::OAK], [strtolower((string) $peer->server_id), $peer->status, $peer->url]);
    }

    public function test_a_refusal_on_the_other_box_ends_the_request_without_a_link(): void
    {
        $oak = ['server_id' => (string) Str::uuid()] + $this->keys();
        $oakConfirmed = false;
        $this->fakeOak($oak, $oakConfirmed);
        $this->postJson(self::BASE.'/join', ['address' => self::OAK])->assertOk();
        $row = DB::table('node_connections')->first();

        $this->fromOak($oak, ['type' => 'refuse', 'wire_id' => $row->wire_id, 'reason' => 'refused'])->assertOk();
        $this->home();
        $this->getJson(self::BASE."/join/{$row->id}")->assertOk()->assertJsonPath('stage', 'refused')->assertJsonPath('peer_id', null);
        $this->assertSame(['refused', 'there'], [DB::table('node_connections')->value('status'), DB::table('node_connections')->value('refused_side')]);
        $this->postJson(self::BASE."/join/{$row->id}/confirm")->assertStatus(422);
        $this->assertSame(0, DB::table('federation_peers')->count());

        // Digits that do not match end a new request here, and the other box is told.
        $this->postJson(self::BASE.'/join', ['address' => self::OAK])->assertOk()->assertJsonPath('stage', 'compare');
        $id = (string) DB::table('node_connections')->where('status', 'pending')->value('id');
        $this->postJson(self::BASE."/join/$id/cancel", ['mismatch' => true])->assertOk()->assertJsonPath('stage', 'refused');
        $this->assertSame('mismatch', DB::table('node_connections')->where('id', $id)->value('reason'));
        Http::assertSent(fn (OutgoingRequest $r) => (json_decode($r->body(), true)['type'] ?? '') === 'refuse');
        $this->assertSame(0, DB::table('federation_peers')->count());
    }

    // ── Restore ─────────────────────────────────────────────────────────────────────────────

    /** Two people with five tasks and a people backup of them on an attached drive. Then the box is emptied. */
    private function backupOnDrive(): string
    {
        foreach (['ann@example.test' => 3, 'bo@example.test' => 2] as $email => $tasks) {
            $id = $this->person($email, $email === 'ann@example.test')->id;
            for ($i = 0; $i < $tasks; $i++) {
                DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'title' => "task $i of $email", 'status' => 'open', 'priority' => 3, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $dir = $this->tmp.'/drive/old-box/20270101T000000Z';
        app(PeopleBackup::class)->dump($dir);
        DB::table('personal_tasks')->delete();
        DB::table('users')->delete();

        return $dir;
    }

    public function test_backups_are_listed_from_a_drive_and_from_a_picked_file(): void
    {
        $dir = $this->backupOnDrive();
        Http::fake();

        $res = $this->getJson(self::BASE.'/backups?place=folder')->assertOk()->assertJsonCount(1, 'backups')->assertJsonPath('owner_exists', false);
        $b = $res->json('backups.0');
        $this->assertSame(['folder', '20270101T000000Z', 2, 7, true, true], [$b['place'], $b['label'], $b['people'], $b['rows'], $b['sealed'], $b['key_fits']]);
        $this->assertArrayNotHasKey('dir', $b); // the folder path stays on the box
        $this->assertNotNull($b['made_at']);
        $this->assertContains(['table' => 'personal_tasks', 'rows' => 5], $b['tables']);

        // A picked file: an archive of the backup folder.
        $tar = $this->tmp.'/picked.tar';
        (new \PharData($tar))->buildFromDirectory($dir);
        $file = new UploadedFile($tar, 'backup.tar', null, null, true);
        $this->post(self::BASE.'/backups/upload', ['file' => $file], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('backup.place', 'file')->assertJsonPath('backup.people', 2)->assertJsonPath('backup.rows', 7);
        $this->getJson(self::BASE.'/backups?place=file')->assertOk()->assertJsonCount(1, 'backups');

        // An archive with a file that is not part of a backup is refused whole.
        $bad = $this->tmp.'/bad.tar';
        $p = new \PharData($bad);
        $p->addFromString('manifest.json', '{}');
        $p->addFromString('notes.txt', 'hello');
        $this->post(self::BASE.'/backups/upload', ['file' => new UploadedFile($bad, 'bad.tar', null, null, true)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error', 'entries');
        $this->post(self::BASE.'/backups/upload', ['file' => UploadedFile::fake()->createWithContent('backup.rar', 'x')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error', 'archive');
    }

    public function test_a_restore_runs_as_a_job_with_visible_state_and_needs_a_confirm_once_an_owner_exists(): void
    {
        $this->backupOnDrive();
        Http::fake();
        $id = $this->getJson(self::BASE.'/backups?place=folder')->json('backups.0.id');

        // On a new box the key of this box does not open the backup: the key of the old box is asked for.
        config(['backup.seal_key' => 'the-seal-key-of-the-new-box-9876543210']);
        $this->getJson(self::BASE.'/backups?place=folder')->assertJsonPath('backups.0.key_fits', false);
        $this->postJson(self::BASE.'/restore', ['backup' => $id])->assertStatus(422)->assertJsonPath('error', 'key_needed');
        $this->postJson(self::BASE.'/restore', ['backup' => $id, 'key' => 'not-the-key-of-any-box-at-all'])->assertStatus(422)->assertJsonPath('error', 'key_wrong');
        $this->postJson(self::BASE.'/restore', ['backup' => str_repeat('f', 40)])->assertNotFound();

        // The run: queued (sync queue here), read in batches of two rows, state visible by its token.
        $res = $this->postJson(self::BASE.'/restore', ['backup' => $id, 'key' => 'the-seal-key-of-the-old-box-0123456789'])->assertStatus(202);
        $run = (string) $res->json('run');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $run);
        $state = $this->getJson(self::BASE."/restore/$run")->assertOk()->json('state');
        $this->assertSame(['done', 'new', 7, []], [$state['state'], $state['mode'], $state['rows_done'], $state['problems']]);
        $this->assertContains(['table' => 'personal_tasks', 'want' => 5, 'read' => 5, 'written' => 5, 'kept' => 0], $state['tables']);
        $this->assertStringNotContainsString('the-seal-key', (string) json_encode($state)); // the key is never in the state
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame(5, DB::table('personal_tasks')->count());
        // The state is read only from the home network or by the owner.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->getJson(self::BASE."/restore/$run")->assertForbidden();
        $this->home();

        // The box has an owner now. A guest is refused. The owner must confirm, and only absent rows are added.
        $this->postJson(self::BASE.'/restore', ['backup' => $id, 'key' => 'the-seal-key-of-the-old-box-0123456789'])->assertForbidden();
        $owner = User::query()->where('email', 'ann@example.test')->firstOrFail();
        DB::table('personal_tasks')->where('title', 'task 0 of ann@example.test')->delete();
        $this->actingAs($owner)->postJson(self::BASE.'/restore', ['backup' => $id, 'key' => 'the-seal-key-of-the-old-box-0123456789'])
            ->assertStatus(422)->assertJsonPath('error', 'confirm_needed');
        $this->assertSame(4, DB::table('personal_tasks')->count());
        $run = (string) $this->actingAs($owner)->postJson(self::BASE.'/restore', ['backup' => $id, 'key' => 'the-seal-key-of-the-old-box-0123456789', 'confirm' => true])
            ->assertStatus(202)->json('run');
        $state = $this->actingAs($owner)->getJson(self::BASE."/restore/$run")->assertOk()->json('state');
        $this->assertSame(['done', 'missing'], [$state['state'], $state['mode']]);
        $this->assertContains(['table' => 'personal_tasks', 'want' => 5, 'read' => 5, 'written' => 1, 'kept' => 4], $state['tables']);
        $this->assertSame(5, DB::table('personal_tasks')->count());
        $this->assertSame(2, DB::table('users')->count());
    }

    // ── Lane S7: the two other start points, walked inside the first start ──────────────────

    public function test_the_join_start_point_walked_inside_the_first_start(): void
    {
        // Start point: join a box of the household. Then find, ask, compare, wait, approved.
        $this->fsAnswer('start', ['choice' => 'join'])->assertOk()->assertJsonPath('answers.start.choice', 'join');
        $this->fsAt('find')->assertOk();
        $oak = ['server_id' => (string) Str::uuid()] + $this->keys();
        $oakConfirmed = false;
        $this->fakeOak($oak, $oakConfirmed);
        $this->postJson(self::BASE.'/join', ['address' => self::OAK])->assertOk()->assertJsonPath('stage', 'compare');
        $row = DB::table('node_connections')->first();
        $this->postJson(self::BASE."/join/{$row->id}/confirm")->assertOk()->assertJsonPath('stage', 'waiting');
        $oakConfirmed = true;
        $this->travel(10)->seconds();
        $joined = $this->getJson(self::BASE."/join/{$row->id}")->assertOk()->assertJsonPath('stage', 'joined')->json();

        // The find screen keeps what the other box reported; a reload resumes on it with the recap.
        $answer = ['joined' => true, 'name' => 'oak.example', 'address' => self::OAK, 'kind' => 'full', 'peer_id' => $joined['peer_id']];
        $this->fsAnswer('find', $answer)->assertOk();
        $this->fsState()->assertOk()->assertJsonPath('variant', 'box')->assertJsonPath('at', 'find')
            ->assertJsonPath('answers.start.choice', 'join')->assertJsonPath('answers.find.joined', true)->assertJsonPath('answers.find.peer_id', $joined['peer_id']);
        $this->assertSame(1, DB::table('federation_peers')->where('status', 'trust_established')->count());
        // The next screen is "who" (the engine's Next); the box still has no account, so the first start stays open.
        $this->postJson(self::FS.'/next', ['from' => 'find'])->assertOk()->assertJsonPath('at', 'who');
        $this->assertTrue(\App\Services\FirstStart\FirstStart::forced(Request::create('/civic')));
    }

    public function test_the_restore_start_point_walked_inside_the_first_start_ends_the_box_run(): void
    {
        $this->backupOnDrive();
        Http::fake();
        $this->fsAnswer('start', ['choice' => 'restore'])->assertOk()->assertJsonPath('answers.start.choice', 'restore');
        $this->fsAt('restore')->assertOk();

        $id = $this->getJson(self::BASE.'/backups?place=folder')->assertOk()->json('backups.0.id');
        $run = (string) $this->postJson(self::BASE.'/restore', ['backup' => $id])->assertStatus(202)->json('run');
        $this->assertSame('done', $this->getJson(self::BASE."/restore/$run")->assertOk()->json('state.state'));
        $this->assertSame(2, DB::table('users')->count());

        // The restore ends the box run: the people of the backup are back and sign in with their accounts.
        $box = DB::table('flow_runs')->where('flow_id', 'first-start')->where('holder', 'box')->first();
        $this->assertNotNull($box->finished_at);
        $this->assertTrue(json_decode((string) $box->answers, true)['restore']['restored']);
        $this->assertFalse(\App\Services\FirstStart\FirstStart::forced(Request::create('/civic')));
        $this->fsState()->assertForbidden();

        // The restored owner signs in. Opening the first start again shows the restore as done, at the same screen.
        $ann = User::query()->where('email', 'ann@example.test')->firstOrFail();
        app(\App\Services\FirstStart\FirstStart::class)->restoredBox(); // safe twice
        $this->assertSame(1, DB::table('flow_runs')->where('holder', 'box')->count());
        // The run is handed to the owner: the same row, on the list it ran, finished.
        $this->actingAs($ann)->fsState()->assertOk()->assertJsonPath('variant', 'box')->assertJsonPath('finished', true)
            ->assertJsonPath('at', 'restore')->assertJsonPath('answers.restore.restored', true)->assertJsonPath('answers.start.choice', 'restore');
        $this->assertSame(0, DB::table('flow_runs')->where('holder', 'box')->count());
        $this->assertSame(1, DB::table('flow_runs')->where('holder', 'person:'.$ann->id)->count());

        // Lane GF10: the restore job calls it once more after the owner took the run (a retried job):
        // no new box run is made and the owner's run is unchanged.
        $taken = DB::table('flow_runs')->where('holder', 'person:'.$ann->id)->first();
        $all = DB::table('flow_runs')->count();
        app(\App\Services\FirstStart\FirstStart::class)->restoredBox();
        $this->assertSame(0, DB::table('flow_runs')->where('holder', 'box')->count());
        $this->assertSame($all, DB::table('flow_runs')->count());
        $this->assertEquals($taken, DB::table('flow_runs')->where('holder', 'person:'.$ann->id)->first());
    }

    /**
     * W-0837: a restore in the first start finishes the box setup, not only the sign-in. The person
     * halves of the setup steps travel in the backup; the box half (kind, owner, ready) is what the
     * restore makes. The restored owner signs in with the earlier password, and the setup shows done
     * for every step the backup holds.
     */
    public function test_a_restore_in_the_first_start_finishes_the_box_setup_for_every_step_the_backup_holds(): void
    {
        Schema::dropIfExists('setup_progress');
        (require base_path('database/migrations/2026_12_16_120000_create_setup_progress.php'))->up();
        // The end of the setup writes its notes (FirstRun::finish).
        Schema::table('instance_settings', fn ($t) => $t->text('setup_completion_notes')->nullable());
        // Person steps whose state is the stored row: the backup holds their answer.
        $held = ['S1.1', 'S1.5', 'S8.4a', 'S8.6'];
        $old = [];
        foreach (['ann@example.test' => true, 'bo@example.test' => false] as $email => $operator) {
            $old[$email] = $this->person($email, $operator);
            foreach ($operator ? $held : ['S1.1'] as $step) {
                DB::table('setup_progress')->insert(['id' => (string) Str::uuid(), 'scope' => 'person', 'subject' => $old[$email]->id,
                    'step_id' => $step, 'state' => 'done', 'summary' => 'old box', 'run_count' => 1, 'done_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $dir = $this->tmp.'/drive/old-box/20270101T000000Z';
        $manifest = app(PeopleBackup::class)->dump($dir);
        $this->assertSame(5, $manifest['tables']['setup_progress']['rows'], 'the backup holds the person halves of the setup');
        DB::table('setup_progress')->delete();
        DB::table('users')->delete();
        $this->assertNull(DB::table('instance_settings')->value('setup_completed_at'));

        Http::fake();
        $this->fsAnswer('start', ['choice' => 'restore'])->assertOk();
        $this->fsAt('restore')->assertOk();
        $id = $this->getJson(self::BASE.'/backups?place=folder')->assertOk()->json('backups.0.id');
        $run = (string) $this->postJson(self::BASE.'/restore', ['backup' => $id])->assertStatus(202)->json('run');
        $this->assertSame('done', $this->getJson(self::BASE."/restore/$run")->assertOk()->json('state.state'));

        // The box setup is finished: the kind, the owner (the restored operator) and the end of the setup.
        $settings = \App\Models\InstanceSettings::current();
        $this->assertTrue($settings->isSetupComplete());
        $this->assertSame($old['ann@example.test']->id, (string) $settings->first_run_owner_id);
        $record = \App\Services\Node\FirstRun::record($settings);
        $this->assertNotEmpty($record['kind_at']);
        $this->assertNotEmpty($record['restored_at']);
        $this->assertNotEmpty($record['finished_at']);
        $this->assertSame(5, DB::table('setup_progress')->where('scope', 'person')->count(), 'the person halves came back');

        // The restored owner signs in with the earlier password.
        auth()->logout();
        $this->post('/login', ['email' => 'ann@example.test', 'password' => 'pw']);
        $this->assertAuthenticatedAs(User::query()->where('email', 'ann@example.test')->firstOrFail());
        $ann = User::query()->where('email', 'ann@example.test')->firstOrFail();
        $this->assertFalse(\App\Services\FirstStart\FirstStart::forced(Request::create('/workspace')));

        // The box setup shows done for every step the backup holds, and for the box half the restore made.
        $progress = app(\App\Services\Setup\SetupProgress::class);
        foreach (['S1.2', 'S1.3', 'S1.4', ...$held] as $step) {
            $this->assertSame('done', $progress->state($step, $ann), $step);
        }
        $bo = User::query()->where('email', 'bo@example.test')->firstOrFail();
        $this->assertSame('done', $progress->state('S1.1', $bo), 'the second person: their half came back too');

        // Safe twice: a second call changes nothing.
        $before = DB::table('instance_settings')->first();
        app(\App\Services\FirstStart\FirstStart::class)->restoredBox();
        $this->assertEquals($before, DB::table('instance_settings')->first());
    }

    public function test_the_caller_address_comes_from_the_device_on_the_home_network(): void
    {
        $r = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '172.18.0.5', 'HTTP_X_FORWARDED_FOR' => '192.168.7.30']);
        $this->assertTrue(StartPointAccess::local($r));
        $this->assertSame('192.168.7.30', StartPointAccess::callerIpv4($r));
        $this->assertNull(StartPointAccess::callerIpv4(Request::create('/', 'GET', server: ['REMOTE_ADDR' => '127.0.0.1'])));
    }
}
