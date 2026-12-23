<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\BundlePrograms;
use App\Services\Node\DirectPath;
use App\Services\Node\PublicAccess;
use App\Services\Node\TlsSites;
use App\Services\Node\ZoneData;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0673 - the direct path on the home network.
 *
 * The page "Reach from outside" shows the exact entry for the home router: the same name the
 * tunnel uses, and the home address of the box. It says whether the box holds a certificate for
 * that name. The node operator starts port 443 from the page: the request goes to the host step
 * of the box, with no terminal. One check from inside the box proves that port 443 answers for
 * the name with the certificate of the box, and compares the address the home network gives.
 *
 * Runs on the sqlite fixture connection. The request to port 443 and the name lookup are
 * replaced by a double: no socket is opened.
 */
class DirectPathTest extends TestCase
{
    private const NAME = 'statecraft.example.org';

    private const HOME = '192.168.1.210';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'instance_settings', 'node_zone', 'node_relays'] as $table) {
            Schema::dropIfExists($table);
        }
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access',
            '2026_12_17_160000_create_node_measure_samples', '2026_12_18_170000_create_node_zone_and_relays',
            '2026_12_25_110000_create_node_bundle_requests', '2027_01_24_170000_node_bundle_requests_lease'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Http::fake(['*' => Http::response([], 404)]);
        Cache::flush();
        $this->dir = sys_get_temp_dir().'/direct-path-test-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir.'/tls');
        config(['cga.broker.tls_path' => $this->dir.'/tls']);
    }

    protected function tearDown(): void
    {
        foreach (['node_bundle_requests', 'node_measure_samples', 'node_zone', 'node_relays'] as $table) {
            Schema::dropIfExists($table);
        }
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The box has a public name (the one the tunnel uses) and a home address. */
    private function namedBox(): void
    {
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'tunnel', 'public_host' => self::NAME, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('node_zone')->insert(['id' => (string) Str::uuid(), 'lan_ipv4' => self::HOME, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Puts a certificate for the name in the folder of the box. Returns its text. */
    private function certificateFor(string $name, string $file): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']), null, $key, 60, ['digest_alg' => 'sha256']), $pem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($this->dir.'/tls/'.$file.'.crt', $pem);
        file_put_contents($this->dir.'/tls/'.$file.'.key', $keyPem);

        return $pem;
    }

    /** Replaces the socket and the name lookup. $seen is what port 443 shows; $addresses is what the home network answers. */
    private function fakeNetwork(?array $seen, array $addresses): void
    {
        $this->app->bind(DirectPath::class, fn ($app) => new class($app->make(PublicAccess::class), $app->make(ZoneData::class), $app->make(TlsSites::class), $seen, $addresses) extends DirectPath
        {
            public function __construct(PublicAccess $a, ZoneData $z, TlsSites $s, private readonly ?array $seen, private readonly array $addresses)
            {
                parent::__construct($a, $z, $s);
            }

            protected function probe(string $name): ?array
            {
                if ($this->seen === null) {
                    return null;
                }
                // The app behind port 443 answers the check path with the hash of the one-time value, as the real route does.
                $body = $this->seen['body'] ?? json_encode(['reach' => app(PublicAccess::class)->answer()]);

                return ['certificate' => $this->seen['certificate'], 'status' => 200, 'body' => $body];
            }

            protected function resolve(string $name): array
            {
                return $this->addresses;
            }
        });
    }

    public function test_the_page_shows_the_exact_router_entry_and_the_certificate_of_the_name(): void
    {
        $owner = $this->person('owner@example.test', true);
        $reader = $this->person('reader@example.test');

        // A box with no name and no home address says so and gives no entry.
        $first = $this->actingAs($owner)->getJson('/node/reach/data')->assertOk()->json('direct');
        $this->assertNull($first['name']);
        $this->assertNull($first['router']);

        $this->namedBox();
        $direct = $this->actingAs($owner)->getJson('/node/reach/data')->assertOk()->json('direct');
        // The name is the one the tunnel uses, so the address and the sign-in stay the same at home.
        $this->assertSame(self::NAME, $direct['name']);
        $this->assertSame(self::HOME, $direct['home_address']);
        $this->assertSame([
            'name' => self::NAME, 'address' => self::HOME,
            'hosts' => self::HOME.' '.self::NAME,
            'dnsmasq' => 'address=/'.self::NAME.'/'.self::HOME,
            'unbound' => 'local-data: "'.self::NAME.'. IN A '.self::HOME.'"',
        ], $direct['router']);
        // The entry is the same line the zone export makes for a resolver inside the home.
        $this->assertNull($direct['certificate'], 'No certificate for the name is on the box yet.');
        $this->assertSame('unknown', $direct['service']['state']);

        // A certificate for every name under the domain covers the name.
        $this->certificateFor('*.example.org', 'wildcard.example.org');
        $direct = $this->actingAs($reader)->getJson('/node/reach/data')->assertOk()->json('direct');
        $this->assertSame('*.example.org', $direct['certificate']['covers']);
        $this->assertNotNull($direct['certificate']['expires_at']);
        $this->assertNull($direct['commands'], 'A reader gets no commands.');

        // The page itself carries the same data.
        $this->actingAs($owner)->get('/node/reach')->assertOk()->assertInertia(fn ($page) => $page->component('Node/Reach')
            ->where('direct.name', self::NAME)->where('direct.router.address', self::HOME)->has('direct.commands.start'));
        $vue = (string) file_get_contents(resource_path('js/Pages/Node/Reach.vue'));
        foreach (['data-direct-path', 'state.direct.router.name', 'state.direct.router.address', "askDirect('start')", 'checkDirect'] as $part) {
            $this->assertStringContainsString($part, $vue);
        }
    }

    public function test_the_operator_starts_port_443_from_the_page_and_the_host_step_carries_it_out(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->namedBox();
        $this->certificateFor(self::NAME, self::NAME);

        $this->actingAs($this->person('reader@example.test'))->postJson('/node/reach/direct', ['action' => 'start'])->assertForbidden();
        $state = $this->actingAs($owner)->postJson('/node/reach/direct', ['action' => 'start'])->assertOk()->json('direct');
        $this->assertSame('start', $state['service']['waiting']);
        // The list of names was written before the request, so the service starts with the certificate of the box.
        $this->assertStringContainsString('server_name '.self::NAME.';', (string) file_get_contents($this->dir.'/tls/conf/sites.conf'));

        // The host step of the box takes the request: the profile tls and the one service, nothing else.
        $this->assertSame(0, Artisan::call('node:bundle-host', ['step' => 'claim']));
        $plan = (array) json_decode(trim(Artisan::output()), true);
        $this->assertSame([DirectPath::PROGRAM, 'start', 'tls', ['tlsproxy']], [$plan['program'], $plan['action'], $plan['profile'], $plan['services']]);
        $this->assertStringContainsString('"tls"', (string) file_get_contents(base_path('scripts/ops/bundle_supervisor.py')));
        $this->travel(1)->seconds();
        $this->assertSame(0, Artisan::call('node:bundle-host', ['step' => 'report', 'id' => $plan['id'],
            '--state' => json_encode(['services' => ['tlsproxy' => ['running' => true, 'health' => 'none', 'memory' => '8MiB / 7GiB', 'processes' => 3]], 'folders' => []]), '--message' => 'Started.']), Artisan::output());
        $state = $this->actingAs($owner)->getJson('/node/reach/data')->assertOk()->json('direct');
        $this->assertSame(['running', null], [$state['service']['state'], $state['service']['waiting']]);

        // The operator stops it the same way.
        $this->actingAs($owner)->postJson('/node/reach/direct', ['action' => 'stop'])->assertOk()->assertJsonPath('direct.service.waiting', 'stop');
        $this->assertSame('tls', BundlePrograms::plan(DirectPath::PROGRAM)['profile']);
    }

    public function test_the_check_proves_that_port_443_answers_for_the_name_with_the_certificate_of_the_box(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->namedBox();
        $this->actingAs($this->person('reader@example.test'))->postJson('/node/reach/direct/check')->assertForbidden();

        // No certificate for the name: the check says so and opens no connection.
        $this->fakeNetwork(null, []);
        $this->actingAs($owner)->postJson('/node/reach/direct/check')->assertOk()
            ->assertJsonPath('direct.last_check.status', 'no_certificate')->assertJsonPath('direct.last_check.router', 'none');

        $own = $this->certificateFor(self::NAME, self::NAME);
        // Port 443 is not started.
        $this->actingAs($owner)->postJson('/node/reach/direct/check')->assertOk()->assertJsonPath('direct.last_check.status', 'no_service');

        // Port 443 shows another certificate: the name would give a browser warning.
        $other = $this->certificateFor('other.example.org', 'other.example.org');
        $this->fakeNetwork(['certificate' => $other], ['203.0.113.9']);
        $this->actingAs($owner)->postJson('/node/reach/direct/check')->assertOk()
            ->assertJsonPath('direct.last_check.status', 'wrong_certificate')
            // The home network gives another address for the name: devices at home still use the outside path.
            ->assertJsonPath('direct.last_check.router', 'other');

        // Port 443 shows the certificate of the box, but another program answers behind it.
        $this->fakeNetwork(['certificate' => $own, 'body' => '{"reach":"not-this-box"}'], [self::HOME]);
        $this->actingAs($owner)->postJson('/node/reach/direct/check')->assertOk()->assertJsonPath('direct.last_check.status', 'wrong_answer');

        // The direct path works: the certificate of the box for the name, this box behind it, and the home address from the home network.
        $this->fakeNetwork(['certificate' => $own], [self::HOME]);
        $done = $this->actingAs($owner)->postJson('/node/reach/direct/check')->assertOk()->json('direct.last_check');
        $this->assertSame(['ok', 'home'], [$done['status'], $done['router']]);
        // The result stays on the page for a reader.
        $this->assertSame('ok', $this->actingAs($this->person('guest@example.test'))->getJson('/node/reach/data')->json('direct.last_check.status'));
        $this->assertNull(Cache::get(PublicAccess::CACHE_KEY), 'The one-time value of the check is removed.');
    }

    public function test_outside_the_tunnel_is_used_and_the_display_of_the_box_uses_localhost(): void
    {
        // The public address check of the tunnel is unchanged, and the direct path adds no public route.
        $routes = (string) file_get_contents(base_path('routes/web.php'));
        $this->assertStringContainsString("Route::post('/direct', [\$p, 'direct'])", $routes);
        $this->assertStringContainsString("Route::post('/direct/check', [\$p, 'directCheck'])", $routes);
        $this->assertSame('http://nginx:80', PublicAccess::SERVICE_URL, 'The tunnel still sends outside traffic to the web server of the box.');
        // The display of the box opens the local address. It does not go through port 443 or the tunnel.
        // Its address is its own setting on the box (urls.conf), and the display test of the installer holds the local address.
        $this->assertStringContainsString('urls.conf', (string) file_get_contents(base_path('kiosk/kiosk.sh')));
        $this->assertStringContainsString('statecraft=http://localhost:8080/workspace', (string) file_get_contents(base_path('tests/deploy/test_kiosk_screen.sh')));
        // The TLS service passes the name and the secure scheme to the app, so the session cookie of the name is the same on both paths.
        $inc = (string) file_get_contents(base_path('docker/nginx/tls-app.inc'));
        $this->assertStringContainsString('proxy_set_header Host              $host;', $inc);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Proto https;', $inc);
    }
}
