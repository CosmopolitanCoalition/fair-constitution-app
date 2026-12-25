<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Network\PrivateNetworkTools;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\PrivateNetwork\MeetingPoint;
use App\Services\PrivateNetwork\NetworkPolicy;
use App\Services\PrivateNetwork\PrivateNetwork;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-1112 - the private network between linked boxes: the meeting point, the one-time keys, the rules and the
 * move of the role. The program Headscale is a stand-in in memory behind the HTTP client, and so are the other
 * boxes. No program starts and no address is asked. Runs on the sqlite fixture connection.
 */
class PrivateNetworkTest extends TestCase
{
    private const WIRE = '/api/federation/private-network';

    private const ADMIN = 'sample-admin-key-for-tests-only';

    private string $dir;

    /** The stand-in for Headscale: what it holds, and every call in order. */
    private array $nodes = [];

    private ?string $policy = null;

    private array $calls = [];

    private array $keys = [];

    private bool $works = true;

    private bool $takesPolicy = true;

    /** What the other boxes answer: address of the box => a list of answers by message type, or null for no answer. */
    private array $others = [];

    /** Every message this box sent to another box: [address, body]. */
    private array $sent = [];

    /** Whether the public address of another meeting point answers. */
    private array $up = [];

    protected function setUp(): void
    {
        parent::setUp();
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['join_link_events', 'peer_links', 'join_requests', 'node_bundle_requests', 'node_network_members', 'node_network'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_12_17_150000_instance_settings_tree_name',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_110000_create_node_bundle_requests', '2027_01_24_170000_node_bundle_requests_lease', '2027_02_04_100000_create_private_network'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm box', 'map_mode' => 'physical_earth', 'time_mode' => 'real', 'federation_enabled' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $this->dir = sys_get_temp_dir().'/private-network-'.Str::random(10);
        config(['private_network.meeting_dir' => $this->dir.'/meeting', 'private_network.client_dir' => $this->dir.'/net', 'private_network.copy_dir' => $this->dir.'/copy',
            'private_network.public_hostname' => null, 'private_network.api' => 'http://meeting:8080', 'private_network.take_after' => 300, 'cga.broker.tls_path' => $this->dir.'/tls']);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        $this->travelTo(now()->startOfSecond());
        Http::preventStrayRequests();
        Http::fake(fn (OutgoingRequest $r) => $this->network($r));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ── The stand-ins ────────────────────────────────────────────────────────────────────────

    private function network(OutgoingRequest $r)
    {
        $url = $r->url();
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (str_starts_with($url, 'http://meeting:8080')) {
            return $this->headscale($r, $path);
        }
        $at = 'https://'.parse_url($url, PHP_URL_HOST);
        if ($path === '/health') {
            return ($this->up[$at] ?? false) ? Http::response(['status' => 'pass']) : throw new ConnectionException('no answer');
        }
        $this->assertSame(self::WIRE, $path, 'only the one path of the private network is used');
        $body = json_decode($r->body(), true);
        $this->sent[] = [$at, $body];
        $answer = $this->others[$at][$body['type']] ?? null;
        if ($answer === null) {
            throw new ConnectionException('no answer');
        }

        return Http::response(is_callable($answer) ? $answer($body) : $answer);
    }

    private function headscale(OutgoingRequest $r, string $path)
    {
        if (! $this->works) {
            throw new ConnectionException('no answer');
        }
        if ($path === '/health') {
            return Http::response(['status' => 'pass']);
        }
        if ($r->header('Authorization')[0] !== 'Bearer '.self::ADMIN) {
            return Http::response('Unauthorized', 401);
        }
        $this->calls[] = $r->method().' '.$path;
        $in = json_decode($r->body(), true) ?? [];
        if ($path === '/api/v1/policy') {
            if ($r->method() === 'PUT') {
                if (! $this->takesPolicy) {
                    return Http::response(['message' => 'refused'], 500);
                }
                $this->policy = $in['policy'];
            }

            return $this->policy === null ? Http::response(['message' => 'none'], 500) : Http::response(['policy' => $this->policy]);
        }
        if ($path === '/api/v1/node') {
            return Http::response(['nodes' => array_values($this->nodes)]);
        }
        if (preg_match('#^/api/v1/node/(\d+)$#', $path, $m) === 1 && $r->method() === 'DELETE') {
            unset($this->nodes[$m[1]]);

            return Http::response([]);
        }
        if ($path === '/api/v1/preauthkey') {
            $this->keys[] = ['id' => (string) (count($this->keys) + 1), 'tags' => $in['aclTags'], 'reusable' => $in['reusable'], 'ended' => false];

            return Http::response(['preAuthKey' => ['id' => (string) count($this->keys), 'key' => 'sample-join-key-'.count($this->keys)]]);
        }
        if ($path === '/api/v1/preauthkey/expire') {
            $this->keys[((int) $in['id']) - 1]['ended'] = true;

            return Http::response([]);
        }

        return Http::response('not known', 404);
    }

    /** A device comes onto the network of this box with the tag of a box. */
    private function device(int $id, string $serverId, bool $online = true): void
    {
        $this->nodes[(string) $id] = ['id' => (string) $id, 'tags' => [NetworkPolicy::tag($serverId)], 'online' => $online, 'ipAddresses' => ["100.64.0.$id", "fd7a:115c:a1e0::$id"]];
    }

    private function person(bool $operator = true): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sample', 'email' => $id.'@example.org', 'password' => 'x', 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another box with an approved link. */
    private function box(string $name, bool $linked = true): array
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another box.');
        }
        $pair = sodium_crypto_sign_keypair();
        $box = ['name' => $name, 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair), 'pair' => $pair, 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'url' => 'https://'.strtolower($name).'.example.test', 'meeting' => 'https://net.'.strtolower($name).'.example.test', 'network' => (string) Str::uuid()];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $box['server_id'], 'name' => $name.' box', 'url' => $box['url'], 'public_key' => $box['public'],
            'status' => 'trust_established', 'relation' => 'sovereign', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        if ($linked) {
            $this->link($box);
        }

        return $box;
    }

    private function link(array $box): void
    {
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'target_label' => 'Elm box', 'requester_name' => 'Sample', 'direction' => 'incoming', 'kind' => 'community', 'status' => 'active', 'peer_server_id' => $box['server_id'],
            'scopes' => '["members"]', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function unlink(array $box): void
    {
        DB::table('peer_links')->where('peer_server_id', $box['server_id'])->update(['status' => 'ended']);
    }

    private function fromBox(array $box, array $body): TestResponse
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::WIRE, $at, $raw), $box['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', self::WIRE, server: ['HTTP_X_FEDERATION_SERVER_ID' => $box['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $raw);
    }

    private function self(): string
    {
        return strtolower(app(InstanceIdentityService::class)->serverId());
    }

    private function row(): object
    {
        return DB::table('node_network')->first();
    }

    private function tick(): void
    {
        $this->assertSame(0, Artisan::call('node:private-network'), Artisan::output());
    }

    /** This box is the meeting point in use, and its program runs. */
    private function serving(): User
    {
        $op = $this->person();
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertOk();
        $this->assertTrue(app(MeetingPoint::class)->keepKey(self::ADMIN));

        return $op;
    }

    /** What the client program of this box says. */
    private function client(string $state, string $server, string $address = ''): void
    {
        @mkdir($this->dir.'/net', 0755, true);
        file_put_contents($this->dir.'/net/state.json', json_encode(['at' => now()->getTimestamp(), 'state' => $state, 'server' => $server, 'address' => $address]));
    }

    private function open(array $box, string $sealed): array
    {
        $secret = sodium_crypto_box_keypair_from_secretkey_and_publickey(sodium_crypto_sign_ed25519_sk_to_curve25519($box['secret']), sodium_crypto_sign_ed25519_pk_to_curve25519(sodium_crypto_sign_publickey($box['pair'])));

        return json_decode((string) sodium_crypto_box_seal_open(sodium_base642bin($sealed, SODIUM_BASE64_VARIANT_ORIGINAL), $secret), true);
    }

    /** The other box says it is the meeting point, and this box comes onto its network. */
    private function follows(array $box, array $line = []): User
    {
        $op = $this->person();
        $this->fromBox($box, ['type' => 'primary', 'network_id' => $box['network'], 'epoch' => 1, 'url' => $box['meeting'], 'name' => $box['name'], 'followers' => 1])->assertOk()->assertJsonPath('state', 'noted');
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'join', 'node' => $box['server_id']])->assertOk()->assertJsonPath('role', 'member');
        $this->up[$box['meeting']] = true;
        $this->others[$box['url']]['hello'] = ['state' => 'member', 'network_id' => $box['network'], 'epoch' => 1, 'url' => $box['meeting'], 'name' => $box['name'], 'primary' => $box['server_id'], 'successors' => $line];

        return $op;
    }

    // ── The rules ────────────────────────────────────────────────────────────────────────────

    public function test_a_box_reaches_only_the_mesh_port_of_a_box_when_both_say_they_are_linked(): void
    {
        [$a, $b, $c, $d] = array_map(fn ($i) => "0000000$i-0000-4000-8000-000000000000", [1, 2, 3, 4]);
        // a and b say it both. c says that it is linked with a, and a does not say so. d is linked with nobody.
        $p = json_decode(NetworkPolicy::text(NetworkPolicy::build([$a => [$b], $b => [$a, strtoupper($a)], $c => [$a, $b], $d => []])), true);
        $this->assertSame([
            ['src' => ["tag:n-$b"], 'dst' => ["tag:n-$a"], 'ip' => ['tcp:7480']],
            ['src' => ["tag:n-$a"], 'dst' => ["tag:n-$b"], 'ip' => ['tcp:7480']],
        ], $p['grants']);
        $this->assertSame(["tag:n-$a", "tag:n-$b", "tag:n-$c", "tag:n-$d"], array_keys($p['tagOwners']));

        // With no link the text still has rules in it, and they let nothing pass. An empty text would let all pass.
        $this->assertSame('{"tagOwners":{},"grants":[]}', NetworkPolicy::text(NetworkPolicy::build([])));

        // A device of a household reaches the boxes of that household only, and no box reaches a device.
        $h = '000000aa-0000-4000-8000-000000000000';
        $p = NetworkPolicy::build([$a => [$b], $b => [$a], $c => []], [$h => [$a, 'ffffffff-0000-4000-8000-000000000000']]);
        $this->assertSame(['src' => ["tag:h-$h"], 'dst' => ["tag:n-$a"], 'ip' => ['tcp:80', 'tcp:443']], end($p['grants']));
        $this->assertCount(3, $p['grants']);
        $this->assertStringNotContainsString('*', NetworkPolicy::text($p));
    }

    // ── The meeting point ────────────────────────────────────────────────────────────────────

    public function test_the_owner_makes_the_box_a_meeting_point_and_it_uses_no_server_of_tailscale(): void
    {
        $this->actingAs($this->person(false))->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertForbidden();
        $this->assertSame(0, DB::table('node_network')->count());

        $op = $this->person();
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => '203.0.113.4'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertOk()->assertJsonPath('role', 'in_use')->assertJsonPath('host', 'net.elm.example.test');
        $asked = DB::table('node_bundle_requests')->where('action', 'start')->pluck('program')->all();
        $this->assertContains('meeting_point', $asked);
        $this->assertContains('private_net', $asked);

        Artisan::call('node:private-network', ['do' => 'files']);
        $config = (string) file_get_contents($this->dir.'/meeting/etc/config.yaml');
        $this->assertStringContainsString("server_url: https://net.elm.example.test\n", $config);
        $this->assertStringContainsString("  urls: []\n", $config);
        $this->assertStringContainsString("mode: database\n", $config);
        $this->assertStringNotContainsString('tailscale.com', $config);
        $this->assertSame("https://net.elm.example.test\n", file_get_contents($this->dir.'/net/server'));

        // The app needs its key once. The command takes it from its input, and says nothing of it.
        Artisan::call('node:private-network', ['do' => 'key-needed']);
        $this->assertSame('yes', trim(Artisan::output()));
        $this->assertFalse(app(MeetingPoint::class)->keepKey('no'));
        $this->assertTrue(app(MeetingPoint::class)->keepKey(self::ADMIN."\n"));
        Artisan::call('node:private-network', ['do' => 'key-needed']);
        $this->assertSame('no', trim(Artisan::output()));
        $this->assertStringNotContainsString(self::ADMIN, json_encode([DB::table('user_secrets')->get(), DB::table('node_network')->get(), $this->getJson('/node/network/data')->json()]));
        $this->assertSame('', (string) DB::table('user_secrets')->value('hint'));
    }

    public function test_a_linked_box_gets_a_key_that_works_once_after_the_rules_and_nobody_else_can_read_it(): void
    {
        $this->serving();
        $oak = $this->box('Oak');
        $r = $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => false, 'url' => null, 'need_key' => true])->assertOk()->assertJsonPath('state', 'member');
        $this->assertStringNotContainsString('sample-join-key', $r->getContent());
        $in = $this->open($oak, $r->json('key'));
        $this->assertSame(['sample-join-key-1', $this->self(), $oak['server_id']], [$in['key'], $in['from'], $in['to']]);
        $this->assertSame([['id' => '1', 'tags' => [NetworkPolicy::tag($oak['server_id'])], 'reusable' => false, 'ended' => false]], $this->keys);
        // The rules came first, and they let the two boxes reach each other on one port.
        $this->assertLessThan(array_search('POST /api/v1/preauthkey', $this->calls, true), array_search('PUT /api/v1/policy', $this->calls, true));
        $this->tick();
        $this->assertCount(2, json_decode((string) $this->policy, true)['grants']);
        $this->assertStringNotContainsString('sample-join-key', json_encode([DB::table('node_network')->get(), DB::table('node_network_members')->get()]));

        // A second question at once gives no second key. After a minute it does, and the first one ends.
        $this->fromBox($oak, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk()->assertJsonPath('key', null);
        $this->travel(61)->seconds();
        $this->fromBox($oak, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk();
        $this->assertTrue($this->keys[0]['ended']);
        $this->assertCount(2, $this->keys);
    }

    public function test_no_key_is_given_out_while_the_rules_cannot_be_set(): void
    {
        $this->serving();
        $oak = $this->box('Oak');
        $this->takesPolicy = false;
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'need_key' => true])->assertOk()->assertJsonPath('key', null);
        $this->assertSame([], $this->keys);
    }

    public function test_a_box_with_no_link_or_a_blocked_one_gets_nothing(): void
    {
        $this->serving();
        $ash = $this->box('Ash', false);
        $this->fromBox($ash, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertForbidden();
        $this->fromBox($ash, ['type' => 'primary', 'network_id' => $ash['network'], 'epoch' => 9, 'url' => $ash['meeting']])->assertForbidden();
        $this->postJson(self::WIRE, ['type' => 'hello'])->assertStatus(401);
        $this->assertSame([], $this->keys);
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'other'])->assertStatus(422);
        $this->assertSame(0, DB::table('node_network_members')->where('server_id', '!=', $this->self())->count());
    }

    public function test_the_device_goes_when_the_link_ends_and_when_the_box_leaves(): void
    {
        $this->serving();
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        foreach ([$oak, $pine] as $i => $box) {
            $this->fromBox($box, ['type' => 'hello', 'links' => [$this->self()], 'need_key' => true])->assertOk();
            $this->device(5 + $i, $box['server_id']);
        }
        // A device that nobody knows goes at once.
        $this->device(9, (string) Str::uuid());
        $this->tick();
        $this->assertSame([5, 6], array_keys($this->nodes));
        $members = $this->getJson('/node/network/data')->assertOk()->json('members');
        $this->assertEqualsCanonicalizing(['Oak box', 'Pine box'], array_column($members, 'name'));
        $this->assertSame([true, true], array_column($members, 'on'));

        $this->unlink($oak);
        $this->tick();
        $this->assertSame([6], array_keys($this->nodes));
        $this->assertStringNotContainsString($oak['server_id'], (string) $this->policy);
        $this->assertTrue($this->keys[0]['ended']);

        $this->fromBox($pine, ['type' => 'bye'])->assertOk()->assertJsonPath('state', 'gone');
        $this->assertSame([], $this->nodes);
        $this->assertSame([], json_decode((string) $this->policy, true)['grants']);
    }

    public function test_the_data_of_the_meeting_point_is_copied_once_a_day(): void
    {
        $this->serving();
        $this->tick();
        $this->assertFileDoesNotExist($this->dir.'/copy/db.sqlite');
        $db = new \PDO('sqlite:'.$this->dir.'/meeting/data/db.sqlite');
        $db->exec('CREATE TABLE t (v TEXT)');
        $db->exec("INSERT INTO t VALUES ('one')");
        file_put_contents($this->dir.'/meeting/data/noise_private.key', 'sample');
        $this->tick();
        $read = fn () => (new \PDO('sqlite:'.$this->dir.'/copy/db.sqlite'))->query('SELECT count(*) FROM t')->fetchColumn();
        $this->assertSame(1, (int) $read());
        $this->assertFileExists($this->dir.'/copy/noise_private.key');
        $db->exec("INSERT INTO t VALUES ('two')");
        $this->tick();
        $this->assertSame(1, (int) $read());
        $this->travel(25)->hours();
        $this->tick();
        $this->assertSame(2, (int) $read());
    }

    // ── A box that joins ─────────────────────────────────────────────────────────────────────

    public function test_a_box_joins_with_one_choice_and_leaves_when_the_link_ends(): void
    {
        $oak = $this->box('Oak');
        $this->follows($oak);
        $this->client('waiting', $oak['meeting']);
        $me = app(InstanceIdentityService::class)->publicKey();
        $seal = fn (array $over) => InstanceIdentityService::sealTo($me, (string) json_encode($over + ['schema' => 'private-network-key', 'key' => 'sample-join-key-7', 'from' => $oak['server_id'], 'to' => $this->self(), 'network_id' => $oak['network']]));
        $answer = $this->others[$oak['url']]['hello'];

        // A key that names another sender is not used.
        $this->others[$oak['url']]['hello'] = $answer + ['key' => $seal(['from' => (string) Str::uuid()])];
        $this->tick();
        $this->assertFileDoesNotExist($this->dir.'/net/join.key');

        $this->others[$oak['url']]['hello'] = $answer + ['key' => $seal([])];
        $this->tick();
        $this->assertSame("sample-join-key-7\n", file_get_contents($this->dir.'/net/join.key'));
        $this->assertSame($oak['meeting']."\n", file_get_contents($this->dir.'/net/server'));
        [$to, $body] = end($this->sent);
        $this->assertSame([$oak['url'], 'hello', [$oak['server_id']], false, true], [$to, $body['type'], $body['links'], $body['can_serve'], $body['need_key']]);
        $this->assertStringNotContainsString('sample-join-key', json_encode(DB::table('node_network')->get()));

        $this->client('on', $oak['meeting'], '100.64.0.2');
        $this->tick();
        $this->getJson('/node/network/data')->assertJsonPath('client', 'on')->assertJsonPath('address', '100.64.0.2')->assertJsonPath('primary.up', true);

        $this->unlink($oak);
        $this->tick();
        $this->assertSame(['link_ended', null], [$this->row()->note, $this->row()->primary_server_id]);
        $this->assertSame("\n", file_get_contents($this->dir.'/net/server'));
        $this->assertFileDoesNotExist($this->dir.'/net/join.key');
    }

    public function test_a_box_is_never_put_on_a_network_that_its_owner_did_not_choose(): void
    {
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'primary', 'network_id' => $oak['network'], 'epoch' => 1, 'url' => $oak['meeting'], 'followers' => 0])->assertOk()->assertJsonPath('state', 'noted');
        $this->tick();
        $this->assertNull($this->row()->primary_server_id);
        // An address that is not a plain name on https is refused.
        foreach (['http://net.oak.example.test', 'https://net.oak.example.test/x', 'https://192.168.1.1', 'https://a@net.oak.example.test', 'https://net.oak.example.test:444'] as $bad) {
            $this->fromBox($oak, ['type' => 'primary', 'network_id' => $oak['network'], 'epoch' => 2, 'url' => $bad])->assertStatus(422);
        }
    }

    // ── The move of the role ─────────────────────────────────────────────────────────────────

    /** This box stands ready behind Oak, and Pine is linked with both. */
    private function standby(): array
    {
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        $op = $this->follows($oak, [$this->self()]);
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertOk()->assertJsonPath('role', 'ready');
        app(MeetingPoint::class)->keepKey(self::ADMIN);
        $this->others[$pine['url']]['see'] = ['state' => 'down'];
        $this->tick();
        $this->assertSame([$this->self()], json_decode((string) $this->row()->successors, true));

        return [$oak, $pine, $op];
    }

    public function test_the_box_that_stands_ready_takes_the_role_after_its_wait_and_tells_the_others(): void
    {
        [$oak, $pine] = $this->standby();
        $this->up[$oak['meeting']] = false;
        $this->others[$oak['url']] = [];
        $this->tick();
        $this->travel(200)->seconds();
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id, 'it waits its time first');
        $this->travel(120)->seconds();
        $this->tick();
        $this->assertSame([$this->self(), 2, $oak['network']], [$this->row()->primary_server_id, (int) $this->row()->epoch, $this->row()->network_id]);

        $this->others[$pine['url']]['primary'] = ['state' => 'following'];
        $this->tick();
        $told = array_values(array_filter($this->sent, fn ($s) => $s[0] === $pine['url'] && $s[1]['type'] === 'primary'));
        $this->assertSame([2, 'https://net.elm.example.test'], [$told[0][1]['epoch'], $told[0][1]['url']]);
    }

    public function test_the_role_stays_when_another_box_sees_the_meeting_point_or_when_this_box_is_cut_off(): void
    {
        [$oak, $pine, $op] = $this->standby();
        $this->up[$oak['meeting']] = false;
        $this->others[$oak['url']] = [];
        $this->tick();
        $this->travel(400)->seconds();
        $this->others[$pine['url']]['see'] = ['state' => 'up'];
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id);
        $this->others[$pine['url']] = [];
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id, 'no linked box answers: this box is the one that is cut off');
        $this->others[$pine['url']]['see'] = ['state' => 'down'];
        $this->postJson('/node/network/act', ['act' => 'by_itself', 'on' => false])->assertOk();
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id, 'the owner said: only when I say');
        $this->works = false;
        $this->postJson('/node/network/act', ['act' => 'move'])->assertStatus(422);
        $this->works = true;
        $this->postJson('/node/network/act', ['act' => 'move'])->assertOk()->assertJsonPath('role', 'in_use');
    }

    public function test_the_first_box_gives_the_role_up_when_others_followed_the_new_one_and_keeps_it_when_nobody_did(): void
    {
        $this->serving();
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        foreach ([$oak, $pine] as $box) {
            $this->fromBox($box, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => $box === $oak, 'url' => $box['meeting'], 'need_key' => false])->assertOk();
        }
        $this->tick();
        $say = fn (array $box, int $followers) => $this->fromBox($box, ['type' => 'primary', 'network_id' => $this->row()->network_id, 'epoch' => 2, 'url' => $box['meeting'], 'followers' => $followers])->assertOk()->json('state');
        $this->assertSame('older', $say($pine, 3), 'Pine never stood in the line');
        $this->assertSame('still_primary', $say($oak, 0));
        $this->assertSame($this->self(), $this->row()->primary_server_id);
        $this->assertSame('following', $say($oak, 1));
        $this->assertSame([$oak['server_id'], 2], [$this->row()->primary_server_id, (int) $this->row()->epoch]);
        $this->assertSame(0, DB::table('node_network_members')->count());
        // It is told where the role is now when a box still asks here.
        $this->fromBox($pine, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk()->assertJsonPath('state', 'moved')->assertJsonPath('primary', $oak['server_id'])->assertJsonMissingPath('key');
    }

    public function test_the_owner_hands_the_role_over_and_only_the_meeting_point_in_use_can_do_that(): void
    {
        [$oak, $pine] = $this->standby();
        $over = ['type' => 'handover', 'network_id' => $oak['network'], 'epoch' => 2];
        $this->fromBox($pine, $over)->assertStatus(409);
        $this->fromBox($oak, ['epoch' => 5] + $over)->assertStatus(409);
        $this->fromBox($oak, $over)->assertOk()->assertJsonPath('state', 'taken')->assertJsonPath('url', 'https://net.elm.example.test');
        $this->assertSame([$this->self(), $oak['server_id']], [$this->row()->primary_server_id, $this->row()->before_server_id]);

        // And back: this box asks Oak to take it. A box that says no changes nothing.
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => true, 'url' => $oak['meeting'], 'need_key' => false])->assertOk();
        $this->postJson('/node/network/act', ['act' => 'move', 'node' => $pine['server_id']])->assertStatus(422);
        $this->others[$oak['url']]['handover'] = ['state' => 'not_ready'];
        $this->postJson('/node/network/act', ['act' => 'move', 'node' => $oak['server_id']])->assertStatus(422);
        $this->assertSame($this->self(), $this->row()->primary_server_id);
        $this->others[$oak['url']]['handover'] = fn ($b) => ['state' => 'taken', 'network_id' => $b['network_id'], 'epoch' => $b['epoch'], 'url' => $oak['meeting'], 'name' => 'Oak'];
        $this->postJson('/node/network/act', ['act' => 'move', 'node' => $oak['server_id']])->assertOk()->assertJsonPath('role', 'ready');
    }

    public function test_switching_off_the_meeting_point_is_never_refused(): void
    {
        $this->serving();
        $this->works = false;
        $this->postJson('/node/network/act', ['act' => 'leave'])->assertStatus(422);
        $this->postJson('/node/network/act', ['act' => 'stop'])->assertOk()->assertJsonPath('serving', false)->assertJsonPath('role', 'none');
        $this->assertSame('stop', DB::table('node_bundle_requests')->where('program', 'meeting_point')->value('action'));
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk()->assertExactJson(['state' => 'closed']);
    }

    // ── The page and the assistant ───────────────────────────────────────────────────────────

    public function test_everybody_reads_if_the_box_is_on_the_network_and_only_the_owner_reads_the_rest(): void
    {
        $this->get('/node/network')->assertRedirect();
        $this->serving();
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'need_key' => false])->assertOk();
        $this->get('/node/network')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/PrivateNetwork', false)->where('can_manage', true)->where('role', 'in_use')->has('members', 1));
        $this->actingAs($this->person(false));
        $r = $this->getJson('/node/network/data')->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('role', 'in_use')->assertJsonPath('members', []);
        $this->assertStringNotContainsString('Oak', $r->getContent());
        foreach (['serve', 'stop', 'join', 'leave', 'move', 'by_itself'] as $act) {
            $this->postJson('/node/network/act', ['act' => $act])->assertForbidden();
        }
        // Before the database update the page still answers.
        Schema::drop('node_network');
        $this->actingAs($this->person())->getJson('/node/network/data')->assertOk()->assertJsonPath('ready', false);
        $this->postJson('/node/network/act', ['act' => 'stop'])->assertStatus(422);
    }

    public function test_the_assistant_does_the_same_acts_for_the_owner_only(): void
    {
        $tools = app(PrivateNetworkTools::class);
        $oak = $this->box('Oak');
        $op = $this->person();
        $other = $this->person(false);
        foreach (PrivateNetworkTools::TOOLS as $tool) {
            $this->assertNotNull($tools->missing((string) $other->id, $tool, ['state' => 'on', 'text' => 'oak']), $tool);
        }
        $this->assertStringContainsString('on no private network', $tools->run((string) $op->id, 'pvn_state', [])['text']);
        $this->assertNotNull($tools->missing((string) $op->id, 'pvn_join', []));
        $this->fromBox($oak, ['type' => 'primary', 'network_id' => $oak['network'], 'epoch' => 1, 'url' => $oak['meeting'], 'followers' => 0])->assertOk();
        $this->assertNull($tools->missing((string) $op->id, 'pvn_join', ['text' => 'join the private network']));
        $tools->run((string) $op->id, 'pvn_join', ['text' => 'join the private network']);
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id);
        $this->assertStringContainsString('The meeting point is Oak box.', $tools->run((string) $op->id, 'pvn_state', [])['text']);
        $this->assertSame(['state' => 'off'], PrivateNetworkTools::switchWords('The meeting point does not move by itself, not by itself'));
        $this->assertSame(['state' => 'on'], PrivateNetworkTools::switchWords('Let it move by itself'));
        $this->assertSame([], PrivateNetworkTools::switchWords('The meeting point'));
        $tools->run((string) $op->id, 'pvn_itself', ['state' => 'off']);
        $this->assertFalse((bool) $this->row()->moves_by_itself);
        $tools->run((string) $op->id, 'pvn_leave', []);
        $this->assertNull($this->row()->primary_server_id);
    }
}
