<?php

namespace Tests\Feature;

use App\Http\Controllers\Federation\HostedDomainsController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Credentials\DomainAssets;
use App\Services\Credentials\DomainHosting;
use App\Services\Credentials\Domains\AcmeDelegation;
use App\Services\Credentials\Domains\AcmeProcess;
use App\Services\Credentials\Domains\CertificateIssuer;
use App\Services\Credentials\Domains\DnsCnameLookup;
use App\Services\Credentials\Domains\DnsTxtLookup;
use App\Services\Credentials\Domains\LegoCertificateIssuer;
use App\Services\Credentials\Domains\LocalTestIssuer;
use App\Services\Federation\MultiplexClient;
use App\Services\Node\TlsSites;
use App\Support\CredentialVault;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0498 - an own domain gets its certificate by challenge delegation, the box renews it, the box
 * serves it, a granted box hosts it with its own key, and removing one record revokes it.
 *
 * The certificate authority of the test is a double of the certificate client program. It plays
 * a local test certificate service over a test zone: it reads the signing request, follows the
 * CNAME record of the test zone the way the real service does, and signs only when the record
 * points into the delegated zone. It signs with an authority that exists for the test only.
 * Runs on the sqlite fixture connection. No outside request is made. The DNS token of the test
 * zone is a placeholder text.
 */
class DomainCertificatesTest extends TestCase
{
    private const ZONE = 'acme.mesh.example';

    private const TOKEN_PLACEHOLDER = 'placeholder-dns-value-of-the-challenge-zone';

    private string $dir;

    /** The test zone: host => CNAME target. */
    private \ArrayObject $cnames;

    /** What the certificate client program was started with: [args, env] for each run. */
    private \ArrayObject $runs;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users', 'instance_settings', 'federation_peers'] as $table) {
            Schema::dropIfExists($table);
        }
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
            $t->string('tree_name', 255)->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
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
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->default(0);
            $t->bigInteger('peer_head_seq')->default(0);
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households',
            '2026_12_18_150000_create_addresses_and_credential_assets'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'federation_enabled' => true, 'tree_name' => 'meck.nc.usa.earth',
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->dir = sys_get_temp_dir().'/domain-cert-test-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir);
        config([
            'cga.federation_self_url' => 'https://meck.example.test', 'cga.reach.mesh_roots' => ['worldofstatecraft.org'],
            'cga.broker.tls_path' => $this->dir.'/tls',
            'cga.broker.credentials_path' => $this->dir.'/credentials.json',
            'cga.own_domains.acme' => ['provider' => 'lego', 'email' => 'certs@example.org', 'server' => 'https://ca.example.test/dir',
                'delegate_zone' => self::ZONE, 'dns_provider' => 'cloudflare', 'dns_resolvers' => '', 'lego_bin' => 'lego',
                'test_days' => 90, 'test_path' => $this->dir.'/test-ca', 'renew_days' => 30],
        ]);
        // This box holds the DNS key of the challenge zone (the credential of the domain above it).
        file_put_contents($this->dir.'/credentials.json', json_encode(['domains' => ['mesh.example' => [
            'zone_id' => 'zone-test', 'token_encrypted' => Crypt::encryptString(self::TOKEN_PLACEHOLDER), 'source' => 'local', 'from_server_id' => null, 'updated_at' => time(),
        ]]]));
        Cache::flush();
        Http::fake(['*' => Http::response([], 404)]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->cnames = new \ArrayObject;
        $this->runs = new \ArrayObject;
        $this->app->instance(DnsCnameLookup::class, new class($this->cnames) implements DnsCnameLookup
        {
            public function __construct(private readonly \ArrayObject $zone) {}

            public function cname(string $host): ?string
            {
                return $this->zone[$host] ?? '';
            }
        });
        // The certificate client program and the certificate authority behind it, as one double.
        $this->app->instance(AcmeProcess::class, new class($this->cnames, $this->runs, self::ZONE, self::TOKEN_PLACEHOLDER) implements AcmeProcess
        {
            public function __construct(private readonly \ArrayObject $zone, private readonly \ArrayObject $runs, private readonly string $delegated, private readonly string $token) {}

            public function run(array $args, array $env, string $workDir): int
            {
                $this->runs[] = [$args, $env];
                $csr = (string) file_get_contents($args[array_search('--csr', $args, true) + 1]);
                $domain = (string) openssl_csr_get_subject($csr)['CN'];
                // The authority proves the domain by DNS. The challenge name must point into the delegated zone,
                // and the client must hold the key of that zone to write the answer there.
                $target = $this->zone['_acme-challenge.'.$domain] ?? '';
                if (! str_ends_with($target, '.'.$this->delegated) || ($env['CLOUDFLARE_DNS_API_TOKEN'] ?? '') !== $this->token) {
                    return 1;
                }
                $certificate = app(LocalTestIssuer::class)->sign($csr, $domain, 90);
                @mkdir($workDir.'/certificates', 0700, true);
                file_put_contents($workDir.'/certificates/'.$domain.'.crt', $certificate);

                return 0;
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function trustedBox(string $label): string
    {
        $serverId = (string) Str::uuid();
        DB::table('federation_peers')->insert([
            'id' => (string) Str::uuid(), 'server_id' => $serverId, 'name' => $label, 'url' => "https://{$label}.example.test",
            'public_key' => 'key-of-'.$label, 'status' => FederationPeer::STATUS_TRUST_ESTABLISHED, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $serverId;
    }

    private function txtAnswers(?array $values): void
    {
        $this->app->instance(DnsTxtLookup::class, new class($values) implements DnsTxtLookup
        {
            public function __construct(private readonly ?array $values) {}

            public function txt(string $host): ?array
            {
                return $this->values;
            }
        });
    }

    /** Adds a domain for the person and proves it. Returns the page data of the domain. */
    private function verifiedDomain(User $by, string $name): array
    {
        $view = $this->actingAs($by)->postJson('/settings/domains', ['owner_type' => 'user', 'owner_id' => (string) $by->id, 'name' => $name])->assertOk()->json();
        $domain = collect($view['domains'])->firstWhere('name', $name);
        $this->txtAnswers([$domain['record']['value']]);
        $this->actingAs($by)->postJson("/settings/domains/{$domain['id']}/verify")->assertOk()->assertJsonPath('checked.result', 'verified');

        return $domain;
    }

    private function sealedKey(string $certificateId): string
    {
        return (string) CredentialVault::open(DB::table('user_secrets')->where('id', $certificateId)->first());
    }

    public function test_a_certificate_comes_by_challenge_delegation_with_a_key_made_on_the_box(): void
    {
        $ann = $this->person('ann@example.test');
        $domain = $this->verifiedDomain($ann, 'rivers.example');

        // The holder sees the one CNAME record to publish. It points the challenge name into the zone of the mesh.
        $this->assertSame('CNAME', $domain['delegation']['type']);
        $this->assertSame('_acme-challenge.rivers.example', $domain['delegation']['host']);
        $this->assertStringEndsWith('.'.self::ZONE, $domain['delegation']['value']);
        // A member who does not act for the holder does not see the records.
        $bo = $this->person('bo@example.test');
        $this->assertSame([], $this->actingAs($bo)->getJson('/settings/domains/list')->json('domains'));
        $this->actingAs($bo)->postJson("/settings/domains/{$domain['id']}/certificates")->assertStatus(422);

        // Before the record is published no certificate is made. The request is saved with the reason.
        $view = $this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/certificates")->assertOk()->json();
        $this->assertSame([CertificateIssuer::NEEDS_ACME], array_column($view['domains'][0]['certificates'], 'state'));
        $this->assertSame('Publish the CNAME record first. The request is saved.', $view['domains'][0]['certificates'][0]['note']);
        $this->assertCount(0, $this->runs, 'The certificate client is not started before the record is there.');

        // The holder publishes the record. The same request now gets a certificate, and the waiting request is replaced.
        $this->cnames[$domain['delegation']['host']] = $domain['delegation']['value'];
        $response = $this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/certificates")->assertOk();
        $certificates = $response->json('domains.0.certificates');
        $this->assertSame([CertificateIssuer::ISSUED], array_column($certificates, 'state'));
        $this->assertSame(LocalTestIssuer::NAME, $certificates[0]['issuer']);

        // The key was made on this box. It is sealed, and no answer and no program argument holds it.
        $key = $this->sealedKey($certificates[0]['id']);
        $this->assertStringContainsString('PRIVATE KEY', $key);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $response->getContent());
        [$args, $env] = $this->runs[0];
        $this->assertSame(['lego', '--accept-tos', '--email', 'certs@example.org', '--dns', 'cloudflare', '--csr'], array_slice($args, 0, 7));
        $this->assertSame(['--server', 'https://ca.example.test/dir', 'run'], array_slice($args, -3));
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($args));
        // The program gets the key of the delegated zone for this one run. The holder's own DNS key is never asked for.
        $this->assertSame(['CLOUDFLARE_DNS_API_TOKEN'], array_keys($env));
        $this->assertStringNotContainsString(self::TOKEN_PLACEHOLDER, (string) $response->getContent().json_encode($args));
        $pem = (string) DB::table('credential_assets')->where('credential_id', $certificates[0]['id'])->value('certificate_pem');
        $this->assertTrue(openssl_x509_check_private_key($pem, $key));
        $this->assertStringContainsString('DNS:rivers.example', openssl_x509_parse($pem)['extensions']['subjectAltName']);

        // The box serves the domain on port 443 with its own certificate file.
        $this->assertSame($pem, (string) file_get_contents($this->dir.'/tls/domains/rivers.example.crt'));
        $this->assertSame($key, (string) file_get_contents($this->dir.'/tls/domains/rivers.example.key'));
        $conf = (string) file_get_contents($this->dir.'/tls/conf/sites.conf');
        $this->assertStringContainsString('server_name rivers.example;', $conf);
        $this->assertStringContainsString('ssl_certificate     /certs/domains/rivers.example.crt;', $conf);
        $this->assertSame('rivers.example', app(TlsSites::class)->covering('rivers.example')['name']);

        // With no email, no zone or no key of the zone, the request waits and the program is not started.
        $runs = count($this->runs);
        config(['cga.broker.credentials_path' => $this->dir.'/none.json']);
        $this->assertSame('This box holds no DNS key for the challenge zone. The request is saved.', app(LegoCertificateIssuer::class)->request('rivers.example')['note']);
        config(['cga.own_domains.acme.delegate_zone' => '']);
        $this->assertSame(CertificateIssuer::NEEDS_ACME, app(LegoCertificateIssuer::class)->request('rivers.example')['state']);
        $this->assertCount($runs, $this->runs);
    }

    public function test_the_box_renews_a_certificate_before_it_ends_and_stops_when_the_cname_record_is_gone(): void
    {
        $ann = $this->person('ann@example.test');
        $domain = $this->verifiedDomain($ann, 'rivers.example');
        $this->cnames[$domain['delegation']['host']] = $domain['delegation']['value'];
        $first = $this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/certificates")->assertOk()->json('domains.0.certificates.0');
        $firstKey = $this->sealedKey($first['id']);
        $this->txtAnswers(null);

        // Forty days on, fifty days are left: the scheduled check asks for nothing.
        $this->travel(40)->days();
        $this->artisan('domains:check')->expectsOutputToContain('Certificates due: 0. Renewed: 0. Not renewed: 0.')->assertSuccessful();
        $this->assertCount(1, $this->runs);

        // Sixty-five days on, twenty-five days are left: the check gets a new certificate with a new key.
        $this->travel(25)->days();
        $this->artisan('domains:check')->expectsOutputToContain('Certificates due: 1. Renewed: 1. Not renewed: 0.')->assertSuccessful();
        $rows = DB::table('credential_assets')->where('asset_type', 'certificate')->get();
        $this->assertCount(1, $rows, 'The new certificate replaces the old one.');
        $this->assertNotSame($first['id'], $rows[0]->credential_id);
        $this->assertSame(CertificateIssuer::ISSUED, $rows[0]->state);
        $newKey = $this->sealedKey((string) $rows[0]->credential_id);
        $this->assertNotSame($firstKey, $newKey);
        $this->assertNull(DB::table('user_secrets')->where('id', $first['id'])->first(), 'The old key is removed.');
        $this->assertSame($newKey, (string) file_get_contents($this->dir.'/tls/domains/rivers.example.key'), 'The served key is the new one.');
        $this->assertSame((string) $ann->id, DB::table('user_secrets')->where('id', $rows[0]->credential_id)->value('user_id'));

        // The holder removes the CNAME record. The certificate cannot be renewed. It stays until its end, with the reason.
        unset($this->cnames[$domain['delegation']['host']]);
        DB::table('credential_assets')->where('credential_id', $rows[0]->credential_id)->update(['expires_at' => now()->addDays(5)]);
        $this->assertSame(['due' => 1, 'renewed' => 0, 'failed' => 1], app(DomainAssets::class)->renewDue());
        $this->assertStringStartsWith('Renewal did not succeed. Publish the CNAME record first.', (string) DB::table('credential_assets')->where('credential_id', $rows[0]->credential_id)->value('note'));

        // A box with no certificate service asks for nothing.
        config(['cga.own_domains.acme.provider' => 'none']);
        $this->assertSame(['due' => 0, 'renewed' => 0, 'failed' => 0], app(DomainAssets::class)->renewDue());
    }

    public function test_removing_the_verification_record_revokes_the_certificate_and_the_box_stops_serving(): void
    {
        $ann = $this->person('ann@example.test');
        $domain = $this->verifiedDomain($ann, 'rivers.example');
        $this->cnames[$domain['delegation']['host']] = $domain['delegation']['value'];
        $certificate = $this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/certificates")->assertOk()->json('domains.0.certificates.0');
        $box = $this->trustedBox('boxb');
        $this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/boxes", ['server_id' => $box])->assertOk();
        $this->assertSame(['rivers.example'], array_column(app(DomainHosting::class)->hostedFor($box), 'domain'));
        $this->assertFileExists($this->dir.'/tls/domains/rivers.example.key');

        // A lookup with no answer changes nothing.
        $this->txtAnswers(null);
        $this->travel(2)->days();
        $this->artisan('domains:check')->assertSuccessful();
        $this->assertFileExists($this->dir.'/tls/domains/rivers.example.crt');

        // The holder removes the one record. The next check ends everything that hung on it.
        $this->txtAnswers([]);
        $this->travel(2)->days();
        $this->artisan('domains:check')->expectsOutputToContain('No longer verified: 1.')->assertSuccessful();
        $this->assertSame('unverified', DB::table('credential_assets')->where('credential_id', $domain['id'])->value('state'));
        $this->assertSame(DomainAssets::REVOKED, DB::table('credential_assets')->where('credential_id', $certificate['id'])->value('state'));
        $this->assertFileDoesNotExist($this->dir.'/tls/domains/rivers.example.crt');
        $this->assertFileDoesNotExist($this->dir.'/tls/domains/rivers.example.key');
        $this->assertStringNotContainsString('rivers.example', (string) file_get_contents($this->dir.'/tls/conf/sites.conf'));
        $this->assertNull(app(TlsSites::class)->covering('rivers.example'));
        // The granted box is told nothing more about the domain, and no renewal is tried.
        $this->assertSame([], app(DomainHosting::class)->hostedFor($box));
        $runs = count($this->runs);
        DB::table('credential_assets')->where('credential_id', $certificate['id'])->update(['expires_at' => now()->addDays(3)]);
        $this->assertSame(['due' => 0, 'renewed' => 0, 'failed' => 0], app(DomainAssets::class)->renewDue());
        $this->assertCount($runs, $this->runs);

        // The record comes back. The domain is verified again, and the revoked certificate stays revoked: a new one is asked for.
        $this->txtAnswers([$domain['record']['value']]);
        $this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/verify")->assertOk()->assertJsonPath('checked.result', 'verified');
        app(DomainHosting::class)->syncServed();
        $this->assertFileDoesNotExist($this->dir.'/tls/domains/rivers.example.crt');
        $states = array_column($this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/certificates")->assertOk()->json('domains.0.certificates'), 'state');
        sort($states);
        $this->assertSame([CertificateIssuer::ISSUED, DomainAssets::REVOKED], $states);
        $this->assertFileExists($this->dir.'/tls/domains/rivers.example.crt');
    }

    public function test_a_granted_box_hosts_the_domain_with_its_own_key_until_the_grant_ends(): void
    {
        // The holding side: only a verified domain with an active grant is named to the asking box, with the CNAME record.
        $ann = $this->person('ann@example.test');
        $domain = $this->verifiedDomain($ann, 'rivers.example');
        $boxB = $this->trustedBox('boxb');
        $boxC = $this->trustedBox('boxc');
        $this->actingAs($ann)->postJson("/settings/domains/{$domain['id']}/boxes", ['server_id' => $boxB])->assertOk();
        $request = Request::create('/api/federation/hosted-domains', 'POST');
        $request->attributes->set('peer', FederationPeer::query()->where('server_id', $boxB)->first());
        $answer = app(HostedDomainsController::class)->list($request, app(DomainHosting::class))->getData(true);
        $this->assertSame([['domain' => 'rivers.example', 'delegation' => $domain['delegation']]], $answer['domains']);
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($answer));
        $this->assertSame([], app(DomainHosting::class)->hostedFor($boxC), 'A box with no grant is told nothing.');
        $this->assertStringContainsString("Route::post('/hosted-domains'", (string) file_get_contents(base_path('routes/federation.php')));

        // The hosting side. A holding box (boxb here) names a domain that it granted to this box.
        $listed = new \ArrayObject(['hosted.example']);
        $this->app->instance(MultiplexClient::class, new class($listed, $boxB) extends MultiplexClient
        {
            public function __construct(private readonly \ArrayObject $listed, private readonly string $holder) {}

            public function reach(string $serverId, string $method, string $path, array $payload = []): Response
            {
                $domains = $serverId === $this->holder && $path === '/api/federation/hosted-domains'
                    ? array_map(fn ($d) => ['domain' => $d, 'delegation' => null], $this->listed->getArrayCopy()) : [];

                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['domains' => $domains])));
            }
        });
        $hosting = app(DomainHosting::class);

        // The CNAME record of that domain is not published yet: this box gets no certificate.
        $first = $hosting->pullHosted();
        $this->assertSame([2, 2, 1, 0, 1], [$first['asked'], $first['answered'], $first['listed'], $first['issued'], $first['waiting']]);
        $this->assertFileDoesNotExist($this->dir.'/tls/domains/hosted.example.crt');

        // The record is published. This box makes its own key and gets its own certificate.
        $record = app(AcmeDelegation::class)->record('hosted.example');
        $this->cnames[$record['host']] = $record['value'];
        $this->assertSame(1, $hosting->pullHosted()['issued']);
        $key = (string) file_get_contents($this->dir.'/tls/domains/hosted.example.key');
        $this->assertTrue(openssl_x509_check_private_key((string) file_get_contents($this->dir.'/tls/domains/hosted.example.crt'), $key));
        $this->assertSame($boxB, json_decode((string) file_get_contents($this->dir.'/tls/domains/hosted.example.json'), true)['holder']);
        $this->assertStringContainsString('server_name hosted.example;', (string) file_get_contents($this->dir.'/tls/conf/sites.conf'));
        // A second run keeps the certificate: sixty days and more are left.
        $this->assertSame(0, $hosting->pullHosted()['issued']);
        $this->assertSame($key, (string) file_get_contents($this->dir.'/tls/domains/hosted.example.key'));
        // The files of a hosted domain stay when the held domains are put in step.
        $hosting->syncServed();
        $this->assertFileExists($this->dir.'/tls/domains/hosted.example.crt');

        // A name inside the mesh tree is never taken from another box.
        $listed->append('evil.worldofstatecraft.org');
        $this->assertSame(1, $hosting->pullHosted()['listed']);

        // The holding box ends the grant, or the record of the domain is removed there: it no longer names the domain.
        $listed->exchangeArray([]);
        $this->assertSame(1, $hosting->pullHosted()['removed']);
        $this->assertFileDoesNotExist($this->dir.'/tls/domains/hosted.example.crt');
        $this->assertFileDoesNotExist($this->dir.'/tls/domains/hosted.example.key');
        $this->assertStringNotContainsString('hosted.example', (string) file_get_contents($this->dir.'/tls/conf/sites.conf'));
    }

    public function test_the_test_service_of_a_box_signs_for_a_test_client_and_follows_the_same_record_rule(): void
    {
        config(['cga.own_domains.acme.provider' => 'local_test']);
        $issuer = app(CertificateIssuer::class);
        $this->assertInstanceOf(LocalTestIssuer::class, $issuer);
        $this->assertSame(CertificateIssuer::NEEDS_ACME, $issuer->request('rivers.example')['state'], 'The record is not published.');
        $record = app(AcmeDelegation::class)->record('rivers.example');
        $this->cnames[$record['host']] = $record['value'];
        $answer = $issuer->request('rivers.example');
        $this->assertSame(CertificateIssuer::ISSUED, $answer['state']);
        // A test client that trusts the authority file of the box accepts the certificate for the name.
        $this->assertTrue(openssl_x509_checkpurpose($answer['certificate'], X509_PURPOSE_SSL_SERVER, [$issuer->authorityPath()]));
        $this->assertSame(1, openssl_x509_verify($answer['certificate'], (string) file_get_contents($issuer->authorityPath())));
        // With no challenge zone on the box the test service signs with no record.
        config(['cga.own_domains.acme.delegate_zone' => '']);
        $this->assertSame(CertificateIssuer::ISSUED, $issuer->request('lakes.example')['state']);
        // The default of a box makes no outside call and no certificate.
        config(['cga.own_domains.acme.provider' => 'none']);
        $this->assertSame(CertificateIssuer::NEEDS_ACME, app(CertificateIssuer::class)->request('rivers.example')['state']);
    }

    public function test_a_certificate_program_that_writes_much_text_ends_and_its_exit_code_is_kept(): void
    {
        $process = new \App\Services\Credentials\Domains\SystemAcmeProcess;
        // More text on the error stream than a pipe holds, and the environment of the one run reaches the program.
        $code = $process->run(['timeout', '20', 'sh', '-c', 'head -c 400000 /dev/zero >&2; head -c 400000 /dev/zero; [ "$MARK" = given ] && exit 3; exit 4'], ['MARK' => 'given'], $this->dir);
        $this->assertSame(3, $code);
        $this->assertNotSame(0, $process->run([$this->dir.'/no-such-program'], [], $this->dir));
    }
}
