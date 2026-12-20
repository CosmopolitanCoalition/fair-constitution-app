<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Messages\PeerLinkTransport;
use App\Services\Node\AddressNotice;
use App\Services\Node\ReachDocument;
use App\Services\Node\SelfAddress;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0613 with two boxes. Box A (Ash) and box B (Birch) are two sqlite databases in this one
 * process, each with its own node key, its own application key and its own row for the other box.
 * A message one box sends is the real signed request: the faked HTTP client hands it to the
 * application with the other box's database in place, and the real route, signature check and
 * service answer it. The message intake of box A (the wire path) is a stand-in that records the
 * address it was reached at: the proof is where box B sends its next delivery.
 *
 * Done-when: save an outside address on the reach page; the reach document gives that address; a
 * linked node sends its next delivery to that address.
 */
class ReachAddressTwoBoxTest extends TestCase
{
    private const URLS = ['a' => 'https://ash.example.test', 'b' => 'https://birch.example.test'];

    private const NEW_A = 'https://ash-new.example.test';

    private string $box = 'a';

    private array $keys = [];

    private array $ids = [];

    /** Every address a box was reached at, with the path. */
    private array $reached = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the node keys.');
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $names = ['a' => 'Ash box', 'b' => 'Birch box'];
        foreach (['a', 'b'] as $box) {
            config(["database.connections.box_$box" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            $this->keys[$box] = 'base64:'.base64_encode(random_bytes(32));
            $this->useBox($box);
            $this->tables();
            DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => $names[$box], 'setup_mode' => 'personal', 'setup_completed_at' => now(),
                'federation_enabled' => true, 'tree_name' => strtolower(strtok($names[$box], ' ')), 'created_at' => now(), 'updated_at' => now()]);
            $identity = app(InstanceIdentityService::class);
            $identity->ensureIdentity();
            $this->ids[$box] = ['server_id' => $identity->serverId(), 'public' => $identity->publicKey(), 'name' => $names[$box]];
        }
        // Each box knows the other and trusts its key.
        foreach (['a' => 'b', 'b' => 'a'] as $box => $other) {
            $this->useBox($box);
            DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->ids[$other]['server_id'], 'name' => $this->ids[$other]['name'],
                'url' => self::URLS[$other], 'public_key' => $this->ids[$other]['public'], 'status' => 'trust_established', 'relation' => 'sovereign',
                'created_at' => now(), 'updated_at' => now()]);
        }
        Http::fake(fn (OutgoingRequest $r) => $this->carry($r));
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        config(['database.default' => 'sqlite']);
        DB::setDefaultConnection('sqlite');
        parent::tearDown();
    }

    private function tables(): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->default('en');
            $t->timestampTz('terms_accepted_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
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
        foreach (['2026_12_17_100000_instance_settings_first_run', '2026_12_17_150000_instance_settings_tree_name', '2026_11_02_120000_create_personal_workspace_tables',
            '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** Puts one box in place: its database, its application key and the address in its settings file. */
    private function useBox(string $box): void
    {
        $this->box = $box;
        config(['database.default' => "box_$box", 'app.key' => $this->keys[$box], 'cga.federation_self_url' => self::URLS[$box]]);
        DB::setDefaultConnection("box_$box");
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        foreach ([InstanceIdentityService::class, ReachDocument::class, AddressNotice::class, PeerLinkTransport::class] as $service) {
            $this->app->forgetInstance($service);
        }
        // Each box serves its own reach document. The test cache is shared, so the kept copy is dropped.
        Cache::flush();
    }

    private function on(string $box, callable $step): mixed
    {
        $before = $this->box;
        $this->useBox($box);
        try {
            return $step();
        } finally {
            $this->useBox($before);
        }
    }

    /** One request from a box reaches the other box. The message intake of a box is recorded and kept. */
    private function carry(OutgoingRequest $r): \GuzzleHttp\Promise\PromiseInterface
    {
        $host = (string) parse_url($r->url(), PHP_URL_HOST);
        $to = in_array($host, ['ash.example.test', 'ash-new.example.test'], true) ? 'a' : 'b';
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $this->reached[] = $r->url();
        if ($path === PeerLinkTransport::WIRE_PATH) {
            // The stand-in intake: the delivery reached this address.
            return Http::response(['state' => 'kept'], 200);
        }
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($r->headers() as $name => $values) {
            if (stripos($name, 'X-Federation-') === 0) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = (string) ($values[0] ?? '');
            }
        }
        $answer = $this->on($to, fn () => $this->call('POST', $path, server: $server, content: $r->body()));

        return Http::response((string) $answer->getContent(), $answer->getStatusCode(), ['Content-Type' => 'application/json']);
    }

    private function operator(): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Olive', 'email' => 'op-'.$this->box.'@example.test', 'password' => Hash::make('pw'), 'is_operator' => true,
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_the_saved_outside_address_is_where_the_linked_box_sends_its_next_delivery(): void
    {
        // Before: box B sends to the address it holds for box A.
        $this->on('b', fn () => $this->assertTrue(app(PeerLinkTransport::class)->deliver(['server_id' => $this->ids['a']['server_id']], ['type' => 'test'])));
        $this->assertSame([self::URLS['a'].PeerLinkTransport::WIRE_PATH], $this->reached);
        $this->reached = [];

        // Box A: the operator saves an outside address on the reach page.
        $op = $this->operator();
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'address', 'host' => self::NEW_A])->assertOk()->assertJsonPath('stated_address', self::NEW_A);

        // The reach document of box A gives that address, signed by box A's key.
        $envelope = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $this->assertTrue(InstanceIdentityService::verify((string) $this->ids['a']['public'], $envelope['payload'], $envelope['signature']));
        $this->assertSame(self::NEW_A, json_decode($envelope['payload'], true)['addresses'][0]['url']);

        // Box A told box B with the real signed notice, and box B moved its stored address for box A.
        $this->assertContains(self::URLS['b'].'/api/federation/reach-notice', $this->reached);
        $stored = $this->on('b', fn () => (string) DB::table('federation_peers')->where('server_id', $this->ids['a']['server_id'])->value('url'));
        $this->assertSame(self::NEW_A, $stored);

        // Box B's next delivery goes to the saved address, and nothing goes to the old one.
        $this->reached = [];
        $this->on('b', fn () => $this->assertTrue(app(PeerLinkTransport::class)->deliver(['server_id' => $this->ids['a']['server_id']], ['type' => 'test'])));
        $this->assertSame([self::NEW_A.PeerLinkTransport::WIRE_PATH], $this->reached);
    }
}
