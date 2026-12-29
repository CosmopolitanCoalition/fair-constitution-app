<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\PublicAccess;
use App\Services\Reach\NetworkCheck;
use App\Services\Reach\NetworkProbe;
use App\Services\Reach\PeerPortCheck;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane S2 (wn-reach-check) - the network check of the reach page. Each check ends pass, fail or
 * unknown with a reason; carrier-grade NAT and two routers in a row are found from the router's
 * own answer; only the node operator starts a run and anyone signed in reads it; a linked node
 * tries only the caller's own address. Runs on the sqlite fixture connection. The operating
 * system calls, the linked node and every web request are faked. No request leaves the test.
 */
class NetworkCheckTest extends TestCase
{
    private object $probe;

    private object $peers;

    private string $helperDir;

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
            $t->string('timezone')->default('UTC');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access', '2026_12_18_150100_create_node_network_checks'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        config(['cga.network_check.echo_url' => 'https://echo.example.test/', 'cga.network_check.timeout_seconds' => 1, 'cga.lan_url' => null]);

        // No helper on the host, until a test writes its file.
        $this->helperDir = sys_get_temp_dir().'/network-check-'.Str::random(10);
        config(['box_control.dir' => $this->helperDir]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }

        $this->probe = new class extends NetworkProbe
        {
            public array $addresses = [];

            public ?string $routes = null;

            public array $names = [];

            public ?string $natPmp = null;

            public ?string $ssdp = null;

            public array $asked = [];

            public function addresses(): array
            {
                return $this->addresses;
            }

            public function routeTable(): ?string
            {
                return $this->routes;
            }

            public function resolve(string $name): array
            {
                return $this->names[$name] ?? [];
            }

            public function natPmpExternal(string $gateway, float $timeout): ?string
            {
                $this->asked[] = "natpmp:$gateway";

                return $this->natPmp;
            }

            public function ssdpLocation(float $timeout): ?string
            {
                $this->asked[] = 'ssdp';

                return $this->ssdp;
            }
        };
        $this->peers = new class extends PeerPortCheck
        {
            public ?array $answer = null;

            public function __construct() {}

            public function ask(): ?array
            {
                return $this->answer;
            }
        };
        $this->app->instance(NetworkProbe::class, $this->probe);
        $this->app->instance(PeerPortCheck::class, $this->peers);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->helperDir);
        parent::tearDown();
    }

    /** The helper on the host writes the network it sees. */
    private function helper(mixed $network, int $secondsAgo = 0): void
    {
        @mkdir($this->helperDir, 0770, true);
        file_put_contents($this->helperDir.'/seen.json', json_encode(['at' => now()->getTimestamp() - $secondsAgo, 'done' => 0, 'network' => $network]));
    }

    /** The English sentence that the page shows for a result. */
    private function sentence(array $r): string
    {
        $text = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_reachcheck.json')), true)['reason_'.$r['reason']];

        return strtr($text, collect($r['params'])->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => $v])->all());
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function routes(string $gatewayHex): string
    {
        return "Iface\tDestination\tGateway\tFlags\neth0\t00000000\t$gatewayHex\t0003\n";
    }

    private function one(string $check, array &$ctx): array
    {
        return app(NetworkCheck::class)->runOne($check, $ctx);
    }

    private function saveAddress(string $method, string $host): void
    {
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => $method, 'public_host' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_local_addresses_pass_fail_and_unknown(): void
    {
        $ctx = [];
        $this->probe->addresses = ['127.0.0.1', '192.168.1.40'];
        $this->assertSame(['pass', 'local_found'], $this->sr($this->one('local', $ctx)));
        $this->assertSame('192.168.1.40', $ctx['box']);
        $this->assertFalse($ctx['container']);

        // Inside a container with the installer's home address.
        $ctx = [];
        config(['cga.lan_url' => 'http://192.168.1.50:8080']);
        $this->probe->addresses = ['172.18.0.5'];
        $this->assertSame(['pass', 'local_found'], $this->sr($this->one('local', $ctx)));
        $this->assertSame('192.168.1.50', $ctx['box']);
        $this->assertTrue($ctx['container']);

        $ctx = [];
        config(['cga.lan_url' => null]);
        $this->assertSame(['unknown', 'local_container'], $this->sr($this->one('local', $ctx)));

        $ctx = [];
        $this->probe->addresses = ['127.0.0.1'];
        $this->assertSame(['fail', 'local_none'], $this->sr($this->one('local', $ctx)));
    }

    public function test_the_gateway_pass_fail_and_unknown(): void
    {
        $ctx = [];
        $this->assertSame(['unknown', 'gateway_unreadable'], $this->sr($this->one('gateway', $ctx)));
        $this->probe->routes = "Iface\tDestination\tGateway\neth0\t0001A8C0\t00000000\n";
        $this->assertSame(['fail', 'gateway_none'], $this->sr($this->one('gateway', $ctx)));
        $this->probe->routes = $this->routes('010012AC'); // 172.18.0.1, a container bridge
        $this->assertSame(['unknown', 'gateway_container'], $this->sr($this->one('gateway', $ctx)));
        $ctx = [];
        $this->probe->routes = $this->routes('0101A8C0');
        $r = $this->one('gateway', $ctx);
        $this->assertSame(['pass', 'gateway_found'], $this->sr($r));
        $this->assertSame('192.168.1.1', $ctx['gateway']);
    }

    public function test_inside_a_container_the_helper_names_the_router(): void
    {
        $this->probe->routes = $this->routes('010012AC'); // 172.18.0.1, the container's own
        $this->helper(['addresses' => ['192.168.1.20'], 'gateway' => '192.168.1.1']);
        $ctx = [];
        $r = $this->one('gateway', $ctx);
        $this->assertSame(['pass', 'gateway_found'], $this->sr($r));
        $this->assertSame('Your router is at 192.168.1.1.', $this->sentence($r));
        $this->assertSame('192.168.1.1', $ctx['gateway']);

        // With the router known, it is asked for its outside address, also from inside the container.
        $this->probe->natPmp = '203.0.113.24';
        $this->assertSame(['pass', 'upnp_yes'], $this->sr($this->one('upnp', $ctx)));
        $this->assertContains('natpmp:192.168.1.1', $this->probe->asked);
        $ctx['public'] = '203.0.113.24';
        $this->assertSame(['pass', 'cgnat_no'], $this->sr($this->one('cgnat', $ctx)));

        // A real home network in the range that containers use too.
        $this->helper(['addresses' => ['172.16.0.40'], 'gateway' => '172.16.0.1']);
        $ctx = [];
        $this->assertSame(['pass', 'gateway_found'], $this->sr($this->one('gateway', $ctx)));
        $this->assertSame('172.16.0.1', $ctx['gateway']);
    }

    public function test_without_a_word_from_the_helper_the_router_is_not_known_and_no_container_address_shows(): void
    {
        $this->probe->routes = $this->routes('010012AC');
        $unknown = function (string $case): void {
            $ctx = [];
            $r = $this->one('gateway', $ctx);
            $this->assertSame(['unknown', 'gateway_container'], $this->sr($r), $case);
            $this->assertStringNotContainsString('172.', $this->sentence($r), $case);
            $this->assertStringNotContainsString('{', $this->sentence($r), $case);
            $this->assertArrayNotHasKey('gateway', $ctx, $case);
        };
        $unknown('no helper');
        $good = ['addresses' => ['192.168.1.20'], 'gateway' => '192.168.1.1'];
        $this->helper($good, 60);
        $unknown('silent helper');
        foreach (['an older helper' => null, 'text' => 'x', 'no router' => ['gateway' => ''] + $good, 'no address' => ['gateway' => 'router; reboot'] + $good,
            'a list' => ['gateway' => ['192.168.1.1']] + $good, 'addresses as text' => ['addresses' => '192.168.1.20'] + $good] as $case => $network) {
            $this->helper($network);
            $unknown($case);
        }
    }

    public function test_the_helper_gives_the_home_address_when_the_installer_did_not(): void
    {
        $this->probe->addresses = ['172.18.0.5'];
        $this->helper(['addresses' => ['203.0.113.9', '172.16.0.40'], 'gateway' => '172.16.0.1']);
        $ctx = [];
        $r = $this->one('local', $ctx);
        $this->assertSame(['pass', 'local_found'], $this->sr($r));
        $this->assertSame('172.16.0.40', $r['params']['address']);
        $this->assertTrue($ctx['container']);
        // The address of the installer goes first.
        config(['cga.lan_url' => 'http://192.168.1.50:8080']);
        $this->assertSame('192.168.1.50', $this->one('local', $ctx)['params']['address']);
    }

    public function test_the_public_address_pass_fail_and_unknown_and_no_personal_data_is_sent(): void
    {
        $mode = 'ok';
        Http::fake(['echo.example.test/*' => function () use (&$mode) {
            return match ($mode) {
                'ok' => Http::response("203.0.113.24\n", 200),
                'junk' => Http::response('<html>hello</html>', 200),
                default => throw new ConnectionException('cURL error 6: Could not resolve host'),
            };
        }]);
        $ctx = [];
        $this->assertSame(['pass', 'public_found'], $this->sr($this->one('public', $ctx)));
        $this->assertSame('203.0.113.24', $ctx['public']);
        $mode = 'junk';
        $this->assertSame(['unknown', 'public_unclear'], $this->sr($this->one('public', $ctx)));
        $mode = 'down';
        $this->assertSame(['fail', 'public_no_internet'], $this->sr($this->one('public', $ctx)));
        config(['cga.network_check.echo_url' => '']);
        $this->assertSame(['unknown', 'public_off'], $this->sr($this->one('public', $ctx)));

        // A plain GET with a generic agent: no query, no body, no cookie.
        Http::assertSent(fn ($req) => $req->method() === 'GET' && $req->url() === 'https://echo.example.test/'
            && $req->body() === '' && $req->header('User-Agent') === ['network-check'] && $req->header('Cookie') === []);
    }

    public function test_upnp_is_asked_read_only_and_cgnat_and_double_nat_come_from_its_answer(): void
    {
        $wan = '100.70.1.2';
        Http::fake([
            '192.168.1.1:5000/rootDesc.xml' => Http::response('<root><device><manufacturer>Ubiquiti Inc.</manufacturer><modelName>UniFi Gateway</modelName>'
                .'<serviceList><service><serviceType>urn:schemas-upnp-org:service:WANIPConnection:1</serviceType><controlURL>/ctl/IPConn</controlURL></service></serviceList></device></root>'),
            '192.168.1.1:5000/ctl/IPConn' => function () use (&$wan) {
                return Http::response("<s:Envelope><s:Body><u:GetExternalIPAddressResponse><NewExternalIPAddress>$wan</NewExternalIPAddress></u:GetExternalIPAddressResponse></s:Body></s:Envelope>");
            },
        ]);
        $base = ['gateway' => '192.168.1.1', 'container' => false, 'public' => '203.0.113.24', 'box' => '192.168.1.40'];

        // No answer at all.
        $ctx = $base;
        $this->assertSame(['unknown', 'upnp_no_answer'], $this->sr($this->one('upnp', $ctx)));
        $this->assertSame(['unknown', 'cgnat_no_router'], $this->sr($this->one('cgnat', $ctx)));
        $this->assertSame(['unknown', 'double_nat_no_router'], $this->sr($this->one('double_nat', $ctx)));

        // The router says a shared provider address: carrier-grade NAT.
        $this->probe->ssdp = 'http://192.168.1.1:5000/rootDesc.xml';
        $ctx = $base;
        $r = $this->one('upnp', $ctx);
        $this->assertSame(['pass', 'upnp_yes'], $this->sr($r));
        $this->assertSame('100.70.1.2', $ctx['wan']);
        $this->assertSame(['Ubiquiti Inc.', 'UniFi Gateway'], $ctx['router_about']);
        $this->assertSame(['fail', 'cgnat_yes'], $this->sr($this->one('cgnat', $ctx)));

        // The router's outside address is a home-network address: two routers in a row.
        $wan = '192.168.0.10';
        $ctx = $base;
        $this->one('upnp', $ctx);
        $this->assertSame(['unknown', 'cgnat_behind_router'], $this->sr($this->one('cgnat', $ctx)));
        $this->assertSame(['fail', 'double_nat_yes'], $this->sr($this->one('double_nat', $ctx)));

        // The router holds the public address itself.
        $wan = '203.0.113.24';
        $ctx = $base;
        $this->one('upnp', $ctx);
        $this->assertSame(['pass', 'cgnat_no'], $this->sr($this->one('cgnat', $ctx)));
        $this->assertSame(['pass', 'double_nat_no'], $this->sr($this->one('double_nat', $ctx)));

        // NAT-PMP alone gives the outside address too.
        $this->probe->ssdp = null;
        $this->probe->natPmp = '100.64.0.9';
        $ctx = $base;
        $this->assertSame(['pass', 'upnp_yes'], $this->sr($this->one('upnp', $ctx)));
        $this->assertSame(['fail', 'cgnat_yes'], $this->sr($this->one('cgnat', $ctx)));

        // The echo itself sees a shared address.
        $ctx = ['public' => '100.64.3.3'];
        $this->assertSame(['fail', 'cgnat_public_shared'], $this->sr($this->one('cgnat', $ctx)));

        // Only reads were sent: the description and GetExternalIPAddress. Never a mapping request.
        Http::assertNotSent(fn ($req) => str_contains($req->body(), 'AddPortMapping') || str_contains($req->body(), 'DeletePortMapping'));
        Http::assertSent(fn ($req) => str_contains((string) ($req->header('SOAPAction')[0] ?? ''), '#GetExternalIPAddress'));

        // A description address outside the home network is never read.
        $this->probe->natPmp = null;
        $this->probe->ssdp = 'http://8.8.8.8/rootDesc.xml';
        $ctx = $base;
        $this->assertSame(['unknown', 'upnp_no_answer'], $this->sr($this->one('upnp', $ctx)));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '8.8.8.8'));
    }

    public function test_upnp_is_not_asked_from_inside_a_container(): void
    {
        $ctx = ['container' => true];
        $this->assertSame(['unknown', 'upnp_container'], $this->sr($this->one('upnp', $ctx)));
        $this->assertSame([], $this->probe->asked);
    }

    public function test_dns_pass_fail_and_unknown(): void
    {
        $ctx = [];
        $this->assertSame(['unknown', 'dns_no_name'], $this->sr($this->one('dns', $ctx)));

        $this->saveAddress('address', 'home.example.test');
        $ctx = ['public' => '203.0.113.24'];
        $this->assertSame(['fail', 'dns_none'], $this->sr($this->one('dns', $ctx)));
        $this->probe->names['home.example.test'] = ['198.51.100.7'];
        $r = $this->one('dns', $ctx);
        $this->assertSame(['fail', 'dns_elsewhere'], $this->sr($r));
        $this->assertSame('203.0.113.24', $r['params']['address']);
        $this->probe->names['home.example.test'] = ['203.0.113.24'];
        $this->assertSame(['pass', 'dns_found'], $this->sr($this->one('dns', $ctx)));

        // Through a tunnel the name leads to the provider, which is right.
        DB::table('node_public_access')->update(['method' => 'tunnel']);
        $this->probe->names['home.example.test'] = ['104.16.0.1'];
        $this->assertSame(['pass', 'dns_found'], $this->sr($this->one('dns', $ctx)));
    }

    public function test_ports_from_outside_are_unknown_without_a_linked_node(): void
    {
        $ctx = [];
        $this->assertSame(['unknown', 'ports_no_peer'], $this->sr($this->one('ports', $ctx)));
        $this->peers->answer = ['state' => 'silent'];
        $this->assertSame(['unknown', 'ports_peer_silent'], $this->sr($this->one('ports', $ctx)));
        $this->peers->answer = ['state' => 'private', 'seen' => '192.168.1.9'];
        $this->assertSame(['unknown', 'ports_peer_private'], $this->sr($this->one('ports', $ctx)));
        $this->peers->answer = ['state' => 'done', 'seen' => '203.0.113.24', 'ports' => [80 => true, 443 => true]];
        $this->assertSame(['pass', 'ports_open'], $this->sr($this->one('ports', $ctx)));
        $this->peers->answer = ['state' => 'done', 'seen' => '203.0.113.24', 'ports' => [80 => true, 443 => false]];
        $r = $this->one('ports', $ctx);
        $this->assertSame(['fail', 'ports_one_closed'], $this->sr($r));
        $this->assertSame('443', $r['params']['ports']);
        $this->peers->answer = ['state' => 'done', 'seen' => '203.0.113.24', 'ports' => [80 => false, 443 => false]];
        $this->assertSame(['fail', 'ports_closed'], $this->sr($this->one('ports', $ctx)));
    }

    public function test_the_tunnel_pass_fail_and_unknown(): void
    {
        $up = true;
        Http::fake(['home.example.test/*' => function () use (&$up) {
            return $up ? Http::response(['reach' => hash('sha256', (string) Cache::get(PublicAccess::CACHE_KEY))], 200) : Http::response('error code: 1033', 530);
        }]);
        $ctx = [];
        $this->assertSame(['unknown', 'tunnel_none'], $this->sr($this->one('tunnel', $ctx)));
        $ctx = ['method' => 'tunnel', 'name' => 'home.example.test'];
        $this->saveAddress('tunnel', 'home.example.test');
        $this->assertSame(['pass', 'tunnel_up'], $this->sr($this->one('tunnel', $ctx)));
        $up = false;
        $this->assertSame(['fail', 'tunnel_down'], $this->sr($this->one('tunnel', $ctx)));
        // A box reached by its own address has no tunnel to check.
        $ctx = ['method' => 'address', 'name' => 'home.example.test'];
        $this->assertSame(['unknown', 'tunnel_none'], $this->sr($this->one('tunnel', $ctx)));
    }

    public function test_a_full_run_through_the_endpoints_writes_every_row_and_a_verdict(): void
    {
        Http::fake(['echo.example.test/*' => Http::response('203.0.113.24', 200)]);
        $this->probe->addresses = ['172.18.0.5'];
        $this->probe->routes = $this->routes('010012AC');
        config(['cga.lan_url' => 'http://192.168.1.50']);
        $op = $this->person('op@example.test', true);

        $res = $this->actingAs($op)->postJson('/node/reach/check')->assertStatus(202);
        $id = $res->json('id');
        $this->assertTrue(Str::isUuid($id));

        $run = $this->actingAs($op)->getJson("/node/reach/check/$id")->assertOk()->assertJsonPath('status', 'done')->json();
        $this->assertSame(NetworkCheck::CHECKS, array_column($run['checks'], 'id'));
        foreach ($run['checks'] as $row) {
            $this->assertContains($row['state'], ['pass', 'fail', 'unknown'], $row['id']);
            $this->assertIsString($row['reason'], $row['id']);
        }
        // From inside a container the router cannot be asked: one way, the tunnel.
        $this->assertSame('tunnel', $run['verdict']['way']);
        $this->assertSame('unsure', $run['verdict']['reason']);

        // The page data carries the newest run.
        $this->actingAs($op)->getJson('/node/reach/data')->assertOk()->assertJsonPath('network_check.id', $id);
    }

    public function test_only_the_operator_runs_the_check_and_anyone_signed_in_reads_it(): void
    {
        Http::fake(['echo.example.test/*' => Http::response('203.0.113.24', 200)]);
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');

        $this->actingAs($pat)->postJson('/node/reach/check')->assertForbidden();
        $this->assertSame(0, DB::table('node_network_checks')->count());
        Http::assertNothingSent();

        $id = $this->actingAs($op)->postJson('/node/reach/check')->assertStatus(202)->json('id');
        $this->actingAs($pat)->getJson("/node/reach/check/$id")->assertOk()->assertJsonPath('id', $id);
        $this->actingAs($pat)->getJson('/node/reach/check/'.Str::uuid())->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->getJson("/node/reach/check/$id")->assertUnauthorized();
        $this->postJson('/node/reach/check')->assertUnauthorized();
    }

    public function test_a_running_check_is_reused_and_a_stale_one_never_blocks(): void
    {
        $op = $this->person('op@example.test', true);
        $running = (string) Str::uuid();
        DB::table('node_network_checks')->insert(['id' => $running, 'status' => 'running', 'checks' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($op)->postJson('/node/reach/check')->assertStatus(202)->assertJsonPath('id', $running);
        $this->assertSame(1, DB::table('node_network_checks')->count());

        DB::table('node_network_checks')->where('id', $running)->update(['created_at' => now()->subMinutes(30)]);
        Http::fake(['echo.example.test/*' => Http::response('203.0.113.24', 200)]);
        $new = $this->actingAs($op)->postJson('/node/reach/check')->assertStatus(202)->json('id');
        $this->assertNotSame($running, $new);
        $this->assertSame('failed', DB::table('node_network_checks')->where('id', $running)->value('status'));
    }

    public function test_a_linked_node_tries_only_the_callers_own_public_address(): void
    {
        Http::fake([
            'http://8.8.8.8/reach-check' => Http::response(['reach' => 'abc'], 200),
            'https://8.8.8.8/reach-check' => fn () => throw new ConnectionException('cURL error 7: Failed to connect'),
        ]);
        $a = PeerPortCheck::answerFor('8.8.8.8');
        $this->assertSame('done', $a['state']);
        $this->assertSame(['answered' => true, 'reach' => 'abc'], $a['ports'][80]);
        $this->assertSame(['answered' => false, 'reach' => null], $a['ports'][443]);
        // A fake that throws records no request: port 443 shows as tried by its answer above.
        Http::assertSent(fn ($r) => $r->url() === 'http://8.8.8.8/reach-check');

        // A home-network, shared or reserved address is never tried.
        foreach (['192.168.1.9', '100.64.1.1', '127.0.0.1', '169.254.169.254'] as $ip) {
            $this->assertSame('private', PeerPortCheck::answerFor($ip)['state'], $ip);
        }
        Http::assertSentCount(1); // the recorded port-80 request only: nothing more was sent
    }

    public function test_the_peer_entry_point_is_signed(): void
    {
        $found = false;
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (trim($route->uri(), '/') === 'api/federation/reach-probe') {
                $found = true;
                $this->assertContains('POST', $route->methods());
                $this->assertContains('federation.signed', $route->middleware());
            }
        }
        // SecurityHostileNodeTest lists this entry point and proves an unlinked node is refused.
        $this->assertTrue($found);
    }

    /** @return array{0: string, 1: string} */
    private function sr(array $r): array
    {
        return [$r['state'], $r['reason']];
    }
}
