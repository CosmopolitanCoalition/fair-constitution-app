<?php

namespace Tests\Support;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\PrivateNetwork\MeetingPoint;
use App\Services\PrivateNetwork\NetworkPolicy;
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
use Tests\TestCase;

/**
 * W-1112 - the stand-ins for the tests of the private network. The program Headscale is in memory behind the
 * HTTP client, and so are the other boxes. No program starts and no address is asked. It runs on the sqlite
 * fixture connection.
 */
abstract class PrivateNetworkCase extends TestCase
{
    protected const WIRE = '/api/federation/private-network';

    protected const ADMIN = 'sample-admin-key-for-tests-only';

    protected string $dir;

    /** The stand-in for Headscale: what it holds, and every call in order. */
    protected array $nodes = [];

    protected ?string $policy = null;

    protected array $calls = [];

    protected array $keys = [];

    protected bool $works = true;

    protected bool $takesPolicy = true;

    /** What the other boxes answer: address of the box => a list of answers by message type, or null for no answer. */
    protected array $others = [];

    /** Every message this box sent to another box: [address, body]. */
    protected array $sent = [];

    /** Whether the public address of another meeting point answers. */
    protected array $up = [];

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
        foreach (['join_link_events', 'peer_links', 'join_requests', 'node_bundle_requests', 'node_network_devices', 'node_network_guests', 'node_network_entries', 'node_network_members', 'node_network', 'household_members', 'households'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_12_15_110000_household_relationship_roles_and_link_invites', '2026_12_17_150000_instance_settings_tree_name',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_110000_create_node_bundle_requests', '2027_01_24_170000_node_bundle_requests_lease', '2027_02_04_100000_create_private_network', '2027_02_05_100000_private_network_ways', '2027_02_06_100000_private_network_devices'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm box', 'map_mode' => 'physical_earth', 'time_mode' => 'real', 'federation_enabled' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $this->dir = sys_get_temp_dir().'/private-network-'.Str::random(10);
        config(['private_network.meeting_dir' => $this->dir.'/meeting', 'private_network.client_dir' => $this->dir.'/net', 'private_network.copy_dir' => $this->dir.'/copy', 'private_network.entry_dir' => $this->dir.'/entry',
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

    protected function network(OutgoingRequest $r)
    {
        $url = $r->url();
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (str_starts_with($url, 'http://meeting:8080')) {
            return $this->headscale($r, $path);
        }
        $port = parse_url($url, PHP_URL_PORT);
        $at = parse_url($url, PHP_URL_SCHEME).'://'.parse_url($url, PHP_URL_HOST).($port === null ? '' : ':'.$port);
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

    protected function headscale(OutgoingRequest $r, string $path)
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
    protected function device(int $id, string $serverId, bool $online = true): void
    {
        $this->nodes[(string) $id] = ['id' => (string) $id, 'tags' => [NetworkPolicy::tag($serverId)], 'online' => $online, 'ipAddresses' => ["100.64.0.$id", "fd7a:115c:a1e0::$id"]];
    }

    protected function person(bool $operator = true): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sample', 'email' => $id.'@example.org', 'password' => 'x', 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another box with an approved link. */
    protected function box(string $name, bool $linked = true): array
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

    protected function link(array $box): void
    {
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'target_label' => 'Elm box', 'requester_name' => 'Sample', 'direction' => 'incoming', 'kind' => 'community', 'status' => 'active', 'peer_server_id' => $box['server_id'],
            'scopes' => '["members"]', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function unlink(array $box): void
    {
        DB::table('peer_links')->where('peer_server_id', $box['server_id'])->update(['status' => 'ended']);
    }

    protected function fromBox(array $box, array $body): TestResponse
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::WIRE, $at, $raw), $box['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', self::WIRE, server: ['HTTP_X_FEDERATION_SERVER_ID' => $box['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $raw);
    }

    protected function self(): string
    {
        return strtolower(app(InstanceIdentityService::class)->serverId());
    }

    protected function row(): object
    {
        return DB::table('node_network')->first();
    }

    protected function tick(): void
    {
        $this->assertSame(0, Artisan::call('node:private-network'), Artisan::output());
    }

    /** This box is the meeting point in use, and its program runs. */
    protected function serving(): User
    {
        $op = $this->person();
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertOk();
        $this->assertTrue(app(MeetingPoint::class)->keepKey(self::ADMIN));

        return $op;
    }

    /** What the client program of this box says. */
    protected function client(string $state, string $server, string $address = ''): void
    {
        @mkdir($this->dir.'/net', 0755, true);
        file_put_contents($this->dir.'/net/state.json', json_encode(['at' => now()->getTimestamp(), 'state' => $state, 'server' => $server, 'address' => $address]));
    }

    protected function open(array $box, string $sealed): array
    {
        $secret = sodium_crypto_box_keypair_from_secretkey_and_publickey(sodium_crypto_sign_ed25519_sk_to_curve25519($box['secret']), sodium_crypto_sign_ed25519_pk_to_curve25519(sodium_crypto_sign_publickey($box['pair'])));

        return json_decode((string) sodium_crypto_box_seal_open(sodium_base642bin($sealed, SODIUM_BASE64_VARIANT_ORIGINAL), $secret), true);
    }

    /** The other box says it is the meeting point, and this box comes onto its network. */
    protected function follows(array $box, array $line = []): User
    {
        $op = $this->person();
        $this->fromBox($box, ['type' => 'primary', 'network_id' => $box['network'], 'epoch' => 1, 'url' => $box['meeting'], 'name' => $box['name'], 'followers' => 1])->assertOk()->assertJsonPath('state', 'noted');
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'join', 'node' => $box['server_id']])->assertOk()->assertJsonPath('role', 'member');
        $this->up[$box['meeting']] = true;
        $this->others[$box['url']]['hello'] = ['state' => 'member', 'network_id' => $box['network'], 'epoch' => 1, 'url' => $box['meeting'], 'name' => $box['name'], 'primary' => $box['server_id'], 'successors' => $line];

        return $op;
    }
}
