<?php

namespace Tests\Feature;

use App\Services\AuditService;
use App\Services\Federation\BrokerCredentialService;
use App\Services\Node\PublicAccess;
use App\Support\CredentialVault;
use App\Support\SecretInput;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * W-0824, W-0539 - a key reaches the store of the box by a pipe on standard input, with no page:
 * mesh:dns-token for the DNS key of a domain and node:tunnel-token-in for the tunnel token.
 * The value is never in the output, never an argument and never in the audit entry. The check
 * prints names only. Runs on the sqlite fixture connection. No request leaves the test.
 */
class KeysByPipeTest extends TestCase
{
    private string $dir;

    /** @var list<array<string,mixed>> what the audit service was given */
    private array $audited = [];

    /** What the faked provider answers: the zone list of the key and the tunnel list status. */
    private array $zones = [];

    private int $tunnelStatus = 200;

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        $this->dir = sys_get_temp_dir().'/keys-by-pipe-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir);
        config(['cga.broker.credentials_path' => $this->dir.'/credentials.json']);

        // The audit chain needs PostgreSQL. The test keeps what the entry would carry.
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(function (...$args) {
                $this->audited[] = $args;

                return new \App\Models\AuditEntry;
            });
        });

        Http::fake(function (Request $r) {
            if (str_contains($r->url(), '/cfd_tunnel')) {
                return Http::response(['success' => $this->tunnelStatus === 200, 'result' => []], $this->tunnelStatus);
            }
            if (str_contains($r->url(), '/client/v4/zones')) {
                $name = (string) ($r->data()['name'] ?? '');

                return Http::response(['success' => true, 'result' => array_values(array_filter($this->zones, fn ($z) => $z['name'] === $name))], 200);
            }

            return Http::response('', 404);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** What standard input gives to the next command. */
    private function pipe(string $text, bool $terminal = false): void
    {
        $this->app->instance(SecretInput::class, new class($text, $terminal) extends SecretInput
        {
            public function __construct(private string $text, private bool $terminal) {}

            public function isTerminal(): bool
            {
                return $this->terminal;
            }

            public function read(): string
            {
                return trim($this->text);
            }
        });
    }

    /** @return array{0:int,1:string} exit code and everything the command printed */
    private function run_(string $command, array $args): array
    {
        $code = Artisan::call($command, $args);

        return [$code, Artisan::output()];
    }

    private function dnsKey(): string
    {
        return 'cfk'.Str::random(37);
    }

    private function operator(string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Op', 'email' => $email, 'password' => Hash::make(Str::random(12)), 'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_the_dns_key_goes_from_standard_input_to_the_store_and_is_never_shown(): void
    {
        $key = $this->dnsKey();
        $this->zones = [['id' => 'zone0123abc', 'name' => 'example.org', 'permissions' => ['#zone:read', '#dns_records:edit', '#dns_records:read'], 'account' => ['id' => 'acct42']]];

        // The zone id is asked from the provider with the key, so nobody copies an id by hand.
        $this->pipe($key."\n");
        [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'Example.org']);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString($key, $out);
        $this->assertStringContainsString('zone0123abc', $out);

        $store = app(BrokerCredentialService::class);
        $this->assertSame($key, $store->tokenFor('example.org'));
        $this->assertSame('zone0123abc', $store->zoneFor('example.org'));
        $this->assertSame('local', $store->sourceOf('example.org'));
        // At rest the key is encrypted, and the audit entry names the domain and the zone only.
        $this->assertStringNotContainsString($key, (string) file_get_contents($this->dir.'/credentials.json'));
        $this->assertNotEmpty($this->audited);
        $this->assertStringNotContainsString($key, json_encode($this->audited));
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.$key) && str_starts_with($r->url(), 'https://api.cloudflare.com/client/v4/zones'));

        // The check prints names only: the zone, the permission names, and the two answers.
        [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--check' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('zone: example.org', $out);
        $this->assertStringContainsString('permissions: #dns_records:edit, #dns_records:read, #zone:read', $out);
        $this->assertStringContainsString('may change DNS records: yes', $out);
        $this->assertStringContainsString('may list tunnels: yes', $out);
        $this->assertStringNotContainsString($key, $out);

        // A key that the provider refuses for tunnels says no.
        $this->tunnelStatus = 403;
        [, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--check' => true]);
        $this->assertStringContainsString('may list tunnels: no', $out);

        // Forget removes it. A second forget is a plain answer.
        [$code] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--forget' => true]);
        $this->assertSame(0, $code);
        $this->assertFalse($store->has('example.org'));
        [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--check' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No key is stored', $out);
    }

    public function test_the_dns_key_is_refused_when_it_is_typed_empty_or_for_a_zone_it_cannot_see(): void
    {
        $key = $this->dnsKey();
        $store = app(BrokerCredentialService::class);

        // Typed at a terminal: refused, nothing is read.
        $this->pipe($key, true);
        [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--zone-id' => 'zone1']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('pipe', $out);

        // Nothing on standard input, or more than one word.
        foreach (['', "two words\n"] as $text) {
            $this->pipe($text);
            [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--zone-id' => 'zone1']);
            $this->assertSame(1, $code, $out);
        }

        // The provider shows no zone of this name to the key: nothing is stored, the key is not shown.
        $this->zones = [['id' => 'zoneother', 'name' => 'example.net', 'permissions' => ['#dns_records:edit']]];
        $this->pipe($key);
        [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org']);
        $this->assertSame(1, $code);
        $this->assertStringNotContainsString($key, $out);

        // A name that is not a domain.
        $this->pipe($key);
        [$code] = $this->run_('mesh:dns-token', ['domain' => 'not a domain', '--zone-id' => 'zone1']);
        $this->assertSame(1, $code);

        $this->assertSame([], $store->domains());
        $this->assertSame([], $this->audited);

        // With the zone id given, no question goes to the provider and the key is stored.
        $asked = count(Http::recorded());
        $this->pipe($key);
        [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--zone-id' => 'zone1']);
        $this->assertSame(0, $code, $out);
        $this->assertCount($asked, Http::recorded(), 'No request is expected when the zone id is given.');
        $this->assertSame($key, $store->tokenFor('example.org'));
        $this->assertStringNotContainsString($key, $out);
    }

    public function test_a_key_stored_by_a_root_command_belongs_to_the_web_process(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Only a root process can give a file to another owner.');
        }
        // As on a box: the folder above the store belongs to the web process, the command runs as root.
        $base = $this->dir.'/app';
        File::ensureDirectoryExists($base);
        chown($base, 33);
        chgrp($base, 33);
        config(['cga.broker.credentials_path' => $base.'/broker/credentials.json']);

        $this->pipe($this->dnsKey());
        [$code, $out] = $this->run_('mesh:dns-token', ['domain' => 'example.org', '--zone-id' => 'zone1']);
        $this->assertSame(0, $code, $out);

        clearstatcache();
        foreach ([$base.'/broker' => 0700, $base.'/broker/credentials.json' => 0600] as $path => $mode) {
            $this->assertSame(33, fileowner($path), $path);
            $this->assertSame(33, filegroup($path), $path);
            $this->assertSame($mode, fileperms($path) & 0777, $path);
        }
    }

    public function test_the_tunnel_token_goes_from_standard_input_to_the_vault_under_the_node_operator(): void
    {
        $op = $this->operator('op@example.test');
        $token = 'ey'.Str::random(150);

        $this->pipe($token."\n");
        [$code, $out] = $this->run_('node:tunnel-token-in', ['host' => 'https://Home.Example.test/']);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString($token, $out);

        $row = DB::table('node_public_access')->first();
        $this->assertSame('home.example.test', $row->public_host);
        $this->assertSame('tunnel', $row->method);
        $this->assertStringNotContainsString($token, json_encode($row));
        $secret = DB::table('user_secrets')->where('provider', PublicAccess::PROVIDER)->first();
        $this->assertSame($op, (string) $secret->owner_id);
        $this->assertStringNotContainsString($token, $secret->ciphertext);
        $this->assertSame($token, CredentialVault::open($secret));
        // The command that writes the token file for the tunnel service finds it.
        $this->assertSame($token, app(PublicAccess::class)->tokenForFile());
    }

    public function test_the_tunnel_token_is_refused_when_it_is_typed_not_a_token_or_the_operator_is_not_clear(): void
    {
        $token = 'ey'.Str::random(150);

        // No node operator on the box.
        $this->pipe($token);
        [$code, $out] = $this->run_('node:tunnel-token-in', ['host' => 'home.example.test']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No node operator', $out);

        $this->operator('one@example.test');
        $two = $this->operator('two@example.test');

        // Two operators: the command asks which one.
        $this->pipe($token);
        [$code, $out] = $this->run_('node:tunnel-token-in', ['host' => 'home.example.test']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--operator', $out);

        // Typed at a terminal, empty, or not a token, or not an address.
        $this->pipe($token, true);
        $this->assertSame(1, $this->run_('node:tunnel-token-in', ['host' => 'home.example.test', '--operator' => 'two@example.test'])[0]);
        $this->pipe('');
        $this->assertSame(1, $this->run_('node:tunnel-token-in', ['host' => 'home.example.test', '--operator' => 'two@example.test'])[0]);
        $this->pipe('not a token');
        $this->assertSame(1, $this->run_('node:tunnel-token-in', ['host' => 'home.example.test', '--operator' => 'two@example.test'])[0]);
        $this->pipe($token);
        [$code, $out] = $this->run_('node:tunnel-token-in', ['host' => 'not a host', '--operator' => 'two@example.test']);
        $this->assertSame(1, $code);
        $this->assertStringNotContainsString($token, $out);
        $this->assertSame(0, DB::table('node_public_access')->count());
        $this->assertSame(0, DB::table('user_secrets')->where('provider', PublicAccess::PROVIDER)->count());

        // With the operator named it is stored under that person.
        $this->pipe($token);
        [$code, $out] = $this->run_('node:tunnel-token-in', ['host' => 'home.example.test', '--operator' => 'two@example.test']);
        $this->assertSame(0, $code, $out);
        $this->assertSame($two, (string) DB::table('user_secrets')->where('provider', PublicAccess::PROVIDER)->value('owner_id'));
    }

    public function test_the_real_reader_takes_one_bounded_value_from_a_real_pipe(): void
    {
        // A real process with a real pipe on standard input, as docker compose exec -T gives it.
        $read = function (string $input): array {
            $code = 'require $argv[1]; $r = new App\\Support\\SecretInput; echo json_encode([$r->isTerminal(), $r->read()]);';
            $p = new Process([PHP_BINARY, '-r', $code, '--', app_path('Support/SecretInput.php')]);
            $p->setInput($input)->setTimeout(30)->mustRun();

            return json_decode($p->getOutput(), true);
        };

        $key = $this->dnsKey();
        $this->assertSame([false, $key], $read($key."\r\n"));
        $this->assertSame([false, ''], $read(''));
        $this->assertSame([false, str_repeat('a', SecretInput::MAX_BYTES)], $read(str_repeat('a', SecretInput::MAX_BYTES)));
        $this->assertSame([false, ''], $read(str_repeat('a', SecretInput::MAX_BYTES + 1)));
    }
}
