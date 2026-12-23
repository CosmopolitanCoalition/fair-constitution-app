<?php

namespace Tests\Feature;

use App\Models\FederationPeer;
use App\Services\Federation\BrokerCredentialService;
use App\Services\Federation\CertClientService;
use App\Services\Federation\CertGrantLedger;
use App\Services\Federation\CertGrantService;
use App\Services\Federation\CertGrantStore;
use App\Services\Federation\InMeshBrokerService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\MeshCertRequests;
use App\Services\Federation\MultiplexClient;
use App\Services\Node\TlsSites;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MeshCertBroker\BrokerError;
use Tests\TestCase;

/**
 * W-0824 - each box holds a key limited to its own name, renews its own certificate, and serves
 * it on port 443.
 *
 * The key limited to one name is the signed grant: a box presents it to the broker box, and the
 * broker box alone holds the DNS provider token. Renewal makes a new key on the box and asks
 * again before the end date. The list for the TLS service names each valid certificate, and its
 * stamp changes when a certificate is renewed.
 *
 * Runs on the sqlite fixture connection. The broker signs with its offline test provider. No
 * outside request is made. The DNS provider token of the test is a placeholder text.
 */
class BoxCertificateRenewalTest extends TestCase
{
    private const DOMAIN = 'mesh.example';

    private const TOKEN_PLACEHOLDER = 'placeholder-dns-value-of-the-broker-box';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['instance_settings', 'federation_peers', 'broker_authorizations', 'instance_capabilities'] as $table) {
            Schema::dropIfExists($table);
        }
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

        $this->dir = sys_get_temp_dir().'/box-cert-test-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir);
        config([
            'cga.broker.tls_path' => $this->dir.'/tls',
            'cga.broker.credentials_path' => $this->dir.'/credentials.json',
            'cga.broker.received_grants_path' => $this->dir.'/received-grants.json',
            'cga.broker.issued_grants_path' => $this->dir.'/issued-grants.json',
            'cga.broker.domains' => [self::DOMAIN => ['cloudflare_zone_id' => 'zone-test']],
            'cga.broker.acme.provider' => 'stub',
            'cga.broker.store_dsn' => 'sqlite::memory:',
        ]);
        // The broker box holds the DNS provider token. No other part of the test may show it.
        // (The file is written in the shape BrokerCredentialService keeps. Its own write also adds an audit entry, which needs PostgreSQL.)
        file_put_contents($this->dir.'/credentials.json', json_encode(['domains' => [self::DOMAIN => [
            'zone_id' => 'zone-test', 'token_encrypted' => \Illuminate\Support\Facades\Crypt::encryptString(self::TOKEN_PLACEHOLDER), 'source' => 'local', 'from_server_id' => null, 'updated_at' => time(),
        ]]]));
        $this->assertSame(self::TOKEN_PLACEHOLDER, app(BrokerCredentialService::class)->tokenFor(self::DOMAIN));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** This box becomes an authority for the domain, so it can sign a grant for one name. */
    private function asAuthority(): InstanceIdentityService
    {
        $identity = app(InstanceIdentityService::class);
        $identity->ensureIdentity();
        config(['cga.broker.domains' => [self::DOMAIN => ['cloudflare_zone_id' => 'zone-test', 'authority_keys' => [$identity->publicKey()]]]]);

        return $identity;
    }

    private function everyFileText(): string
    {
        $text = '';
        foreach (File::allFiles($this->dir, true) as $file) {
            if ($file->getFilename() !== 'credentials.json') {
                $text .= $file->getContents();
            }
        }

        return $text;
    }

    /** A certificate for the name that ends in $days days, with the record of how it was asked for. */
    private function installShortCertificate(string $label, int $days): string
    {
        $fqdn = $label.'.'.self::DOMAIN;
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => $fqdn], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        app(CertClientService::class)->install($fqdn, $keyPem, $certPem);
        file_put_contents($this->dir.'/tls/'.$fqdn.'.json', json_encode(['domain' => self::DOMAIN, 'subdomain' => $label, 'local' => true]));

        return $fqdn;
    }

    public function test_a_box_gets_a_certificate_for_its_own_name_only_and_never_sees_the_dns_token(): void
    {
        $identity = $this->asAuthority();

        $result = app(MeshCertRequests::class)->request(self::DOMAIN, 'voyager', ['local' => true]);
        $this->assertTrue($result['ok'], $result['message']);
        $fqdn = 'voyager.'.self::DOMAIN;
        $this->assertFileExists($this->dir.'/tls/'.$fqdn.'.crt');
        $this->assertFileExists($this->dir.'/tls/'.$fqdn.'.key');
        $info = openssl_x509_parse((string) file_get_contents($this->dir.'/tls/'.$fqdn.'.crt'));
        $this->assertSame($fqdn, $info['subject']['CN']);
        $this->assertSame(['domain' => self::DOMAIN, 'subdomain' => 'voyager', 'local' => true, 'broker' => null, 'target' => null],
            app(MeshCertRequests::class)->how($fqdn));

        // The token of the broker box is in its own sealed file only. No answer and no other file holds it.
        $this->assertStringNotContainsString(self::TOKEN_PLACEHOLDER, json_encode($result).$this->everyFileText());
        $this->assertStringNotContainsString(self::TOKEN_PLACEHOLDER, (string) file_get_contents($this->dir.'/credentials.json'), 'The token is sealed at rest.');

        // The grant is the key of the box, and it is limited to one name: a request for another name with the same grant is refused.
        $minted = app(CertGrantService::class)->mint(self::DOMAIN, 'voyager', $identity->serverId(), $identity->publicKey());
        $other = app(CertClientService::class)->generateKeyAndCsr('defiant.'.self::DOMAIN);
        $body = app(CertClientService::class)->buildRequest($minted['grant'], $minted['grant_signature'], $other['csr']);
        $this->assertThrows(fn () => app(InMeshBrokerService::class)->issue($body), BrokerError::class);

        // A grant that another box signed for itself is refused: a box cannot authorize itself.
        $kp = sodium_crypto_sign_keypair();
        $strangerPub = sodium_bin2base64(sodium_crypto_sign_publickey($kp), SODIUM_BASE64_VARIANT_ORIGINAL);
        $grant = ['v' => 1, 'type' => 'cert_grant', 'domain' => self::DOMAIN, 'subdomain' => 'voyager', 'peer_pubkey' => $identity->publicKey(),
            'peer_server_id' => $identity->serverId(), 'authority_pubkey' => $strangerPub, 'authority_server_id' => (string) Str::uuid(),
            'issued_at' => time(), 'expires_at' => time() + 3600];
        $sig = sodium_bin2base64(sodium_crypto_sign_detached(\App\Services\AuditService::canonicalJson($grant), sodium_crypto_sign_secretkey($kp)), SODIUM_BASE64_VARIANT_ORIGINAL);
        $mine = app(CertClientService::class)->generateKeyAndCsr($fqdn);
        $this->assertThrows(fn () => app(InMeshBrokerService::class)->issue(app(CertClientService::class)->buildRequest($grant, $sig, $mine['csr'])), BrokerError::class);
    }

    public function test_the_box_renews_its_own_certificate_before_the_end_date_with_a_new_key(): void
    {
        $this->asAuthority();
        $fqdn = $this->installShortCertificate('vinculum', 10);
        $far = $this->installShortCertificate('discovery', 80);
        $oldCert = (string) file_get_contents($this->dir.'/tls/'.$fqdn.'.crt');
        $oldKey = (string) file_get_contents($this->dir.'/tls/'.$fqdn.'.key');
        $farCert = (string) file_get_contents($this->dir.'/tls/'.$far.'.crt');
        // A certificate that a person put in the folder by hand has no record beside it. It is left alone.
        copy($this->dir.'/tls/'.$fqdn.'.crt', $this->dir.'/tls/manual.'.self::DOMAIN.'.crt');
        copy($this->dir.'/tls/'.$fqdn.'.key', $this->dir.'/tls/manual.'.self::DOMAIN.'.key');
        $before = app(TlsSites::class)->write();
        $stamp = (string) file_get_contents($this->dir.'/tls/conf/stamp');

        $this->artisan('mesh:renew-certs')->expectsOutputToContain('Read 2. Due: 1. Renewed: 1. Failed: 0.')->assertSuccessful();

        $newCert = (string) file_get_contents($this->dir.'/tls/'.$fqdn.'.crt');
        $this->assertNotSame($oldCert, $newCert, 'A new certificate is installed.');
        $this->assertNotSame($oldKey, (string) file_get_contents($this->dir.'/tls/'.$fqdn.'.key'), 'The key is made new on the box.');
        $this->assertSame($farCert, (string) file_get_contents($this->dir.'/tls/'.$far.'.crt'), 'A certificate with 80 days left is not asked for again.');
        $this->assertGreaterThan(time() + 60 * 86400, openssl_x509_parse($newCert)['validTo_time_t']);
        $this->assertTrue(openssl_x509_check_private_key($newCert, (string) file_get_contents($this->dir.'/tls/'.$fqdn.'.key')));
        // The TLS service reads the stamp. It changed, so the renewed certificate is loaded with no restart.
        $this->assertNotSame($stamp, (string) file_get_contents($this->dir.'/tls/conf/stamp'));
        $this->assertCount(count($before['sites']), app(TlsSites::class)->served());

        // A second run finds nothing due.
        $this->artisan('mesh:renew-certs')->expectsOutputToContain('Due: 0. Renewed: 0. Failed: 0.')->assertSuccessful();
        // The scheduler runs the renewal, the grant refresh and the list for port 443.
        $console = (string) file_get_contents(base_path('routes/console.php'));
        foreach (["Schedule::command('mesh:renew-certs')->dailyAt(", "Schedule::command('mesh:cert-grant refresh')->dailyAt(", "Schedule::command('node:tls-sites')->everyTenMinutes()"] as $line) {
            $this->assertStringContainsString($line, $console);
        }
    }

    public function test_a_box_that_is_no_authority_needs_a_grant_that_has_not_ended(): void
    {
        $identity = app(InstanceIdentityService::class);
        $identity->ensureIdentity();
        // An authority delivered a grant that has ended since. This box is no authority itself.
        $grant = ['v' => 1, 'type' => 'cert_grant', 'domain' => self::DOMAIN, 'subdomain' => 'discovery', 'peer_pubkey' => $identity->publicKey(),
            'peer_server_id' => $identity->serverId(), 'authority_pubkey' => 'key-of-the-authority', 'authority_server_id' => (string) Str::uuid(),
            'issued_at' => time() - 91 * 86400, 'expires_at' => time() - 86400];
        app(CertGrantStore::class)->put($grant, 'signature', (string) $grant['authority_server_id']);
        $fqdn = $this->installShortCertificate('discovery', 5);
        $old = (string) file_get_contents($this->dir.'/tls/'.$fqdn.'.crt');

        $result = app(MeshCertRequests::class)->renewDue();
        $this->assertSame([1, 1, 0, 1], [$result['read'], $result['due'], $result['renewed'], $result['failed']]);
        $this->assertStringContainsString('The authority box must send a new one', $result['lines'][0]);
        $this->assertSame($old, (string) file_get_contents($this->dir.'/tls/'.$fqdn.'.crt'), 'The old certificate stays in use.');
    }

    public function test_the_authority_box_sends_a_new_grant_before_the_old_one_ends_until_the_name_is_ended(): void
    {
        $this->asAuthority();
        $peerId = (string) Str::uuid();
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $peerId, 'name' => 'Discovery', 'url' => 'https://discovery.example.test',
            'public_key' => 'public-key-of-discovery', 'status' => FederationPeer::STATUS_TRUST_ESTABLISHED, 'created_at' => now(), 'updated_at' => now()]);
        $sent = new \ArrayObject;
        $this->app->instance(MultiplexClient::class, new class($sent) extends MultiplexClient
        {
            public function __construct(private readonly \ArrayObject $sent) {}

            public function reach(string $serverId, string $method, string $path, array $payload = []): Response
            {
                $this->sent[] = [$serverId, $path, $payload];

                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], '{"ok":true}'));
            }
        });

        $this->artisan('mesh:cert-grant', ['domain' => self::DOMAIN, 'subdomain' => 'discovery', 'peer' => $peerId])->assertSuccessful();
        $this->assertCount(1, $sent);
        $this->assertSame([$peerId, '/api/federation/cert-grant'], [$sent[0][0], $sent[0][1]]);
        $this->assertSame(['discovery.'.self::DOMAIN], array_keys(app(CertGrantLedger::class)->all()));
        $first = $sent[0][2]['grant']['expires_at'];

        // Ten days on, the grant has 80 days left: nothing is sent.
        $this->travel(10)->days();
        $this->artisan('mesh:cert-grant', ['domain' => 'refresh'])->expectsOutputToContain('Read 1. Due: 0. Sent: 0. Failed: 0.')->assertSuccessful();
        // Fifty days on, it ends within 45 days: a new grant for the same name and box is signed and delivered.
        $this->travel(40)->days();
        $this->artisan('mesh:cert-grant', ['domain' => 'refresh'])->expectsOutputToContain('Read 1. Due: 1. Sent: 1. Failed: 0.')->assertSuccessful();
        $this->assertCount(2, $sent);
        $this->assertSame(['discovery', 'public-key-of-discovery'], [$sent[1][2]['grant']['subdomain'], $sent[1][2]['grant']['peer_pubkey']]);
        $this->assertGreaterThan($first, $sent[1][2]['grant']['expires_at']);
        $this->assertStringNotContainsString(self::TOKEN_PLACEHOLDER, json_encode($sent->getArrayCopy()), 'A grant holds names, public keys and dates only.');

        // The operator ends the name. No new grant is sent, and the last one ends by its date.
        $this->artisan('mesh:cert-grant', ['domain' => 'end', 'subdomain' => 'discovery.'.self::DOMAIN])->assertSuccessful();
        $this->travel(60)->days();
        $this->artisan('mesh:cert-grant', ['domain' => 'refresh'])->expectsOutputToContain('Read 0. Due: 0.')->assertSuccessful();
        $this->assertCount(2, $sent);
    }

    /**
     * Wave Q: the same three acts in the guide Certificates of this box (resources/flows/box-certificates.json),
     * which a person also does by voice. Before, each was a console command only.
     */
    public function test_the_owner_gives_a_box_a_name_gets_the_certificate_of_this_box_and_renews_in_the_guide(): void
    {
        $this->asAuthority();
        $peerId = (string) Str::uuid();
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $peerId, 'name' => 'Discovery', 'url' => 'https://discovery.example.test',
            'public_key' => 'public-key-of-discovery', 'status' => FederationPeer::STATUS_TRUST_ESTABLISHED, 'metadata' => json_encode(['reach' => ['name' => 'Discovery']]),
            'created_at' => now(), 'updated_at' => now()]);
        $sent = new \ArrayObject;
        $this->app->instance(MultiplexClient::class, new class($sent) extends MultiplexClient
        {
            public function __construct(private readonly \ArrayObject $sent) {}

            public function reach(string $serverId, string $method, string $path, array $payload = []): Response
            {
                $this->sent[] = [$serverId, $path, $payload];

                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], '{"ok":true}'));
            }
        });
        $person = fn (bool $owner) => \App\Services\Flows\FlowHolder::person((new \App\Models\User)->forceFill(['id' => (string) Str::uuid(), 'name' => 'Ann', 'is_operator' => $owner]));
        $guide = app(\App\Services\Flows\Box\CertificateGuide::class);
        $name = ['domain' => self::DOMAIN, 'label' => 'discovery'];

        // A person who is not the owner of the box reads the state and changes nothing.
        $this->assertFalse($guide->run('cert.state', $person(false), [])['may_act']);
        foreach (['cert.grant' => $name + ['box' => $peerId], 'cert.request' => $name, 'cert.renew' => [], 'cert.service' => ['authority' => 'off']] as $service => $payload) {
            $this->assertSame('refused', $guide->run($service, $person(false), $payload)['status'], $service);
        }
        $this->assertCount(0, $sent);

        // The owner: the trusted box is offered, and it gets the signed right to one name. The right holds names, public keys and dates only.
        $owner = $person(true);
        $this->assertSame([$peerId], array_column($guide->run('cert.boxes', $owner, [])['items'], 'id'));
        $this->assertSame('refused', $guide->run('cert.grant', $owner, ['domain' => self::DOMAIN, 'label' => 'not a label', 'box' => $peerId])['status']);
        $this->assertSame('accepted', $guide->run('cert.grant', $owner, $name + ['box' => $peerId])['status']);
        $this->assertSame([$peerId, '/api/federation/cert-grant', 'discovery'], [$sent[0][0], $sent[0][1], $sent[0][2]['grant']['subdomain']]);
        $this->assertSame(['discovery.'.self::DOMAIN], array_keys(app(CertGrantLedger::class)->all()));
        $this->assertStringNotContainsString(self::TOKEN_PLACEHOLDER, json_encode($sent->getArrayCopy()));

        // The certificate of this box's own name: the key is made here, and the certificate is in place with the record for renewal.
        $said = $guide->run('cert.request', $owner, ['domain' => self::DOMAIN, 'label' => 'voyager', 'target' => 'not an address']);
        $this->assertSame('refused', $said['status']);
        // With no certificate service the box refuses before a DNS record is written. It does not call the offline sample certificate a real one.
        $said = $guide->run('cert.request', $owner, ['domain' => self::DOMAIN, 'label' => 'voyager', 'target' => '']);
        $this->assertSame('refused', $said['status']);
        $this->assertStringContainsString('no certificate service', $said['reason']);
        $this->assertFileDoesNotExist($this->dir.'/tls/voyager.'.self::DOMAIN.'.crt');
        config(['cga.own_domains.acme.provider' => 'lego']);
        $said = $guide->run('cert.request', $owner, ['domain' => self::DOMAIN, 'label' => 'voyager', 'target' => '']);
        $this->assertSame('accepted', $said['status'], json_encode($said));
        $fqdn = 'voyager.'.self::DOMAIN;
        $this->assertFileExists($this->dir.'/tls/'.$fqdn.'.crt');
        $this->assertTrue(app(MeshCertRequests::class)->how($fqdn)['local'], 'this box holds the DNS key of the domain, so it writes the record itself');
        $state = $guide->run('cert.state', $owner, []);
        $this->assertSame(['bc_names', $fqdn], [collect($state['lines'])->firstWhere('key', 'bc_names')['key'], collect($state['lines'])->firstWhere('key', 'bc_names')['args']['names']]);

        // Renewal: nothing ends soon now. A certificate with ten days left is renewed with a new key.
        $this->assertSame('accepted', $guide->run('cert.renew', $owner, [])['status']);
        $short = $this->installShortCertificate('vinculum', 10);
        $old = (string) file_get_contents($this->dir.'/tls/'.$short.'.key');
        $this->assertSame('accepted', $guide->run('cert.renew', $owner, [])['status']);
        $this->assertNotSame($old, (string) file_get_contents($this->dir.'/tls/'.$short.'.key'));
        $this->assertStringNotContainsString(self::TOKEN_PLACEHOLDER, json_encode($said).$this->everyFileText());
    }

    public function test_port_443_serves_each_valid_certificate_and_no_other(): void
    {
        $this->asAuthority();
        $sites = app(TlsSites::class);
        // An empty folder: the list holds no server, so the TLS service starts and serves no port.
        $empty = $sites->write();
        $this->assertSame([], $empty['sites']);
        $this->assertStringNotContainsString('listen', (string) file_get_contents($empty['path']));

        $good = $this->installShortCertificate('voyager', 60);
        $wrongKey = $this->installShortCertificate('mixed', 60);
        copy($this->dir.'/tls/'.$good.'.key', $this->dir.'/tls/'.$wrongKey.'.key');
        // One certificate for every name under a domain, in the file name used on the demo box.
        $wild = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => '*.'.self::DOMAIN], $wild, ['digest_alg' => 'sha256']), null, $wild, 60, ['digest_alg' => 'sha256']), $wildPem);
        openssl_pkey_export($wild, $wildKey);
        file_put_contents($this->dir.'/tls/wildcard.'.self::DOMAIN.'.crt', $wildPem);
        file_put_contents($this->dir.'/tls/wildcard.'.self::DOMAIN.'.key', $wildKey);
        // A file whose name is not a host name is never put in the list.
        file_put_contents($this->dir.'/tls/bad name;.crt', $wildPem);

        $written = $sites->write();
        $conf = (string) file_get_contents($written['path']);
        $names = array_column($written['sites'], 'pattern');
        $this->assertContains($good, $names);
        $this->assertContains('*.'.self::DOMAIN, $names);
        $this->assertNotContains($wrongKey, $names, 'A key that does not match is not served.');
        $this->assertStringContainsString('server_name '.$good.';', $conf);
        $this->assertStringContainsString('server_name *.'.self::DOMAIN.' '.self::DOMAIN.';', $conf);
        $this->assertStringContainsString('ssl_certificate_key /certs/'.$good.'.key;', $conf);
        $this->assertSame(1, substr_count($conf, 'default_server'));
        $this->assertStringNotContainsString('bad name', $conf);
        $this->assertStringNotContainsString('PRIVATE KEY', $conf, 'The list names files. It holds no key.');
        $this->assertSame($good, $sites->covering($good)['pattern'], 'An exact name wins over the wildcard.');
        $this->assertSame('*.'.self::DOMAIN, $sites->covering('anything.'.self::DOMAIN)['pattern']);
        $this->assertNull($sites->covering('other.example'));

        // After the end date the certificate is no longer served.
        $this->travel(61)->days();
        $this->assertSame('The certificate has ended.', array_column($sites->pairs(), 'reason', 'pattern')[$good]);
        $this->assertSame([], $sites->write()['sites']);
        $this->travelBack();

        // The TLS service needs the web server only, loads a changed list by itself, and reads the generated list.
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        $service = substr($compose, strpos($compose, '  tlsproxy:'), 1400);
        $this->assertStringNotContainsString('- livekit', $service);
        $this->assertStringContainsString('tls-proxy-run.sh', $service);
        $this->assertStringContainsString('include /certs/conf/sites.conf*;', (string) file_get_contents(base_path('docker/nginx/tls-proxy.conf')));
        $this->assertStringContainsString('nginx -s reload', (string) file_get_contents(base_path('docker/nginx/tls-proxy-run.sh')));
    }
}
