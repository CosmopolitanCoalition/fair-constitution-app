<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Node\RelayPlan;
use App\Services\Node\ZoneData;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0497 and W-0499 - the DNS zone of a node and the relay for a box behind a router.
 * A delegation follows the approval and the end of a community link. The zone is written as a
 * standard zone file. Only an approved link can ask for a relay. A private tunnel key never
 * leaves its box. Two relayed boxes never get the same tunnel address.
 * Runs on the sqlite fixture connection. The other node is a key pair and a faked HTTP client.
 */
class ZonesAndRelayTest extends TestCase
{
    private const LINK_WIRE = '/api/federation/join-link';

    private const RELAY_WIRE = '/api/federation/relay';

    private const ORIGIN = 'elm.earth.mesh.example.test';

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
        // The node's own identity and the nodes it trusts.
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
        foreach (['node_relays', 'node_zone', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_17_150000_instance_settings_tree_name', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_170000_create_node_zone_and_relays'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'tree_name' => 'elm.earth', 'created_at' => now(), 'updated_at' => now()]);
        config(['cga.reach.mesh_roots' => ['mesh.example.test'], 'cga.relay.network' => '10.88.0.0/24', 'cga.relay.port' => 51820]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A second node that this node trusts: its row here, the secret key it signs with, and what its reach document said. */
    private function otherNode(string $name, ?string $treeName, string $url): array
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
        }
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $url,
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'metadata' => json_encode(['reach' => ['name' => $treeName, 'datastores' => [], 'addresses' => [['transport' => 'https', 'url' => $url]]]]),
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The other node delivers one signed message to this node. */
    private function fromNode(array $node, string $path, array $body): TestResponse
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** The other node asks to join the community on this node. Returns the wire id. With $approver the request is approved. */
    private function joins(array $node, ?User $approver): string
    {
        $wire = (string) Str::uuid();
        $this->fromNode($node, self::LINK_WIRE, ['type' => 'request', 'wire_id' => $wire, 'kind' => 'community', 'target_ref' => '', 'requester_name' => 'Kim', 'scopes' => ['members']])->assertOk();
        if ($approver !== null) {
            $id = (string) DB::table('join_requests')->where('wire_id', $wire)->value('id');
            $this->actingAs($approver)->postJson("/node/links/requests/$id/decide", ['approve' => true])->assertOk();
        }

        return $wire;
    }

    /** A tunnel public key as another box would send it. */
    private function tunnelKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    private function recordsOf(string $group): array
    {
        return array_values(array_filter(app(ZoneData::class)->records(), fn ($r) => $r['group'] === $group));
    }

    public function test_a_delegation_follows_the_approval_and_the_end_of_a_link(): void
    {
        Http::fake(['*' => Http::response(['state' => 'approved'], 200)]);
        $op = $this->person('op@example.test', true);
        $oak = $this->otherNode('Oak node', 'oak.elm.earth', 'https://203.0.113.9');
        $pine = $this->otherNode('Pine node', 'pine.elsewhere.earth', 'https://203.0.113.10');
        $ash = $this->otherNode('Ash node', 'ash.elm.earth', 'https://ns.host.example.test');

        // A request that waits gives no record.
        $wire = (string) Str::uuid();
        $this->fromNode($oak, self::LINK_WIRE, ['type' => 'request', 'wire_id' => $wire, 'kind' => 'community', 'target_ref' => '', 'requester_name' => 'Kim', 'scopes' => ['members']])->assertOk();
        $this->assertSame([], $this->recordsOf('child'));

        // The operator approves. The child is handed over, with the address of its name server.
        $id = (string) DB::table('join_requests')->where('wire_id', $wire)->value('id');
        $this->actingAs($op)->postJson("/node/links/requests/$id/decide", ['approve' => true])->assertOk();
        $this->assertSame([
            ['name' => 'oak', 'type' => 'NS', 'value' => 'ns.oak', 'group' => 'child', 'about' => 'oak.elm.earth'],
            ['name' => 'ns.oak', 'type' => 'A', 'value' => '203.0.113.9', 'group' => 'child', 'about' => 'oak.elm.earth'],
        ], $this->recordsOf('child'));

        // A box whose name is not below this one gets no record. A box served from an outside name gets one with no address.
        $this->joins($pine, $op);
        $this->joins($ash, $op);
        $children = collect(app(ZoneData::class)->children())->keyBy('name');
        $this->assertSame('outside', $children['pine.elsewhere.earth']['state']);
        $this->assertSame('delegated', $children['ash.elm.earth']['state']);
        $this->assertContains(['name' => 'ash', 'type' => 'NS', 'value' => 'ns.host.example.test.', 'group' => 'child', 'about' => 'ash.elm.earth'], $this->recordsOf('child'));
        $this->assertCount(3, $this->recordsOf('child'));

        // A request that is refused gives no record.
        $elm = $this->otherNode('Fir node', 'fir.elm.earth', 'https://203.0.113.11');
        $refused = $this->joins($elm, null);
        $this->actingAs($op)->postJson('/node/links/requests/'.DB::table('join_requests')->where('wire_id', $refused)->value('id').'/decide', ['approve' => false])->assertOk();
        $this->assertCount(3, $this->recordsOf('child'));

        // The other node ends the link. Its delegation is gone.
        $this->fromNode($oak, self::LINK_WIRE, ['type' => 'end', 'wire_id' => $wire])->assertOk();
        $this->assertSame(['ash'], array_column($this->recordsOf('child'), 'name'));
        $this->assertStringNotContainsString('oak', (string) app(ZoneData::class)->zoneFile());
    }

    public function test_a_box_cannot_take_a_name_this_box_uses_or_a_name_an_older_link_holds(): void
    {
        Http::fake(['*' => Http::response(['state' => 'approved'], 200)]);
        $op = $this->person('op@example.test', true);
        // Each box states its own name. The oldest link keeps a name.
        $nodes = [
            'Oak node' => ['oak.elm.earth', 'https://203.0.113.9'],
            'Twin node' => ['oak.elm.earth', 'https://203.0.113.20'],
            'Under node' => ['deep.oak.elm.earth', 'https://203.0.113.21'],
            'Ns node' => ['ns.elm.earth', 'https://203.0.113.22'],
        ];
        foreach ($nodes as $label => [$name, $url]) {
            $this->joins($this->otherNode($label, $name, $url), $op);
            $this->travel(2)->seconds();
        }

        $states = collect(app(ZoneData::class)->children())->pluck('state', 'label')->all();
        $this->assertSame(['Oak node' => 'delegated', 'Twin node' => 'taken', 'Under node' => 'taken', 'Ns node' => 'taken'], $states);
        // The zone hands over the name once, and the name server name of this box stays its own.
        $this->assertSame(['oak', 'ns.oak'], array_column($this->recordsOf('child'), 'name'));
        $this->assertSame([['name' => '@', 'type' => 'NS', 'value' => 'ns', 'group' => 'self', 'about' => null]], $this->recordsOf('self'));
    }

    public function test_the_zone_is_written_as_a_standard_zone_file_and_for_a_home_resolver(): void
    {
        Http::fake(['*' => Http::response(['state' => 'approved'], 200)]);
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $oak = $this->otherNode('Oak node', 'oak.elm.earth', 'https://203.0.113.9');
        $this->joins($oak, $op);

        // Only the operator saves. Everyone signed in reads.
        $this->actingAs($pat)->postJson('/node/zone', ['ipv4' => '198.51.100.7'])->assertForbidden();
        $this->actingAs($op)->postJson('/node/zone', ['ipv4' => 'not an address'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/zone', ['ipv4' => '198.51.100.7', 'ipv6' => '2001:db8::7', 'lan_ipv4' => '192.168.1.10', 'services' => ['mail', 'chat', 'not-a-service']])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/zone', ['ipv4' => '198.51.100.7', 'ipv6' => '2001:db8::7', 'lan_ipv4' => '192.168.1.10', 'services' => ['mail', 'chat']])
            ->assertOk()->assertJsonPath('origin', self::ORIGIN)->assertJsonPath('services_on', ['mail', 'chat']);
        $this->actingAs($pat)->getJson('/node/zone/data')->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('ipv4', '198.51.100.7');

        $file = (string) app(ZoneData::class)->zoneFile();
        $lines = explode("\n", rtrim($file));
        $this->assertSame('$ORIGIN '.self::ORIGIN.'.', $lines[1]);
        $this->assertSame('$TTL 3600', $lines[2]);
        $this->assertMatchesRegularExpression('/^@ IN SOA ns\.elm\.earth\.mesh\.example\.test\. hostmaster\.elm\.earth\.mesh\.example\.test\. \( \d+ 3600 900 1209600 300 \)$/', $lines[3]);
        foreach (['@ IN NS ns', 'ns IN A 198.51.100.7', 'ns IN AAAA 2001:db8::7', '@ IN A 198.51.100.7', '@ IN MX 10 mail', 'mail IN A 198.51.100.7',
            '@ IN TXT "v=spf1 mx -all"', '_matrix-fed._tcp IN SRV 0 10 443 @', 'oak IN NS ns.oak', 'ns.oak IN A 203.0.113.9'] as $line) {
            $this->assertContains($line, $lines);
        }
        // Every line is a comment, a directive, an empty line, or one record of a known type.
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^(|;.*|\$(ORIGIN|TTL) \S+|\S+ IN (SOA|NS|A|AAAA|MX|TXT|SRV|NAPTR) \S.*)$/', $line);
        }
        // Another mesh root gives the same zone under that root.
        $this->assertStringContainsString('$ORIGIN elm.earth.alias.example.test.', (string) app(ZoneData::class)->zoneFile('alias.example.test'));

        // The same names for a resolver inside the home answer with the home address. The child is handed to its own server.
        $dnsmasq = (string) app(ZoneData::class)->internalFile('dnsmasq');
        $this->assertStringContainsString('address=/'.self::ORIGIN.'/192.168.1.10', $dnsmasq);
        $this->assertStringContainsString('server=/oak.'.self::ORIGIN.'/203.0.113.9', $dnsmasq);
        $hosts = (string) app(ZoneData::class)->internalFile('hosts');
        $this->assertStringContainsString('192.168.1.10 '.self::ORIGIN.' ns.'.self::ORIGIN.' mail.'.self::ORIGIN, $hosts);
        $this->assertStringContainsString('local-data: "mail.'.self::ORIGIN.'. IN A 192.168.1.10"', (string) app(ZoneData::class)->internalFile('unbound'));
        $this->assertNull(app(ZoneData::class)->internalFile('not-a-format'));

        // A change raises the zone number or keeps it. It never falls.
        $before = app(ZoneData::class)->serial();
        $this->travel(5)->seconds();
        $this->actingAs($op)->postJson('/node/zone', ['services' => ['mail']])->assertOk();
        $this->assertGreaterThan($before, app(ZoneData::class)->serial());

        $this->artisan('node:zone-export', ['--print' => true])->assertExitCode(0);
    }

    public function test_only_an_approved_link_can_ask_for_a_relay_and_plans_do_not_collide(): void
    {
        Http::fake(['*' => Http::response(['state' => 'approved'], 200)]);
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $oak = $this->otherNode('Oak node', 'oak.elm.earth', 'https://oak.elm.earth.mesh.example.test');
        $ash = $this->otherNode('Ash node', 'ash.elm.earth', 'https://ash.elm.earth.mesh.example.test');
        $fir = $this->otherNode('Fir node', 'fir.elm.earth', 'https://fir.elm.earth.mesh.example.test');
        $pine = $this->otherNode('Pine node', 'pine.elm.earth', 'https://pine.elm.earth.mesh.example.test');
        $this->actingAs($op)->postJson('/node/zone', ['ipv4' => '198.51.100.7'])->assertOk();

        $oakWire = $this->joins($oak, $op);
        $ashWire = $this->joins($ash, $op);
        $firWire = $this->joins($fir, $op);
        $waiting = $this->joins($pine, null);
        $link = fn (string $wire) => (string) DB::table('peer_links')->where('wire_id', $wire)->value('id');
        // The name server of each child sits under its own name and no address is known, so nothing is handed over yet.
        $this->assertSame([], $this->recordsOf('child'));

        // No link, a link that waits, and a link with no offer: none of them gets a relay.
        $this->fromNode($pine, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => (string) Str::uuid(), 'public_key' => $this->tunnelKey()])->assertStatus(403)->assertJsonPath('state', 'no_link');
        $this->fromNode($pine, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $waiting, 'public_key' => $this->tunnelKey()])->assertStatus(403)->assertJsonPath('state', 'no_link');
        $this->fromNode($oak, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $oakWire, 'public_key' => $this->tunnelKey()])->assertStatus(409)->assertJsonPath('state', 'not_offered');
        // Another node cannot use the link of a node that has one.
        $this->fromNode($pine, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $oakWire, 'public_key' => $this->tunnelKey()])->assertStatus(403);
        $this->assertSame(0, DB::table('node_relays')->count());

        // Only the operator offers, and only to a box with an approved link.
        $this->actingAs($pat)->postJson('/node/zone/relay/offer', ['link_id' => $link($oakWire)])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/zone/relay/offer', ['link_id' => (string) Str::uuid()])->assertStatus(422);
        foreach ([$oakWire, $ashWire, $firWire] as $wire) {
            $this->actingAs($op)->postJson('/node/zone/relay/offer', ['link_id' => $link($wire)])->assertOk();
        }
        $this->actingAs($op)->postJson('/node/zone/relay/offer', ['link_id' => $link($oakWire)])->assertStatus(422);
        // One key serves every relayed box. Its private half is in the vault.
        $this->assertSame(1, DB::table('user_secrets')->where('provider', RelayPlan::PROVIDER)->count());
        $private = (string) CredentialVault::open(DB::table('user_secrets')->where('provider', RelayPlan::PROVIDER)->first());
        $this->assertSame(32, strlen((string) base64_decode($private, true)));

        // The two boxes ask. Each gets its own tunnel address and the public key of this box.
        $oakKey = $this->tunnelKey();
        $first = $this->fromNode($oak, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $oakWire, 'public_key' => $oakKey, 'name' => 'oak.elm.earth', 'avoid' => []])->assertOk()
            ->assertJsonPath('state', 'active')->assertJsonPath('network', '10.88.0.0/24')->assertJsonPath('relay_address', '10.88.0.1')->assertJsonPath('endpoint', '198.51.100.7:51820');
        $second = $this->fromNode($ash, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $ashWire, 'public_key' => $this->tunnelKey(), 'name' => 'ash.elm.earth'])->assertOk();
        $this->assertSame(['10.88.0.2', '10.88.0.3'], [$first->json('client_address'), $second->json('client_address')]);
        $this->assertTrue(RelayPlan::validKey((string) $first->json('public_key')));
        $this->assertSame($first->json('public_key'), $second->json('public_key'));
        // The same ask again keeps the same address.
        $this->fromNode($oak, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $oakWire, 'public_key' => $oakKey, 'name' => 'oak.elm.earth'])->assertOk()->assertJsonPath('client_address', '10.88.0.2');
        // A box that already uses this range for its own tunnels is refused, and no address is taken for it.
        $this->fromNode($fir, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $firWire, 'public_key' => $this->tunnelKey(), 'avoid' => ['10.88.0.128/25']])->assertStatus(409)->assertJsonPath('state', 'address_conflict');
        $this->assertSame(2, DB::table('node_relays')->whereNotNull('peer_address')->distinct()->count('peer_address'));
        $this->assertSame(2, DB::table('node_relays')->whereNotNull('peer_address')->count());

        // The private key is in no answer and in no page data.
        foreach ([$first->getContent(), $second->getContent(), $this->actingAs($op)->getJson('/node/zone/data')->assertOk()->getContent()] as $seen) {
            $this->assertStringNotContainsString($private, (string) $seen);
        }

        // The zone of this box gives the public address of this box for each relayed box.
        $this->assertEqualsCanonicalizing([
            ['name' => 'oak', 'type' => 'A', 'value' => '198.51.100.7', 'group' => 'relay', 'about' => 'oak.elm.earth'],
            ['name' => '*.oak', 'type' => 'A', 'value' => '198.51.100.7', 'group' => 'relay', 'about' => 'oak.elm.earth'],
            ['name' => 'ash', 'type' => 'A', 'value' => '198.51.100.7', 'group' => 'relay', 'about' => 'ash.elm.earth'],
            ['name' => '*.ash', 'type' => 'A', 'value' => '198.51.100.7', 'group' => 'relay', 'about' => 'ash.elm.earth'],
        ], $this->recordsOf('relay'));

        // The settings file of this box lists both boxes.
        $config = (string) app(RelayPlan::class)->configFor('relay');
        foreach (['[Interface]', 'Address = 10.88.0.1/24', 'ListenPort = 51820', 'PrivateKey = '.$private, 'PublicKey = '.$oakKey, 'AllowedIPs = 10.88.0.2/32', 'AllowedIPs = 10.88.0.3/32'] as $line) {
            $this->assertStringContainsString($line."\n", $config);
        }
        $this->assertSame(2, substr_count($config, '[Peer]'));

        // The link with the first box ends. Its peer and its records are gone. The other box stays.
        $this->fromNode($oak, self::LINK_WIRE, ['type' => 'end', 'wire_id' => $oakWire])->assertOk();
        $this->assertSame(['ash', '*.ash'], array_column($this->recordsOf('relay'), 'name'));
        $config = (string) app(RelayPlan::class)->configFor('relay');
        $this->assertStringNotContainsString($oakKey, $config);
        $this->assertSame(1, substr_count($config, '[Peer]'));
        $row = DB::table('node_relays')->where('wire_id', $oakWire)->first();
        $this->assertSame(['ended', null, null], [$row->status, $row->peer_public_key, $row->peer_address]);
        // The ended link cannot ask again.
        $this->fromNode($oak, self::RELAY_WIRE, ['type' => 'ask', 'wire_id' => $oakWire, 'public_key' => $oakKey])->assertStatus(403);

        // The other box says that its relay ended. Nothing is left to relay.
        $this->fromNode($ash, self::RELAY_WIRE, ['type' => 'end', 'wire_id' => $ashWire])->assertOk()->assertJsonPath('state', 'ended');
        $this->assertSame([], $this->recordsOf('relay'));
        $this->assertNull(app(RelayPlan::class)->configFor('relay'));
    }

    public function test_a_box_behind_a_router_asks_and_its_private_key_never_leaves(): void
    {
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $oak = $this->otherNode('Oak node', 'earth', 'https://oak.example.test');
        $relayKey = $this->tunnelKey();
        $answer = ['state' => 'not_offered'];
        $status = 409;
        $sent = [];
        Http::fake(function (OutgoingRequest $r) use (&$sent, &$answer, &$status) {
            if (str_ends_with($r->url(), self::RELAY_WIRE)) {
                $sent[] = $r->body();

                return Http::response($answer, $status);
            }

            return Http::response(['state' => 'pending'], 200);
        });

        // This node asks to join the community on the other node. The request waits, so there is no link to ask over.
        $this->actingAs($op)->postJson('/node/links/requests', ['kind' => 'community', 'peer_id' => $oak['id'], 'scopes' => ['members']])->assertOk();
        $wire = (string) DB::table('join_requests')->value('wire_id');
        $this->actingAs($op)->postJson('/node/zone/relay/ask', ['link_id' => (string) Str::uuid()])->assertStatus(422);
        $this->assertSame([], $sent);

        // The other node approves. Only the operator of this node can ask for the relay.
        $this->fromNode($oak, self::LINK_WIRE, ['type' => 'decision', 'wire_id' => $wire, 'decision' => 'approved', 'scopes' => ['members'], 'decided_by_name' => 'Kim'])->assertOk();
        $linkId = (string) DB::table('peer_links')->where('wire_id', $wire)->value('id');
        $this->actingAs($pat)->postJson('/node/zone/relay/ask', ['link_id' => $linkId])->assertStatus(422);
        $this->assertSame([], $sent);

        // The other node has not offered yet. The request is kept with its key.
        $this->actingAs($op)->postJson('/node/zone/relay/ask', ['link_id' => $linkId])->assertStatus(422);
        $this->assertSame('asked', DB::table('node_relays')->value('status'));
        $public = (string) DB::table('node_relays')->value('public_key');
        $private = (string) CredentialVault::open(DB::table('user_secrets')->where('provider', RelayPlan::PROVIDER)->first());
        $this->assertTrue(RelayPlan::validKey($public));
        $this->assertNotSame($public, $private);

        // The other node offers and answers with its plan.
        $answer = ['state' => 'active', 'public_key' => $relayKey, 'endpoint' => 'oak.example.test:51820', 'network' => '10.88.0.0/24', 'relay_address' => '10.88.0.1', 'client_address' => '10.88.0.2', 'keepalive' => 25];
        $status = 200;
        $page = $this->actingAs($op)->postJson('/node/zone/relay/ask', ['link_id' => $linkId])->assertOk()
            ->assertJsonPath('relay.relays.0.status', 'active')->assertJsonPath('relay.relays.0.role', 'client')->assertJsonPath('relay.relays.0.my_address', '10.88.0.2');

        // Every message carried the public key only, under the id of the approved link.
        $this->assertCount(2, $sent);
        foreach ($sent as $raw) {
            $body = json_decode($raw, true);
            $this->assertSame(['type', 'wire_id', 'public_key', 'name', 'avoid'], array_keys($body));
            $this->assertSame(['ask', $wire, $public], [$body['type'], $body['wire_id'], $body['public_key']]);
            $this->assertStringNotContainsString($private, $raw);
        }
        Http::assertNotSent(fn (OutgoingRequest $r) => str_contains($r->body(), $private));
        $this->assertStringNotContainsString($private, (string) $page->getContent());
        $this->assertStringNotContainsString($private, (string) $this->actingAs($pat)->getJson('/node/zone/data')->assertOk()->getContent());
        // The private key is stored sealed. The row does not hold it as plain text.
        $stored = json_encode(DB::table('user_secrets')->where('provider', RelayPlan::PROVIDER)->first());
        $this->assertSame('', (string) DB::table('user_secrets')->where('provider', RelayPlan::PROVIDER)->value('hint'));
        $this->assertStringNotContainsString($private, (string) $stored);
        $this->assertStringNotContainsString($private, (string) json_encode(DB::table('node_relays')->get()));

        // The settings file of this box points at the relaying box.
        $config = (string) app(RelayPlan::class)->configFor('client');
        foreach (['Address = 10.88.0.2/32', 'PrivateKey = '.$private, 'PublicKey = '.$relayKey, 'Endpoint = oak.example.test:51820', 'AllowedIPs = 10.88.0.1/32', 'PersistentKeepalive = 25'] as $line) {
            $this->assertStringContainsString($line."\n", $config);
        }

        // A plan that would take a range this box serves is not accepted.
        $this->assertTrue(RelayPlan::overlaps('10.88.0.0/24', '10.88.0.128/25'));
        $this->assertFalse(RelayPlan::overlaps('10.88.0.0/24', '10.89.0.0/24'));
        $this->assertNull(RelayPlan::cidr('203.0.113.0/24'));
        $this->assertSame('10.88.0.0/24', RelayPlan::cidr('10.88.0.9/24'));

        // The other node ends the link. The relay ends here, the key leaves the vault, and no file is made.
        $this->fromNode($oak, self::LINK_WIRE, ['type' => 'end', 'wire_id' => $wire])->assertOk();
        $this->assertNull(app(RelayPlan::class)->configFor('client'));
        $this->assertSame('ended', DB::table('node_relays')->value('status'));
        $this->assertSame(0, DB::table('user_secrets')->where('provider', RelayPlan::PROVIDER)->count());
    }
}
