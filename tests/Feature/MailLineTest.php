<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Network\BoxNameTools;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Integrations\MailLine;
use App\Services\Node\LocalNames;
use App\Services\Node\RelayPlan;
use App\Services\Node\ZoneData;
use App\Services\NodeMail\Dns\MailDnsLookup;
use App\Services\NodeMail\MailPath;
use App\Services\NodeMail\MailPortTest;
use App\Services\NodeMail\MailPublish;
use App\Services\NodeMail\MailRecords;
use App\Services\NodeMail\MailWay;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailKeys;
use App\Services\NodeMail\NodeMailSettings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0501, W-0673, W-0824 - the port 25 test, the path of the mail through a linked box or a relay service,
 * and the names at home. The other box signs its requests with a real key. The public DNS, the name lookup
 * and the lines to mail servers are scripted. Runs on the sqlite fixture connection.
 */
class MailLineTest extends TestCase
{
    private const ORIGIN = 'elm.earth.mesh.example.test';

    /** @var array<string, list<string>> the TXT records of the public DNS */
    private array $txt = [];

    /** @var array<string, string> which host answers on port 25, and with which greeting */
    private array $servers = [];

    /** @var list<array{0: string, 1: array}> what this box sent to the other box */
    private array $sent = [];

    /** @var \Closure|null the answer of the other box */
    private ?\Closure $answer = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users', 'instance_settings', 'federation_peers', 'node_relays', 'node_zone', 'join_link_events', 'peer_links', 'join_requests', 'node_mail_paths'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->timestampTz('email_verified_at')->nullable();
            $t->string('password');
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
            $t->text('node_scopes')->nullable();
            $t->string('tree_name', 255)->nullable();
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types',
            '2026_12_12_180000_passkeys_and_reset_links', '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households', '2026_12_17_140000_create_node_public_access',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_150000_create_addresses_and_credential_assets', '2026_12_18_170000_create_node_zone_and_relays',
            '2026_12_19_110000_create_outside_channels_and_threads', '2027_01_06_110000_create_node_mail_tables', '2027_02_02_100000_create_node_mail_paths'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'tree_name' => 'elm.earth', 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        app(InstanceIdentityService::class)->ensureIdentity();
        $dir = 'app/mail-line-test-'.bin2hex(random_bytes(4));
        config(['cga.reach.mesh_roots' => ['mesh.example.test'], 'cga.relay.network' => '10.88.0.0/24', 'nodemail.dir' => $dir, 'nodemail.port_test_hosts' => ['mx.one.example', 'mx.two.example'],
            'cga.broker.credentials_path' => storage_path($dir.'/none.json'), 'cga.broker.received_grants_path' => storage_path($dir.'/none2.json')]);
        Cache::flush();
        $this->app->instance(MailDnsLookup::class, new class(fn (string $h) => $this->txt[$h] ?? []) implements MailDnsLookup
        {
            public function __construct(private \Closure $find) {}

            public function records(string $host, string $type): ?array
            {
                return $type === 'TXT' ? ($this->find)($host) : [];
            }
        });
        $this->app->instance('nodemail.resolve', fn (string $h) => ['cedar.example.net' => ['8.8.4.4'], 'inside.example.net' => ['192.168.1.5']][$h] ?? []);
        $dial = fn (string $host, int $port): ?MailLine => $port === 25 && isset($this->servers[$host]) ? $this->mailServer($this->servers[$host]) : null;
        $this->app->bind(MailPortTest::class, fn ($app) => new MailPortTest($app->make(FederationClient::class), $app->make(NodeMailDomains::class), $app->make(NodeMailSettings::class), $dial));
        Http::fake(function (Request $r) {
            $this->sent[] = [(string) parse_url($r->url(), PHP_URL_PATH), (array) json_decode($r->body(), true)];

            return $this->answer === null ? Http::response([], 404) : ($this->answer)($r);
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path((string) config('nodemail.dir')));
        parent::tearDown();
    }

    private function mailServer(string $greeting): MailLine
    {
        return new class($greeting) implements MailLine
        {
            public function __construct(private string $greeting) {}

            public function send(string $line): void {}

            public function read(): ?string
            {
                return $this->greeting;
            }

            public function startTls(): bool
            {
                return false;
            }

            public function close(): void {}
        };
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function cedar(string $url = 'https://cedar.example.net'): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => 'Cedar', 'url' => $url,
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'metadata' => json_encode(['reach' => ['name' => 'cedar.elm.earth', 'addresses' => [['transport' => 'lan', 'url' => 'http://192.168.1.20:8080']]]]), 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    private function signed(array $node, string $path, array $body, string $ip = '127.0.0.1'): TestResponse
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: ['HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => $ip], content: $raw);
    }

    private function mailOn(User $op): void
    {
        app(NodeMailSettings::class)->save((string) $op->id, ['enabled' => true]);
        app(ZoneData::class)->save((string) $op->id, ['ipv4' => '8.8.8.8', 'lan_ipv4' => '192.168.1.10', 'services' => ['mail']]);
    }

    /** A mail domain of the other box: its signing key in the public DNS, and the proof for that box. */
    private function proof(string $domain, string $serverId): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $public = (string) preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        $this->txt['s1._domainkey.'.$domain] = ['v=DKIM1; k=rsa; p='.$public];
        openssl_sign("cga-mail-domain-v1\n".$domain."\n".strtolower($serverId), $signature, $key, OPENSSL_ALGO_SHA256);

        return ['domain' => $domain, 'selector' => 's1', 'proof' => base64_encode($signature)];
    }

    private function certPrint(): string
    {
        return strtoupper(implode(':', str_split(bin2hex(random_bytes(32)), 2)));
    }

    public function test_the_port_test_says_each_result_in_plain_words(): void
    {
        $op = $this->person('op@example.test', true);
        $this->mailOn($op);
        $run = fn () => app(MailPortTest::class)->run((string) $op->id);

        $r = $run();
        $this->assertSame(['closed', 'off', 'path'], [$r['out'], $r['in'], MailPortTest::advice($r)], 'no mail server answers, and this one does not run');
        $this->servers = ['mx.two.example' => '220 mx.two.example ESMTP', 'mail' => '220 mail.'.self::ORIGIN.' ESMTP'];
        $r = $run();
        $this->assertSame(['open', 'nobody', 'unknown'], [$r['out'], $r['in'], MailPortTest::advice($r)]);

        $this->cedar();
        $states = [
            [['state' => 'done', 'seen' => '8.8.8.8', 'greeting' => 'mail.'.self::ORIGIN], 'open', 'direct'],
            [['state' => 'done', 'seen' => '8.8.8.8', 'greeting' => null], 'closed', 'path'],
            [['state' => 'done', 'seen' => '8.8.8.8', 'greeting' => 'mx.provider.example'], 'other', 'path'],
            [['state' => 'private', 'seen' => '192.168.1.10'], 'private', 'unknown'],
            [null, 'silent', 'unknown'],
        ];
        $said = [];
        foreach ($states as [$body, $in, $advice]) {
            $this->answer = fn () => $body === null ? Http::response([], 500) : Http::response($body);
            $r = $run();
            $this->assertSame([$in, $advice], [$r['in'], MailPortTest::advice($r)]);
            $words = MailPortTest::words($r);
            $this->assertCount(3, $words);
            $said[] = $words[1];
        }
        $this->assertCount(5, array_unique($said));
        $this->assertStringContainsString('8.8.8.8', $said[1], 'the closed address is named');
        $this->assertSame('silent', app(MailPortTest::class)->last()['in']);
    }

    public function test_a_linked_box_tries_only_the_address_the_request_came_from(): void
    {
        $cedar = $this->cedar();
        $this->servers = ['8.8.4.4' => '220 mail.cedar.example ESMTP', '192.168.1.5' => '220 inside.example ESMTP'];
        $path = '/api/federation/mail-probe';
        $this->signed($cedar, $path, ['address' => '192.168.1.5'], '8.8.4.4')->assertOk()->assertExactJson(['state' => 'done', 'seen' => '8.8.4.4', 'greeting' => 'mail.cedar.example']);
        $this->signed($cedar, $path, [], '1.1.1.1')->assertOk()->assertJsonPath('greeting', null);
        // An address inside a home is never dialled for another box.
        $this->signed($cedar, $path, [], '192.168.1.5')->assertOk()->assertExactJson(['state' => 'private', 'seen' => '192.168.1.5']);
        // With no signature nothing is tried.
        $this->postJson($path, [])->assertStatus(401);
    }

    public function test_this_box_carries_the_mail_of_a_linked_box_only_for_names_that_box_proves(): void
    {
        $op = $this->person('op@example.test', true);
        $cedar = $this->cedar();
        $birch = $this->cedar('https://birch.example.net');
        $path = MailPath::WIRE_PATH;
        $print = $this->certPrint();
        $ask = fn (array $domains, array $more = []) => $more + ['type' => 'ask', 'way' => 'tls', 'fingerprint' => $print, 'port' => 2465, 'host' => 'cedar.example.net', 'domains' => $domains, 'names' => []];
        $good = $this->proof('cedar.example', $cedar['server_id']);

        $paths = app(MailPath::class);
        $this->assertNotNull($paths->offer((string) $op->id, $cedar['server_id']), 'the mail server must be on first');
        $this->mailOn($op);
        $this->signed($cedar, $path, $ask([$good]))->assertStatus(409)->assertJsonPath('state', 'not_offered');
        $this->assertNull($paths->offer((string) $op->id, $cedar['server_id']));

        // A name with no proof, a proof made for another box, a name of this box, and an address inside a home: none passes.
        $this->signed($cedar, $path, $ask([['proof' => base64_encode('x')] + $good]))->assertStatus(409)->assertJsonPath('state', 'not_proven');
        $this->signed($cedar, $path, $ask([$this->proof('birch.example', $birch['server_id'])]))->assertStatus(409);
        $this->signed($cedar, $path, $ask([$this->proof(self::ORIGIN, $cedar['server_id'])]))->assertStatus(409);
        $this->signed($cedar, $path, $ask([$good], ['host' => 'inside.example.net']))->assertStatus(422)->assertJsonPath('state', 'bad_address');
        $this->signed($birch, $path, $ask([$this->proof('birch.example', $birch['server_id'])]))->assertStatus(409)->assertJsonPath('state', 'not_offered');
        $this->assertSame([], array_filter($paths->files()));

        $taken = $this->signed($cedar, $path, $ask([$good], ['names' => ['home.cedar.example', 'other.example', self::ORIGIN]]))->assertOk()
            ->assertJsonPath('state', 'active')->assertJsonPath('mail_host', 'mail.'.self::ORIGIN)->assertJsonPath('port', 2465);
        $this->assertSame(['cedar.example', 'home.cedar.example'], $taken->json('domains'), 'a name under the proved one comes along, no other');

        $f = $paths->files();
        $this->assertSame("cedar.example\nhome.cedar.example\n", $f['path_domains']);
        $this->assertStringContainsString('cedar.example cga-path:[cedar.example.net]:2465', $f['path_transport']);
        $this->assertStringContainsString($print.' path_2600', $f['path_certs'], 'only this certificate opens the path');
        $this->assertSame("path_2600 cedar.example\npath_2600 home.cedar.example\n", $f['path_senders'], 'the box sends only from its own names');
        $this->assertStringContainsString("PATH_NEXT=''", $f['path.env'], 'the mail of this box does not go to the other one');
        foreach ($f as $text) {
            $this->assertStringNotContainsString('PRIVATE KEY', (string) $text);
        }

        // The key is gone from the DNS: after a day the right ends. An end from the other box ends it at once.
        $this->travel(25)->hours();
        $paths->refresh();
        $this->assertNotNull($paths->files()['path_domains'], 'the key still stands');
        $this->travel(25)->hours();
        $this->txt = [];
        $paths->refresh();
        $this->assertNull($paths->files()['path_domains']);
        $this->assertNull($paths->offer((string) $op->id, $cedar['server_id']));
        $this->signed($cedar, $path, ['type' => 'end'])->assertOk();
        $this->assertSame([], $paths->state()['paths']);
    }

    public function test_this_box_sends_and_takes_its_mail_through_the_box_that_permits_it(): void
    {
        $op = $this->person('op@example.test', true);
        $this->mailOn($op);
        $cedar = $this->cedar();
        $paths = app(MailPath::class);
        $ask = fn (string $way = 'tls') => $paths->ask((string) $op->id, $cedar['server_id'], $way, 'elm.example.net');

        $this->assertSame(MailPath::noteWords('no_key'), $ask());
        $this->assertSame([], $this->sent, 'with no signing key there is nothing to ask with');
        $this->assertNull(app(NodeMailKeys::class)->make($op, self::ORIGIN));
        $this->assertSame(MailPath::noteWords('refused'), $ask(), 'the other box answers with nothing useful');
        $this->answer = fn () => Http::response(['state' => 'not_offered'], 409);
        $this->assertSame(MailPath::noteWords('not_offered'), $ask());
        $this->assertNotNull($ask('tunnel'), 'the two boxes have no relay tunnel');

        $print = $this->certPrint();
        $this->answer = fn () => Http::response(['state' => 'active', 'host' => 'mail.cedar.example', 'mail_host' => 'mail.cedar.example', 'port' => 2465, 'fingerprint' => $print, 'domains' => [self::ORIGIN, 'not-ours.example']]);
        // The five-minute step asks again by itself.
        $paths->refresh();
        $body = end($this->sent);
        $this->assertSame(['/api/federation/mail-path', 'ask', 'tls', 'elm.example.net', self::ORIGIN], [$body[0], $body[1]['type'], $body[1]['way'], $body[1]['host'], $body[1]['domains'][0]['domain']]);
        $this->assertStringNotContainsString('PRIVATE', json_encode($this->sent));
        $row = $paths->state()['paths'][0];
        $this->assertSame(['client', 'active', [self::ORIGIN], 'mail.cedar.example', null], [$row['role'], $row['status'], $row['domains'], $row['mail_host'], $row['note']]);

        // The records and the zone name the other box now, and the mail server hands its mail to it.
        $this->assertSame('box', app(MailWay::class)->kind());
        $mx = fn () => array_column(array_filter(app(MailRecords::class)->records(self::ORIGIN), fn ($r) => $r['type'] === 'MX'), 'value');
        $this->assertSame(['10 mail.cedar.example'], $mx());
        $this->assertStringContainsString('mail.cedar.example', (string) app(ZoneData::class)->zoneFile());
        $f = $paths->files();
        $this->assertStringContainsString("PATH_NEXT='[mail.cedar.example]:2465'", $f['path.env']);
        $this->assertStringContainsString($print, $f['path_policy']);
        $this->assertNull($f['path_domains']);
        $this->assertNotNull($paths->offer((string) $op->id, $cedar['server_id']), 'a box behind a closed line carries no mail for others');

        // The end reaches the other box, also when it is silent at first.
        $this->answer = fn () => throw new \Illuminate\Http\Client\ConnectionException('down');
        $this->assertNull($paths->end((string) $row['id']));
        $this->assertSame(['own', ['10 mail.'.self::ORIGIN]], [app(MailWay::class)->kind(), $mx()]);
        $this->assertSame(1, DB::table('node_mail_paths')->where('owed', true)->count());
        $this->answer = fn () => Http::response(['state' => 'ended']);
        $paths->refresh();
        $this->assertSame(0, DB::table('node_mail_paths')->where('owed', true)->count());
    }

    public function test_the_mail_records_follow_the_way_when_a_path_starts_stops_or_ends(): void
    {
        $op = $this->person('op@example.test', true);
        $this->mailOn($op);
        $cedar = $this->cedar();
        $this->assertNull(app(NodeMailKeys::class)->make($op, self::ORIGIN));
        // Counts each time the box writes its mail records, and keeps which mail server they name then.
        $writes = new class extends MailPublish
        {
            /** @var list<string> */
            public array $kinds = [];

            public function __construct() {}

            public function all(?string $only = null): array
            {
                $this->kinds[] = app(MailWay::class)->kind();

                return ['ok' => true, 'message' => ''];
            }
        };
        $this->app->instance(MailPublish::class, $writes);
        $paths = app(MailPath::class);
        $active = fn () => Http::response(['state' => 'active', 'host' => 'mail.cedar.example', 'mail_host' => 'mail.cedar.example', 'port' => 2465, 'fingerprint' => $this->certPrint(), 'domains' => [self::ORIGIN]]);
        $ask = fn () => $paths->ask((string) $op->id, $cedar['server_id'], 'tls', 'elm.example.net');

        $this->answer = $active;
        $this->assertNull($ask());
        $this->assertSame(['box'], $writes->kinds, 'the records name the other box when the path starts');
        $paths->refresh();
        $this->assertSame(['box'], $writes->kinds, 'nothing changed, so nothing is written again');

        // The other box ends the path. The world must not send the mail there any longer.
        $this->signed($cedar, MailPath::WIRE_PATH, ['type' => 'end'])->assertOk();
        $this->assertSame(['box', 'own'], $writes->kinds, 'the records name this box again');

        // The owner ends the path on this box.
        $this->assertNull($ask());
        $this->assertNull($paths->end((string) $paths->state()['paths'][0]['id']));
        $this->assertSame(['box', 'own', 'box', 'own'], $writes->kinds);

        // The other box takes its permission back: the next ask stops the path.
        $this->assertNull($ask());
        $this->answer = fn () => Http::response(['state' => 'not_offered'], 409);
        $this->assertNotNull($ask());
        $this->assertSame(['box', 'own', 'box', 'own', 'box', 'own'], $writes->kinds);
    }

    public function test_a_name_with_a_line_break_goes_into_no_file_of_the_mail_server(): void
    {
        $this->assertNull(\App\Services\Node\PublicAccess::host("mail.cedar.example\n."));
        $this->assertNull(\App\Services\Node\PublicAccess::host("mail.cedar.example\n"."x"));
        $this->assertSame('mail.cedar.example', \App\Services\Node\PublicAccess::host(" Mail.Cedar.Example.\n"));

        $op = $this->person('op@example.test', true);
        $this->mailOn($op);
        $cedar = $this->cedar();
        $this->assertNull(app(NodeMailKeys::class)->make($op, self::ORIGIN));
        $this->answer = fn () => Http::response(['state' => 'active', 'host' => "mail.cedar.example\n.", 'mail_host' => "mail.cedar.example\n.", 'port' => 2465, 'fingerprint' => $this->certPrint(), 'domains' => [self::ORIGIN]]);
        $paths = app(MailPath::class);
        $this->assertSame(MailPath::noteWords('refused'), $paths->ask((string) $op->id, $cedar['server_id'], 'tls', 'elm.example.net'));
        $this->assertSame('own', app(MailWay::class)->kind());
        $this->assertNull($paths->files()['path.env']);
    }

    public function test_the_relay_tunnel_hands_the_mail_streams_on(): void
    {
        $op = $this->person('op@example.test', true);
        $this->mailOn($op);
        $cedar = $this->cedar();
        [$link, $wire] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('peer_links')->insert(['id' => $link, 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'incoming', 'kind' => 'community', 'target_label' => 'Elm', 'requester_name' => 'Cedar',
            'peer_server_id' => $cedar['server_id'], 'scopes' => '[]', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('node_relays')->insert(['id' => (string) Str::uuid(), 'link_id' => $link, 'wire_id' => $wire, 'role' => 'relay', 'peer_server_id' => $cedar['server_id'], 'status' => 'active', 'my_address' => '10.88.0.1', 'peer_address' => '10.88.0.2',
            'created_at' => now(), 'updated_at' => now()]);
        $paths = app(MailPath::class);
        $this->assertStringNotContainsString('2465', (string) app(RelayPlan::class)->passthroughConfig());
        $paths->offer((string) $op->id, $cedar['server_id']);
        $this->signed($cedar, MailPath::WIRE_PATH, ['type' => 'ask', 'way' => 'tunnel', 'fingerprint' => $this->certPrint(), 'port' => 2465, 'host' => '', 'domains' => [$this->proof('cedar.example', $cedar['server_id'])], 'names' => []])->assertOk();
        $this->assertSame([['name' => 'mail_in', 'bind' => '10.88.0.1:2465', 'to' => 'mail:2465'], ['name' => 'mail_2600', 'bind' => ':2600', 'to' => '10.88.0.2:2465']], $paths->tunnelStreams());
        $this->assertStringContainsString('cedar.example cga-path:[relay]:2600', $paths->files()['path_transport']);
        $config = (string) app(RelayPlan::class)->passthroughConfig();
        $this->assertStringContainsString('bind 10.88.0.1:2465', $config);
        $this->assertStringContainsString('bind :2600', $config);
    }

    public function test_the_page_gives_the_line_to_the_owner_only_and_takes_a_relay_service(): void
    {
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $this->mailOn($op);
        $this->actingAs($pat)->getJson('/settings/mail/data')->assertOk()->assertJsonPath('line', null);
        foreach ([['action' => 'test'], ['action' => 'publish', 'domain' => self::ORIGIN], ['action' => 'service', 'mx' => 'mx.x.example']] as $body) {
            $this->actingAs($pat)->postJson('/settings/mail/line', $body)->assertForbidden();
        }
        $this->actingAs($op)->getJson('/settings/mail/data')->assertOk()->assertJsonPath('line.kind', 'own')->assertJsonPath('line.test', null)->assertJsonPath('line.ports.path', 2465);
        $this->postJson('/settings/mail/line', ['action' => 'test'])->assertOk()->assertJsonPath('line.advice', 'path')->assertJsonCount(3, 'line.test.words');
        $this->postJson('/settings/mail/line', ['action' => 'ask'])->assertStatus(422);
        $this->postJson('/settings/mail/line', ['action' => 'service', 'mx' => 'not a host!'])->assertStatus(422);
        $this->postJson('/settings/mail/line', ['action' => 'service', 'mx' => 'mx1.relay.example, mx2.relay.example', 'spf' => 'include:spf.relay.example'])->assertOk()
            ->assertJsonPath('line.kind', 'service')->assertJsonPath('line.service.spf', 'spf.relay.example');
        $values = array_column(app(MailRecords::class)->records(self::ORIGIN), 'value');
        foreach (['10 mx1.relay.example', '20 mx2.relay.example', 'v=spf1 mx include:spf.relay.example -all'] as $v) {
            $this->assertContains($v, $values);
        }
        // This box keeps no DNS key, so it says how to go on and writes nothing.
        $this->postJson('/settings/mail/line', ['action' => 'publish', 'domain' => self::ORIGIN])->assertStatus(422);
        $this->postJson('/settings/mail/line', ['action' => 'publish', 'domain' => 'other.example'])->assertForbidden();
        $this->postJson('/settings/mail/line', ['action' => 'service', 'mx' => ''])->assertOk()->assertJsonPath('line.kind', 'own');
    }

    public function test_the_names_at_home_are_ready_for_a_pfsense_firewall_and_tested(): void
    {
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $this->mailOn($op);
        $cedar = $this->cedar();
        $far = $this->cedar('https://far.example.net');
        DB::table('federation_peers')->where('server_id', $far['server_id'])->update(['name' => 'Far', 'metadata' => json_encode(['reach' => ['addresses' => [['transport' => 'https', 'url' => 'https://8.8.4.4']]]])]);
        $found = [];
        $this->app->instance(LocalNames::class, $names = new class(app(\App\Services\Node\DirectPath::class), app(ZoneData::class), app(\App\Services\Node\ReachDocument::class), $found) extends LocalNames
        {
            public function __construct($a, $b, $c, public array $found)
            {
                parent::__construct($a, $b, $c);
            }

            protected function resolve(string $name): array
            {
                return $this->found[$name] ?? [];
            }
        });

        $s = $names->state();
        $this->assertSame([['elm', 'earth.mesh.example.test', '192.168.1.10'], ['mail', self::ORIGIN, '192.168.1.10'], ['cedar', 'example.net', '192.168.1.20']],
            array_map(fn ($e) => [$e['host'], $e['parent'], $e['ip']], $s['entries']));
        $this->assertSame([['label' => 'Far', 'name' => 'far.example.net']], $s['unknown'], 'an outside address is no answer for the home network');
        $this->assertStringContainsString('local-zone: "'.self::ORIGIN.'." redirect', $s['lines']);
        $this->assertStringContainsString('local-data: "cedar.example.net. 3600 IN A 192.168.1.20"', $s['lines']);

        // A person who is not the owner reads the page, with no address in it, and tests nothing.
        $seen = $this->actingAs($pat)->get('/node/local-names')->assertOk()->getContent();
        $this->assertStringNotContainsString('192.168.1.', $seen);
        $this->postJson('/node/local-names/check')->assertForbidden();
        $this->actingAs($op)->get('/node/local-names')->assertOk();

        $this->postJson('/node/local-names/check')->assertOk()->assertJsonPath('last_check.ok', false)->assertJsonPath('last_check.names.0.dns', 'none');
        $names->found = [self::ORIGIN => ['192.168.1.10'], 'mail.'.self::ORIGIN => ['8.8.8.8'], 'cedar.example.net' => ['192.168.1.20']];
        $this->answer = fn () => Http::response(['server_id' => (string) Str::uuid()]);
        $r = $this->postJson('/node/local-names/check')->assertOk()->json('last_check.names');
        $this->assertSame([['home', null], ['other', null], ['home', false]], array_map(fn ($n) => [$n['dns'], $n['box']], $r), 'another box answers at the name of Cedar');
        $names->found['mail.'.self::ORIGIN] = ['192.168.1.10'];
        $this->answer = fn () => Http::response(['server_id' => $cedar['server_id']]);
        $this->postJson('/node/local-names/check')->assertOk()->assertJsonPath('last_check.ok', true)->assertJsonPath('last_check.names.2.box', true);
    }

    public function test_the_assistant_does_the_same_acts_for_the_owner_only(): void
    {
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $this->mailOn($op);
        $tools = app(BoxNameTools::class);
        foreach (BoxNameTools::TOOLS as $id) {
            $no = $tools->run((string) $pat->id, $id, ['host' => 'home.example.org']);
            $this->assertSame(__('Only the owner of this box does that.'), $no['text'], $id);
        }
        $this->assertSame(['host' => 'home.example.org'], BoxNameTools::words('nbx_tunnel', 'Make a tunnel for home.example.org, please.'));
        $this->assertSame([], BoxNameTools::words('nbx_tunnel', 'Make a tunnel for my house'));
        $this->assertNotNull($tools->missing((string) $op->id, 'nbx_tunnel', []));
        $this->assertNotNull($tools->missing((string) $op->id, 'nbx_tunnel', ['host' => 'home.example.org']), 'with no stored key no card is filed');

        $before = $tools->run((string) $op->id, 'nbx_status', [])['text'];
        $this->assertSame([], $this->sent, 'the status asks nothing');
        $said = $tools->run((string) $op->id, 'nbx_mail_test', [])['text'];
        $this->assertStringContainsString(MailPortTest::words(app(MailPortTest::class)->last())[0], $said);
        $this->assertNotSame($before, $tools->run((string) $op->id, 'nbx_status', [])['text']);
        $this->assertNotNull(app(NodeMailDomains::class)->mailHost());
    }
}
