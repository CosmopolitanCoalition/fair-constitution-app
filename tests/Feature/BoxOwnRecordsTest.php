<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Services\AuditService;
use App\Services\Federation\BrokerCredentialService;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\CertGrantService;
use App\Services\Federation\CertGrantStore;
use App\Services\Federation\CloudflareZone;
use App\Services\Federation\DnsKeyIntake;
use App\Services\Federation\InMeshBrokerService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\MultiplexClient;
use App\Services\Federation\NodeRecords;
use App\Services\Node\PublicAccess;
use App\Services\Node\TunnelMaker;
use GuzzleHttp\Psr7\Response as Psr;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0824, W-0539 - a box writes its own DNS records and makes its own tunnel. The DNS provider is a small
 * stand-in that keeps zones, records and tunnels, so each test reads what really stands there after the act.
 * Runs on the sqlite fixture connection. No request leaves the test.
 */
class BoxOwnRecordsTest extends TestCase
{
    private const KEY = 'placeholder-provider-key-of-the-test';

    private const TUNNEL = '11111111-2222-3333-4444-555555555555';

    private string $dir;

    /** @var list<array<string, mixed>> */
    private array $dns = [];

    /** @var list<array{0: string, 1: string, 2: array}> method, path, data */
    private array $calls = [];

    private array $tunnels = [];

    private int $tunnelStatus = 200;

    /** The rules the tunnel has at the provider now. */
    private ?array $tunnelConfig = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'instance_settings', 'federation_peers', 'broker_authorizations', 'instance_capabilities', 'node_public_access'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_operator')->default(false);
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
            $t->string('tree_name', 255)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id')->nullable();
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->text('metadata')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('broker_authorizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('domain');
            $t->uuid('broker_server_id');
            $t->uuid('authority_server_id');
            $t->text('authority_pubkey');
            $t->text('signature')->nullable();
            $t->timestampTz('issued_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_capabilities', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('capability');
            $t->boolean('enabled')->default(true);
            $t->integer('priority')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->dir = sys_get_temp_dir().'/own-records-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir);
        config(['cga.broker.credentials_path' => $this->dir.'/credentials.json', 'cga.broker.received_grants_path' => $this->dir.'/received.json',
            'cga.broker.issued_grants_path' => $this->dir.'/issued.json', 'cga.broker.store_dsn' => 'sqlite:'.$this->dir.'/broker.sqlite', 'cga.broker.acme.provider' => 'stub']);
        $this->mock(AuditService::class, fn ($m) => $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry));
        Http::fake(fn (Request $r) => $this->provider($r));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** The stand-in: one zone example.org, its records, and the tunnels of one account. */
    private function provider(Request $r)
    {
        if (! str_starts_with($r->url(), CloudflareZone::API)) {
            return Http::response('', 404);
        }
        $path = (string) parse_url(substr($r->url(), strlen(CloudflareZone::API)), PHP_URL_PATH);
        $data = $r->data();
        $this->calls[] = [$r->method(), $path, $data];
        $ok = fn ($result) => Http::response(['success' => true, 'result' => $result]);
        if ($r->header('Authorization')[0] !== 'Bearer '.self::KEY) {
            return Http::response(['success' => false], 403);
        }
        if ($path === '/zones') {
            return $ok(($data['name'] ?? '') === 'example.org' ? [['id' => 'zone1', 'name' => 'example.org', 'account' => ['id' => 'acc1'], 'permissions' => ['#dns_records:edit', '#zone:read']]] : []);
        }
        if ($path === '/zones/zone1/dns_records') {
            if ($r->method() === 'GET') {
                return $ok(array_values(array_filter($this->dns, fn ($d) => $d['name'] === $data['name'])));
            }
            $this->dns[] = ['id' => 'r'.count($this->calls)] + $data;

            return $ok(end($this->dns));
        }
        if (str_starts_with($path, '/zones/zone1/dns_records/')) {
            $id = basename($path);
            foreach ($this->dns as $i => $d) {
                if ($d['id'] === $id) {
                    $this->dns[$i] = ['id' => $id] + $data;
                    if ($r->method() === 'DELETE') {
                        array_splice($this->dns, $i, 1);
                    }

                    return $ok(['id' => $id]);
                }
            }
        }
        if (str_starts_with($path, '/accounts/acc1/cfd_tunnel')) {
            if ($this->tunnelStatus !== 200) {
                return Http::response(['success' => false], $this->tunnelStatus);
            }
            if ($r->method() === 'GET' && str_ends_with($path, '/token')) {
                return $ok(base64_encode((string) json_encode(['a' => 'acc1', 't' => self::TUNNEL, 's' => base64_encode(str_repeat('s', 32))])));
            }
            if (str_ends_with($path, '/configurations')) {
                if ($r->method() === 'PUT') {
                    $this->tunnelConfig = $data['config'];
                }

                return $ok(['tunnel_id' => self::TUNNEL, 'config' => $this->tunnelConfig]);
            }
            if ($r->method() === 'POST') {
                $this->tunnels[] = ['id' => self::TUNNEL, 'name' => $data['name']];
            }

            return $ok($r->method() === 'GET' ? array_values(array_filter($this->tunnels, fn ($t) => $t['name'] === $data['name'])) : ['id' => self::TUNNEL]);
        }

        return Http::response(['success' => false], 404);
    }

    private function keepKey(string $domain = 'example.org'): void
    {
        file_put_contents($this->dir.'/credentials.json', json_encode(['domains' => [$domain => ['zone_id' => 'zone1', 'token_encrypted' => Crypt::encryptString(self::KEY),
            'source' => 'local', 'from_server_id' => null, 'updated_at' => time()]]]));
    }

    private function place(string $type, string $host, string $value, array $together = []): string
    {
        return CloudflareZone::put('zone1', self::KEY, ['type' => $type, 'host' => $host, 'value' => $value], false, $together);
    }

    /** @return list<string> what stands at the provider, as "type name value" */
    private function standing(): array
    {
        return array_map(fn ($d) => $d['type'].' '.$d['name'].' '.(isset($d['priority']) ? $d['priority'].' ' : '').$d['content'], $this->dns);
    }

    public function test_a_record_is_made_kept_or_changed_and_a_record_of_a_person_stays(): void
    {
        $this->assertSame('made', $this->place('A', 'home.example.org', '198.51.100.7'));
        $this->assertSame('kept', $this->place('A', 'home.example.org', '198.51.100.7'));
        $this->assertSame('changed', $this->place('A', 'home.example.org', '198.51.100.8'));
        $this->assertSame(['A home.example.org 198.51.100.8'], $this->standing());
        $this->assertSame(CloudflareZone::MARK, $this->dns[0]['comment']);

        // A person made these. The box changes none of them.
        $this->dns = [['id' => 'p1', 'type' => 'A', 'name' => 'www.example.org', 'content' => '192.0.2.1', 'comment' => null],
            ['id' => 'p2', 'type' => 'TXT', 'name' => 'example.org', 'content' => '"v=spf1 include:_spf.mail.example mx -all"', 'comment' => null],
            ['id' => 'p3', 'type' => 'TXT', 'name' => '_dmarc.example.org', 'content' => 'v=DMARC1; p=reject', 'comment' => null],
            ['id' => 'p4', 'type' => 'TXT', 'name' => 'example.org', 'content' => 'some-site-verification=1', 'comment' => null]];
        $before = $this->dns;
        $this->assertSame('conflict', $this->place('A', 'www.example.org', '198.51.100.7'));
        $this->assertSame('conflict', $this->place('CNAME', 'www.example.org', 'x.example.net'));
        $this->assertSame('kept', $this->place('TXT', 'example.org', 'v=spf1 mx -all'), 'their sender rule holds ours');
        $this->assertSame('conflict', $this->place('TXT', 'example.org', 'v=spf1 mx include:spf.relay.example -all'));
        $this->assertSame('kept', $this->place('TXT', '_dmarc.example.org', 'v=DMARC1; p=quarantine'));
        $this->assertSame($before, $this->dns);
        // Another text on the same name does not stand in the way.
        $this->assertSame('made', $this->place('TXT', 'example.org', 'proof-of-this-box'));
        $this->assertCount(5, $this->dns);
    }

    public function test_two_mail_hosts_stand_together_and_an_old_one_of_this_box_goes_away(): void
    {
        $two = ['10 mx1.relay.example', '20 mx2.relay.example'];
        foreach ([1, 2] as $pass) {
            foreach ($two as $v) {
                $this->assertSame($pass === 1 ? 'made' : 'kept', $this->place('MX', 'example.org', $v, $two));
            }
        }
        $this->assertSame(['MX example.org 10 mx1.relay.example', 'MX example.org 20 mx2.relay.example'], $this->standing());

        // Now a linked box carries the mail: no old host may stay, or mail goes to the wrong place.
        $this->assertSame('changed', $this->place('MX', 'example.org', '10 mail.carrier.example', ['10 mail.carrier.example']));
        $this->assertSame(['MX example.org 10 mail.carrier.example'], $this->standing());

        // A mail server a person set stays, and the box says so.
        $this->dns = [['id' => 'p1', 'type' => 'MX', 'name' => 'example.org', 'content' => 'mail.other.example', 'priority' => 5, 'comment' => null]];
        $this->assertSame('conflict', $this->place('MX', 'example.org', '10 mail.carrier.example'));
        $this->assertSame(['MX example.org 5 mail.other.example'], $this->standing());
    }

    public function test_a_key_for_a_name_under_a_zone_is_stored_and_writes_only_under_that_name(): void
    {
        $this->assertNull(app(DnsKeyIntake::class)->store('test.example.org', self::KEY));
        $this->assertSame('zone1', app(BrokerCredentialService::class)->zoneFor('test.example.org'));
        $this->assertNotNull(app(DnsKeyIntake::class)->store('test.example.net', self::KEY), 'the key shows no zone for that name');

        $records = app(NodeRecords::class);
        $this->assertSame(['by' => 'key', 'name' => 'test.example.org'], $records->rightFor('mail.test.example.org'));
        $this->assertNull($records->rightFor('example.org'), 'the name above is not covered');
        $this->assertNull($records->rightFor('nottest.example.org'));
        $r = $records->publish([['type' => 'A', 'host' => 'box.test.example.org', 'value' => '198.51.100.7'], ['type' => 'A', 'host' => 'www.example.org', 'value' => '198.51.100.7'],
            ['type' => 'A', 'host' => 'home.test.example.org', 'value' => '192.168.1.4']]);
        $this->assertFalse($r['ok']);
        $this->assertSame(['made', 'no_right', 'no_right'], array_column($r['records'], 'state'), 'an address inside a home is no public record');
        $this->assertSame(['A box.test.example.org 198.51.100.7'], $this->standing());
    }

    public function test_a_box_with_a_right_to_one_name_asks_the_box_with_the_key_and_reaches_no_other_name(): void
    {
        $identity = app(InstanceIdentityService::class);
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Box', 'map_mode' => 'physical_earth', 'time_mode' => 'real', 'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $identity->ensureIdentity();
        config(['cga.broker.domains' => ['example.org' => ['cloudflare_zone_id' => 'zone1', 'authority_keys' => [$identity->publicKey()]]]]);
        $this->keepKey();
        $minted = app(CertGrantService::class)->mint('example.org', 'cedar', $identity->serverId(), $identity->publicKey());
        app(CertGrantStore::class)->put($minted['grant'], $minted['grant_signature'], $identity->serverId());

        // The asking box keeps no key. Its request goes to the box with the key, as over the wire.
        $none = \Mockery::mock(BrokerCredentialService::class);
        $none->shouldReceive('domains')->andReturn([]);
        $sent = null;
        $mux = \Mockery::mock(MultiplexClient::class);
        $mux->shouldReceive('reach')->andReturnUsing(function ($box, $method, $path, $body) use (&$sent) {
            $sent = $body;
            [$status, $answer] = app(NodeRecords::class)->serve(json_decode((string) json_encode($body), true));

            return new Response(new Psr($status, [], (string) json_encode($answer)));
        });
        $asking = new NodeRecords($none, app(CertGrantStore::class), $identity, app(CapabilityService::class), $mux, app(InMeshBrokerService::class));
        $r = $asking->publish([['type' => 'A', 'host' => 'cedar.example.org', 'value' => '198.51.100.9'], ['type' => 'MX', 'host' => 'cedar.example.org', 'value' => '10 mail.cedar.example.org']]);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(['A cedar.example.org 198.51.100.9', 'MX cedar.example.org 10 mail.cedar.example.org'], $this->standing());
        $this->assertStringNotContainsString(self::KEY, json_encode([$sent, $r]), 'no key is in the request or in the answer');

        // Its own list stops a name of another box. The box with the key stops it too, when a box asks anyway.
        $this->assertSame('no_right', $asking->publish([['type' => 'A', 'host' => 'birch.example.org', 'value' => '198.51.100.9']])['records'][0]['state']);
        $ask = function (array $change) use ($sent, $identity) {
            unset($sent['request_signature']);
            $body = array_merge($sent, ['nonce' => bin2hex(random_bytes(16)), 'requested_at' => now()->getTimestamp()], $change);
            $body['request_signature'] = $identity->sign(AuditService::canonicalJson($body));

            return app(NodeRecords::class)->serve($body);
        };
        $this->assertSame([200, ['states' => ['no_right']]], $ask(['records' => [['type' => 'A', 'host' => 'birch.example.org', 'value' => '198.51.100.9']]]));
        $this->assertGreaterThanOrEqual(400, $ask(['grant' => ['subdomain' => 'birch'] + $sent['grant']])[0], 'a changed right does not pass');
        $this->assertGreaterThanOrEqual(400, app(NodeRecords::class)->serve($sent)[0], 'the same request a second time does not pass');
        $this->assertSame(422, $ask(['records' => []])[0]);
        $this->assertCount(2, $this->dns);
    }

    public function test_the_box_makes_its_tunnel_with_a_stored_or_a_pasted_key(): void
    {
        $maker = app(TunnelMaker::class);
        $user = (string) Str::uuid();
        DB::table('users')->insert(['id' => $user, 'name' => 'Op', 'email' => 'op@example.test', 'password' => 'x', 'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);

        $none = $maker->make($user, 'home.example.org');
        $this->assertFalse($none['ok']);
        $this->assertSame([], $this->calls, 'with no key nothing is asked');

        // A key pasted one time makes the tunnel and is not stored.
        $made = $maker->make($user, 'https://home.example.org/', self::KEY);
        $this->assertTrue($made['ok'], $made['words']);
        $this->assertSame([], app(BrokerCredentialService::class)->domains());
        $this->assertSame(['CNAME home.example.org '.self::TUNNEL.'.cfargotunnel.com'], $this->standing());
        $this->assertTrue($this->dns[0]['proxied']);
        $route = collect($this->calls)->first(fn ($c) => $c[0] === 'PUT' && str_ends_with($c[1], '/configurations'));
        $this->assertSame([['hostname' => 'home.example.org', 'service' => PublicAccess::SERVICE_URL], ['service' => 'http_status:404']], $route[2]['config']['ingress']);
        $row = app(PublicAccess::class)->state(true);
        $this->assertSame(['tunnel', 'home.example.org', true], [$row['method'], $row['host'], $row['token_stored']]);
        $this->assertStringNotContainsString(self::KEY, json_encode([$made, $row]));

        // Again, with the stored key: the same tunnel, no second one.
        $this->keepKey();
        $this->assertTrue($maker->make($user, 'home.example.org')['ok']);
        $this->assertCount(1, $this->tunnels);
        // A name with two parts before the domain has no certificate at the provider for free. The words say so.
        $this->assertStringContainsString('example.org', $maker->make($user, 'a.b.example.org')['words']);
        $this->assertNotSame($made['words'], $maker->make($user, 'a.b.example.org')['words']);

        // Another record on the name, a key without the right, and an address with numbers: each is refused in words, and nothing is saved.
        $this->dns[] = ['id' => 'p9', 'type' => 'A', 'name' => 'www.example.org', 'content' => '192.0.2.1', 'comment' => null];
        $this->assertFalse($maker->make($user, 'www.example.org')['ok']);
        $this->tunnelStatus = 403;
        $this->assertStringContainsString('Cloudflare Tunnel: Edit', $maker->make($user, 'new.example.org')['words']);
        $this->assertFalse($maker->make($user, '198.51.100.7')['ok']);
        $this->assertSame('a.b.example.org', app(PublicAccess::class)->state(true)['host']);
    }

    /** Row W-1115: the signing program has a name of its own on the same tunnel. */
    public function test_a_second_name_joins_the_tunnel_and_the_names_it_has_stay(): void
    {
        $maker = app(TunnelMaker::class);
        $user = (string) Str::uuid();
        DB::table('users')->insert(['id' => $user, 'name' => 'Op', 'email' => 'op@example.test', 'password' => 'x', 'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->keepKey();
        $no = $maker->addName('docuseal.example.org');
        $this->assertFalse($no['ok'], 'a box with no tunnel');
        $this->assertSame([], $this->calls);
        $this->assertTrue($maker->make($user, 'home.example.org')['ok']);

        // A person added a name and a setting at the provider. Both stay.
        array_unshift($this->tunnelConfig['ingress'], ['hostname' => 'photos.example.org', 'service' => 'http://10.0.0.4:80']);
        $this->tunnelConfig['warp-routing'] = ['enabled' => true];
        $said = $maker->addName('docuseal.example.org');
        $this->assertTrue($said['ok'], $said['words']);
        $this->assertSame(['photos.example.org', 'home.example.org', 'docuseal.example.org', null], array_map(fn ($x) => $x['hostname'] ?? null, $this->tunnelConfig['ingress']));
        $this->assertSame(['service' => 'http_status:404'], end($this->tunnelConfig['ingress']), 'the last rule catches every other name');
        $this->assertSame(['enabled' => true], $this->tunnelConfig['warp-routing']);
        $this->assertContains('CNAME docuseal.example.org '.self::TUNNEL.'.cfargotunnel.com', $this->standing());
        $maker->addName('docuseal.example.org');
        $this->assertCount(4, $this->tunnelConfig['ingress'], 'the name stands there one time');
        $this->assertStringNotContainsString(self::KEY, json_encode($said));

        // Two parts before the domain: no free certificate. A tunnel this box did not make is not touched. A name of another domain has no key here.
        $this->assertNotSame($said['words'], $maker->addName('docuseal.home.example.org')['words']);
        $this->tunnels = [];
        $before = $this->tunnelConfig;
        $this->assertStringContainsString(PublicAccess::SERVICE_URL, $maker->addName('docuseal.example.org')['words']);
        $this->assertFalse($maker->addName('docuseal.example.net')['ok']);
        $this->assertSame($before, $this->tunnelConfig);
    }

    /** Row W-1115: a tunnel that is made again keeps the saved name of the signing program. */
    public function test_a_tunnel_that_is_made_again_keeps_the_name_of_the_signing_program(): void
    {
        Schema::table('instance_settings', fn ($t) => $t->text('box_choices')->nullable());
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Box', 'created_at' => now(), 'updated_at' => now()]);
        $user = (string) Str::uuid();
        DB::table('users')->insert(['id' => $user, 'name' => 'Op', 'email' => 'op@example.test', 'password' => 'x', 'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(app(\App\Services\Signing\SigningProgram::class)->saveAddress('docuseal.example.org'));
        $this->assertTrue(app(TunnelMaker::class)->make($user, 'home.example.org', self::KEY)['ok']);
        $this->assertSame(['home.example.org', 'docuseal.example.org'], array_column($this->tunnelConfig['ingress'], 'hostname'));
    }
}
