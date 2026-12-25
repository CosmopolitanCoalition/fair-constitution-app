<?php

namespace Tests\Feature;

use App\Models\FederationTransport;
use App\Services\Assistant\Network\PrivateNetworkTools;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\MultiplexClient;
use App\Services\Federation\TransportEndpoints;
use App\Services\Federation\TransportService;
use App\Services\Flows\Box\PrivateNetworkGuide;
use App\Services\Node\RelayPlan;
use App\Services\Node\TlsSites;
use App\Services\PrivateNetwork\EntryNode;
use App\Services\PrivateNetwork\MeetingPoint;
use App\Services\PrivateNetwork\NetworkPolicy;
use App\Services\PrivateNetwork\PrivatePath;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as SentRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\PrivateNetworkCase;

/**
 * W-1112 - the ways over the private network: the signed messages of linked boxes with their fallback, the proof
 * of an address, and the way in through a linked box.
 */
class PrivateNetworkWaysTest extends PrivateNetworkCase
{
    private const OAK = '100.64.0.5';

    private const ME = '100.64.0.2';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['federation_transports', 'federation_transport_health', 'directory_entries', 'node_public_access', 'node_zones'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('federation_transports', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('transport');
            $t->string('address');
            $t->boolean('is_self')->default(false);
            $t->integer('priority')->default(100);
            $t->boolean('enabled')->default(true);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('federation_transport_health', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('transport');
            $t->string('url');
            $t->string('circuit_state')->default('closed');
            $t->integer('consecutive_failures')->default(0);
            $t->integer('latency_ema_ms')->nullable();
            $t->timestampTz('last_ok_at')->nullable();
            $t->timestampTz('last_fail_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('directory_entries', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->uuid('jurisdiction_id')->nullable();
            $t->text('endpoints')->nullable();
            $t->integer('priority')->default(100);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('published_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        config(['private_network.entry_public_port' => 0, 'private_network.entry_tls_port' => 8444, 'cga.federation_sign_v2' => false]);
    }

    // ── The stand-ins ────────────────────────────────────────────────────────────────────────

    private function key(string $one): string
    {
        return 'nodekey:'.str_repeat($one, 64);
    }

    /** What the client program of this box sees on the network. @param array<string, string> $peers address => key */
    private function sees(array $peers): void
    {
        file_put_contents($this->dir.'/net/peers.json', json_encode(['Self' => ['PublicKey' => $this->key('a'), 'TailscaleIPs' => [self::ME]],
            'Peer' => array_combine(array_values($peers), array_map(fn ($a, $k) => ['PublicKey' => $k, 'TailscaleIPs' => [$a]], array_keys($peers), $peers))]));
        touch($this->dir.'/net/peers.json', now()->getTimestamp());
    }

    /** The answer of a box to the question for its proof. */
    private function proves(array $box, string $address, string $key): \Closure
    {
        return fn (array $body) => ['state' => 'here', 'proof' => sodium_bin2base64(sodium_crypto_sign_detached(PrivatePath::proofText($body['nonce'], $box['server_id'], $this->self(), $address, $key), $box['secret']), SODIUM_BASE64_VARIANT_ORIGINAL)];
    }

    /** This box is on the network of Oak. Oak says where the boxes are, and proves its own place. */
    private function onNetwork(): array
    {
        $oak = $this->box('Oak');
        $op = $this->follows($oak);
        $this->others[$oak['url']]['hello']['places'] = [$oak['server_id'] => self::OAK];
        $this->others['http://'.self::OAK.':7480'] = ['prove' => $this->proves($oak, self::OAK, $this->key('b')), 'way' => ['state' => 'closed']] + $this->others[$oak['url']];
        $this->minute($oak);
        $this->minute($oak);

        return [$oak, $op];
    }

    /** One minute passes. The client program is on the network and sees Oak. */
    private function minute(array $oak, array $peers = [self::OAK => null]): void
    {
        $this->travel(1)->minutes();
        $this->client('on', $oak['meeting'], self::ME);
        $this->sees(array_map(fn ($k) => $k ?? $this->key('b'), $peers));
        $this->tick();
    }

    private function to(array $box, string $type): array
    {
        return array_values(array_map(fn ($s) => $s[0], array_filter($this->sent, fn ($s) => $s[1]['type'] === $type)));
    }

    private function send(array $box, string $type = 'sample'): array
    {
        $this->sent = [];
        $r = app(FederationClient::class)->post($box['url'], self::WIRE, ['type' => $type]);

        return [array_column($this->sent, 0), $r->json()];
    }

    private function certificate(string ...$names): void
    {
        @mkdir($this->dir.'/tls', 0755, true);
        foreach ($names as $name) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $file = $this->dir.'/tls/'.str_replace('*', 'wildcard', $name);
            openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']), null, $key, 30, ['digest_alg' => 'sha256']), $pem);
            openssl_pkey_export($key, $secret);
            file_put_contents($file.'.crt', $pem);
            file_put_contents($file.'.key', $secret);
        }
    }

    // ── The way of the messages ──────────────────────────────────────────────────────────────

    public function test_messages_to_a_linked_box_go_over_the_private_network_and_over_https_when_it_is_down(): void
    {
        [$oak] = $this->onNetwork();
        $private = 'http://'.self::OAK.':7480';
        $this->others[$private]['sample'] = ['state' => 'private'];
        $this->others[$oak['url']]['sample'] = ['state' => 'https'];
        $this->assertSame([[$private], ['state' => 'private']], $this->send($oak));
        $this->assertSame('tailnet', app(TransportEndpoints::class)->forPeer($oak['server_id'])[0]['transport']);
        $this->getJson('/node/network/data')->assertJsonPath('paths.0', ['id' => $oak['server_id'], 'name' => 'Oak box', 'private' => true]);

        // The private network has no way now: the same message goes over https, and the next ones do not wait for it.
        unset($this->others[$private]['sample']);
        $this->assertSame([[$private, $oak['url']], ['state' => 'https']], $this->send($oak));
        $this->assertSame([[$oak['url']], ['state' => 'https']], $this->send($oak));
        $this->getJson('/node/network/data')->assertJsonPath('paths.0.private', false);
        $this->others[$private]['sample'] = ['state' => 'private'];
        $this->travel(61)->seconds();
        $this->assertSame([[$private], ['state' => 'private']], $this->send($oak));

        // This box leaves the network: https only, and no transport row stays behind.
        $this->client('joining', $oak['meeting']);
        $this->tick();
        $this->assertSame([[$oak['url']], ['state' => 'https']], $this->send($oak));
        $this->assertSame(0, FederationTransport::query()->count());
    }

    public function test_the_meeting_point_stops_and_the_messages_go_on(): void
    {
        [$oak] = $this->onNetwork();
        $private = 'http://'.self::OAK.':7480';
        $this->others[$private]['sample'] = ['state' => 'private'];
        // The meeting point does not answer any more. The boxes know each other, so the way between them stays.
        $this->up = [];
        unset($this->others[$oak['url']]);
        $this->minute($oak);
        $this->assertSame([[$private], ['state' => 'private']], $this->send($oak));
        // Later the network itself is gone too. The saved address takes over.
        unset($this->others[$private]);
        $this->others[$oak['url']]['sample'] = ['state' => 'https'];
        $this->assertSame('https', $this->send($oak)[1]['state']);
    }

    public function test_a_message_that_may_have_arrived_is_not_sent_twice(): void
    {
        [$oak] = $this->onNetwork();
        $private = 'http://'.self::OAK.':7480';
        $this->others[$oak['url']]['sample'] = ['state' => 'https'];
        $this->others[$private]['sample'] = fn () => throw new ConnectionException('too late', 0, new ConnectException('too late', new SentRequest('POST', $private), null, ['errno' => 28, 'request_size' => 400]));
        try {
            $this->send($oak);
            $this->fail('the sender must hear that the answer did not come');
        } catch (ConnectionException) {
            $this->assertSame([$private], array_column($this->sent, 0));
        }
        // With nothing sent it goes over https.
        $this->travel(61)->seconds();
        $this->others[$private]['sample'] = fn () => throw new ConnectionException('no way', 0, new ConnectException('no way', new SentRequest('POST', $private), null, ['errno' => 97, 'request_size' => 0]));
        $this->assertSame('https', $this->send($oak)[1]['state']);
        // The guard of the other box stands and its web server does not. It says so in its own words.
        $this->travel(61)->seconds();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn (OutgoingRequest $r) => str_starts_with($r->url(), $private) ? Http::response('<html>503</html>', 503, ['Content-Type' => 'text/html']) : Http::response(['state' => 'https']));
        $this->assertSame('https', app(FederationClient::class)->post($oak['url'], self::WIRE, ['type' => 'sample'])->json('state'));
    }

    public function test_only_the_paths_of_signed_messages_go_that_way_and_the_way_out_is_the_client_program(): void
    {
        [$oak] = $this->onNetwork();
        $path = app(PrivatePath::class);
        $private = 'http://'.self::OAK.':7480';
        $this->assertSame($private, $path->routeFor($oak['url'].'/', '/api/federation/sync?after=%2F1'));
        foreach (['/api/other', '/api/federation/../x', '/api/federation//x', '/api/federation/%2e%2e/x', 'https://x'] as $bad) {
            $this->assertNull($path->routeFor($oak['url'], $bad), $bad);
        }
        $this->assertNull($path->routeFor('https://ash.example.test', '/api/federation/sync'));
        $this->assertSame('socks5h://private-net:1055', app(FederationClient::class)->proxyFor($private.'/api/federation/sync'));
        $this->assertNull(app(FederationClient::class)->proxyFor('http://100.64.0.3:8081/api'), 'a network a person made by hand has its own way');
        // A long file and an exact address keep the address they were given.
        $this->others[$oak['url']]['sample'] = $this->others[$private]['sample'] = ['state' => 'x'];
        $this->sent = [];
        app(FederationClient::class)->post($oak['url'], self::WIRE, ['type' => 'sample'], null, ['exact' => true]);
        $this->assertSame([$oak['url']], array_column($this->sent, 0));
        // The ladder tries each address itself.
        $this->sent = [];
        app(MultiplexClient::class)->reach($oak['server_id'], 'POST', self::WIRE, ['type' => 'sample']);
        $this->assertSame([$private], array_column($this->sent, 0));
    }

    public function test_an_address_needs_the_word_of_the_meeting_point_and_the_proof_of_the_box(): void
    {
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        $this->follows($oak);
        $where = 'http://100.64.0.9:7480';
        $peers = [self::OAK => null, '100.64.0.9' => $this->key('c')];
        // Oak says that the address belongs to Pine. The box there answers with the proof of Oak, not of Pine.
        $this->others[$oak['url']]['hello']['places'] = [$pine['server_id'] => '100.64.0.9'];
        $this->others[$where] = ['prove' => $this->proves(['server_id' => $pine['server_id']] + $oak, '100.64.0.9', $this->key('c'))];
        $confirmed = fn () => app(PrivatePath::class)->confirmed($pine['server_id']);
        foreach ([1, 2, 3] as $i) {
            $this->minute($oak, $peers);
        }
        $this->assertNotSame([], $this->to($pine, 'prove'));
        $this->assertNull($confirmed());
        // Pine proves another key than the one this box sees there: somebody stands between them.
        $this->others[$where]['prove'] = $this->proves($pine, '100.64.0.9', $this->key('d'));
        $this->minute($oak, $peers);
        $this->minute($oak, $peers);
        $this->assertNull($confirmed());
        $this->others[$where]['prove'] = $this->proves($pine, '100.64.0.9', $this->key('c'));
        $this->minute($oak, $peers);
        $this->minute($oak, $peers);
        $this->assertSame($where, $confirmed());
        // The key behind the address changes: the proof ends at once.
        unset($this->others[$where]);
        $this->minute($oak, [self::OAK => null, '100.64.0.9' => $this->key('e')]);
        $this->assertNull($confirmed());
        $this->assertSame(0, FederationTransport::query()->where('server_id', $pine['server_id'])->count());
    }

    public function test_a_box_cannot_say_its_own_address_on_the_private_network(): void
    {
        $service = app(TransportService::class);
        $ash = (string) Str::uuid();
        // A network that a person made by hand is still learned while this box is on no private network.
        $service->recordPeerTransports($ash, [['transport' => 'tailnet', 'url' => 'http://100.64.0.3:8081'], ['transport' => 'https', 'url' => 'https://ash.example.test']]);
        $this->assertSame(2, FederationTransport::query()->where('server_id', $ash)->count());
        $service->recordPeerTransports($other = (string) Str::uuid(), [['transport' => 'tailnet', 'url' => 'http://100.64.0.3:7480']]);
        $this->assertSame(0, FederationTransport::query()->where('server_id', $other)->count());

        [$oak] = $this->onNetwork();
        $service->recordPeerTransports($oak['server_id'], [['transport' => 'tailnet', 'url' => 'http://100.64.0.66:7480'], ['transport' => 'https', 'url' => 'https://other.example.test']]);
        $service->recordPeerTransports($other, [['transport' => 'tailnet', 'url' => 'http://100.64.0.3:8081'], ['transport' => 'https', 'url' => 'http://100.64.0.3:7480']]);
        $this->assertSame(['http://'.self::OAK.':7480'], FederationTransport::query()->where('server_id', $oak['server_id'])->where('transport', 'tailnet')->pluck('address')->all());
        $this->assertSame(0, FederationTransport::query()->where('server_id', $other)->count());
        // The own address is written down for this box and told to nobody.
        $this->assertSame(['http://'.self::ME.':7480'], FederationTransport::query()->where('server_id', $this->self())->pluck('address')->all());
        $this->assertSame([], $service->selfEndpoints());
    }

    public function test_the_meeting_point_names_a_box_only_to_the_boxes_it_is_linked_with(): void
    {
        $this->serving();
        [$oak, $pine, $ash] = [$this->box('Oak'), $this->box('Pine'), $this->box('Ash')];
        $hello = fn ($box, ...$links) => $this->fromBox($box, ['type' => 'hello', 'links' => [$this->self(), ...$links]])->assertOk();
        foreach ([[$oak, [$pine['server_id'], $ash['server_id']]], [$pine, [$oak['server_id']]], [$ash, []]] as $i => [$box, $links]) {
            $hello($box, ...$links);
            $this->device(5 + $i, $box['server_id']);
        }
        $this->device(2, $this->self());
        $this->tick();
        // Ash does not say that it is linked with Oak, so Oak does not hear where Ash is.
        $this->assertEquals([$this->self() => '100.64.0.2', $pine['server_id'] => '100.64.0.6'], $hello($oak, $pine['server_id'], $ash['server_id'])->json('places'));
        $this->assertEquals([$this->self() => '100.64.0.2'], $hello($ash)->json('places'));
    }

    public function test_this_box_proves_its_place_only_while_it_has_one(): void
    {
        $nonce = str_repeat('0a', 16);
        $oak = $this->box('Oak');
        $this->follows($oak);
        $this->fromBox($oak, ['type' => 'prove', 'nonce' => $nonce])->assertStatus(409);
        $this->minute($oak);
        $this->fromBox($oak, ['type' => 'prove', 'nonce' => "x\n"])->assertStatus(422);
        $proof = $this->fromBox($oak, ['type' => 'prove', 'nonce' => $nonce])->assertOk()->json('proof');
        $this->assertTrue(InstanceIdentityService::verify(app(InstanceIdentityService::class)->publicKey(), PrivatePath::proofText($nonce, $this->self(), $oak['server_id'], self::ME, $this->key('a')), $proof));
    }

    // ── The home box that comes in through a linked box ──────────────────────────────────────

    public function test_a_home_box_comes_in_through_a_linked_box(): void
    {
        [$oak, $op] = $this->onNetwork();
        $act = fn (array $d) => $this->actingAs($op)->postJson('/node/network/act', $d);
        $act(['act' => 'enter', 'node' => $oak['server_id']])->assertStatus(422); // no name with a certificate
        $this->certificate('elm.example.test', 'deep.elm.example.test');
        $act(['act' => 'enter', 'node' => $oak['server_id']])->assertStatus(422); // Oak lets nobody in
        $private = 'http://'.self::OAK.':7480';
        $this->others[$private] = ['way' => ['state' => 'open', 'host' => 'oak.example.test', 'port' => 443], 'entry' => ['state' => 'not_on_network'], 'entry_end' => ['state' => 'ended']] + $this->others[$private];
        $act(['act' => 'enter', 'node' => $oak['server_id']])->assertOk()->assertJsonPath('entry.way.state', 'asked');
        // The streams arrive on a port of their own with the address of the visitor in front.
        $this->assertStringContainsString("listen 7482 ssl proxy_protocol;\n", (string) file_get_contents($this->dir.'/tls/conf/sites.conf'));
        $this->sent = [];
        $this->minute($oak);
        $bodies = array_column($this->sent, 1);
        $this->assertSame($oak['server_id'], $bodies[array_search('hello', array_column($bodies, 'type'), true)]['way_in'], 'the meeting point hears it at once');
        $this->assertSame(['elm.example.test'], $bodies[array_search('entry', array_column($bodies, 'type'), true)]['names']);
        $this->assertSame('not_on_network', $this->row()->way_state);

        $this->others[$private]['entry'] = ['state' => 'carried', 'host' => 'oak.example.test', 'port' => 8444];
        $this->minute($oak);
        $entry = $this->getJson('/node/network/data')->json('entry');
        // This box may not change the record, so the page shows it.
        $this->assertSame(['on', 'copy', ['https://elm.example.test:8444'], [['type' => 'CNAME', 'host' => 'elm.example.test', 'value' => 'oak.example.test']]],
            [$entry['way']['state'], $entry['way']['dns'], $entry['way']['urls'], $entry['way']['records']]);

        $act(['act' => 'enter_stop'])->assertOk()->assertJsonPath('entry.way', null);
        $this->assertStringNotContainsString('7482', (string) file_get_contents($this->dir.'/tls/conf/sites.conf'));
        $this->assertContains([$private, ['type' => 'entry_end']], $this->sent);
    }

    public function test_the_ways_in_are_offered_with_the_nearest_first_and_a_bad_answer_is_no_way(): void
    {
        [$oak] = $this->onNetwork();
        $pine = $this->box('Pine');
        $ash = $this->box('Ash');
        $open = ['state' => 'open', 'host' => 'oak.example.test', 'port' => 443];
        $this->others['http://'.self::OAK.':7480']['way'] = $open;
        $this->others[$pine['url']]['way'] = ['host' => 'pine.example.test'] + $open;
        $this->others[$ash['url']]['way'] = ['host' => '192.168.1.4'] + $open;
        // The public directory knows how far they are: Pine is nearer. Fir is near and not linked yet.
        $fir = (string) Str::uuid();
        \Illuminate\Support\Facades\Cache::put('private-network-near', [['id' => $fir, 'name' => 'fir.example.test', 'url' => 'https://fir.example.test', 'km' => 1.0],
            ['id' => $pine['server_id'], 'name' => 'pine.example.test', 'url' => $pine['url'], 'km' => 4.0], ['id' => $oak['server_id'], 'name' => 'oak.example.test', 'url' => $oak['url'], 'km' => 90.0]], 86400);
        $this->travel(61)->minutes();
        $this->minute($oak);
        $entry = $this->getJson('/node/network/data')->json('entry');
        $this->assertSame([['Pine box', 4], ['Oak box', 90]], array_map(fn ($d) => [$d['name'], (int) $d['km']], $entry['doors']));
        $this->assertSame([$fir], array_column($entry['near'], 'id'));
        $this->assertTrue($entry['needed']);
    }

    public function test_the_assistant_and_the_guide_open_the_same_way_in(): void
    {
        [$oak, $op] = $this->onNetwork();
        $pine = $this->box('Pine');
        $me = (string) $op->id;
        $tools = app(PrivateNetworkTools::class);
        $guide = fn (string $id) => app(PrivateNetworkGuide::class)->run($id, \App\Services\Flows\FlowHolder::person($op), []);
        $this->certificate('elm.example.test');
        $this->assertNotNull($tools->missing($me, 'pvn_enter', []), 'no box lets this one in yet');
        $this->assertSame('refused', $guide('net.enter')['status']);
        $this->assertSame(['pn_door_none'], array_column($guide('net.doors')['lines'], 'key'));

        $open = ['state' => 'open', 'host' => 'oak.example.test', 'port' => 443];
        $private = 'http://'.self::OAK.':7480';
        $this->others[$private] = ['way' => $open, 'entry' => ['state' => 'carried', 'host' => 'oak.example.test', 'port' => 443], 'entry_end' => ['state' => 'ended']] + $this->others[$private];
        $this->others[$pine['url']]['way'] = ['host' => 'pine.example.test'] + $open;
        \Illuminate\Support\Facades\Cache::put('private-network-near', [['id' => $pine['server_id'], 'name' => 'pine.example.test', 'url' => $pine['url'], 'km' => 4.0]], 86400);
        $this->travel(61)->minutes();
        $this->minute($oak);
        $this->assertSame([['pn_door_first', 'Pine box'], ['pn_door_more', 'Oak box']], array_map(fn ($l) => [$l['key'], $l['args']['name']], $guide('net.doors')['lines']));

        // The name that is said wins over the distance.
        $this->assertNull($tools->missing($me, 'pvn_enter', ['text' => 'come in through the oak box']));
        $tools->run($me, 'pvn_enter', ['text' => 'come in through the oak box']);
        $this->assertSame($oak['server_id'], $this->row()->way_server_id);
        $this->assertStringContainsString('The way in through Oak box is not open now.', $tools->run($me, 'pvn_state', [])['text']);
        $this->minute($oak);
        $this->assertStringContainsString('Visitors come in through Oak box.', $tools->run($me, 'pvn_state', [])['text']);
        $this->assertContains('pn_door_now', array_column($guide('net.state')['lines'], 'key'));
        $tools->run($me, 'pvn_enter_stop', []);
        $this->assertNull($this->row()->way_server_id);

        // With no name the nearest one is asked, by the guide and by the assistant.
        $this->assertSame('accepted', $guide('net.enter')['status']);
        $this->assertSame($pine['server_id'], $this->row()->way_server_id);
        $tools->run($me, 'pvn_enter_stop', []);
        $tools->run($me, 'pvn_enter', []);
        $this->assertSame($pine['server_id'], $this->row()->way_server_id);
    }

    public function test_the_assistant_lets_boxes_in_and_a_named_box_never_turns_the_whole_switch(): void
    {
        [$oak, $op] = $this->carrying();
        $me = (string) $op->id;
        $tools = app(PrivateNetworkTools::class);
        $this->assertNotNull($tools->missing($me, 'pvn_carry', []));
        $stop = ['state' => 'off', 'text' => 'stop the way in of the oak box'];
        $tools->run($me, 'pvn_carry', $stop);
        $this->assertTrue((bool) $this->row()->carries, 'Oak does not come in yet, and the others stay');
        $this->fromBox($oak, ['type' => 'entry', 'names' => ['home.oak.example.test']])->assertJsonPath('state', 'carried');
        $this->assertStringContainsString('These boxes come in through this one: Oak box.', $tools->run($me, 'pvn_state', [])['text']);
        $tools->run($me, 'pvn_carry', $stop);
        $this->assertSame([true, []], [(bool) $this->row()->carries, $this->files()[0]]);
        $tools->run($me, 'pvn_carry', ['state' => 'on', 'text' => 'let the oak box in again']);
        $this->assertCount(1, $this->files()[0]);
        $tools->run($me, 'pvn_carry', ['state' => 'off']);
        $this->assertFalse((bool) $this->row()->carries);
        foreach (['Do not let linked boxes in through this box' => 'off', 'Do not allow it' => 'off', 'Let linked boxes in through this box' => 'on', 'Stop the way in of the box' => 'off'] as $words => $state) {
            $this->assertSame(['state' => $state], PrivateNetworkTools::carryWords($words), $words);
        }
    }

    // ── The box that carries ─────────────────────────────────────────────────────────────────

    /** This box is on the network of Oak, has a public address, and lets linked boxes in. */
    private function carrying(): array
    {
        config(['private_network.public_hostname' => 'elm.example.test']);
        [$oak, $op] = $this->onNetwork();
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'carry', 'on' => true])->assertOk()->assertJsonPath('entry.carries', true)->assertJsonPath('entry.port', 8444);

        return [$oak, $op];
    }

    private function files(): array
    {
        return [json_decode((string) file_get_contents($this->dir.'/entry/ways.json'), true)['ways'], (string) file_get_contents($this->dir.'/entry/pass.cfg')];
    }

    public function test_a_box_carries_a_linked_box_by_its_name_and_cannot_open_the_stream(): void
    {
        [$oak, $op] = $this->onNetwork();
        $ask = fn (array $names) => $this->fromBox($oak, ['type' => 'entry', 'names' => $names]);
        // The switch is off. A box that nobody reaches from outside cannot switch it on.
        $ask(['home.oak.example.test'])->assertOk()->assertJsonPath('state', 'closed');
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'carry', 'on' => true])->assertStatus(422);

        [$oak, $op] = $this->fresh(fn () => $this->carrying());
        $ask = fn (array $names) => $this->fromBox($oak, ['type' => 'entry', 'names' => $names]);
        $this->fromBox($oak, ['type' => 'way'])->assertOk()->assertExactJson(['state' => 'open', 'host' => 'elm.example.test', 'port' => 8444]);
        $ask(['home.oak.example.test'])->assertOk()->assertJsonPath('state', 'carried');
        [$ways, $pass] = $this->files();
        $this->assertSame([['port' => 20001, 'to' => self::OAK.':7481']], $ways);
        $this->assertStringContainsString("    use_backend box_1 if { req.ssl_sni -i home.oak.example.test }\n", $pass);
        $this->assertStringContainsString('    server box_1 entry-way:20001 send-proxy-v2', $pass);
        // It reads a name and holds no certificate and no key.
        $this->assertDoesNotMatchRegularExpression('/\bcrt\b|\.pem|\.key|ssl_fc|bind .* ssl/', $pass);
        // On a public box its own front has port 443, so nothing of this box is behind this port.
        $this->assertStringContainsString("backend own_tls\n    tcp-request content reject\n", $pass);
        $this->assertContains('entry', DB::table('node_bundle_requests')->where('action', 'start')->pluck('program')->all());

        // The owner stops it. The other box hears that, and cannot come back by itself.
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'carry_box', 'node' => $oak['server_id'], 'on' => false])->assertOk()->assertJsonPath('entry.carried.0.allowed', false);
        $this->assertSame([], $this->files()[0]);
        $ask(['home.oak.example.test'])->assertJsonPath('state', 'refused');
        $this->fromBox($oak, ['type' => 'entry_end'])->assertOk();
        $ask(['home.oak.example.test'])->assertJsonPath('state', 'refused');
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'carry_box', 'node' => $oak['server_id'], 'on' => true])->assertOk();
        $this->assertCount(1, $this->files()[0]);

        // The link ends: the way in ends with it.
        $this->unlink($oak);
        $this->tick();
        $this->assertSame([], $this->files()[0]);
        $this->assertSame(0, DB::table(EntryNode::TABLE)->count());
    }

    /** Starts the box again from the beginning. */
    private function fresh(\Closure $then): array
    {
        $this->tearDown();
        $this->setUp();

        return $then();
    }

    public function test_a_linked_box_cannot_take_a_name_of_this_box_or_of_another_one(): void
    {
        $this->certificate('elm.example.test');
        [$oak] = $this->carrying();
        $ask = fn (array $names) => $this->fromBox($oak, ['type' => 'entry', 'names' => $names]);
        foreach (['elm.example.test', 'shop.elm.example.test', 'example.test'] as $name) {
            $ask(['home.oak.example.test', $name])->assertOk()->assertJsonPath('state', 'name_taken');
        }
        DB::table(EntryNode::TABLE)->insert(['id' => (string) Str::uuid(), 'server_id' => $fir = (string) Str::uuid(), 'names' => '["fir.example.org"]', 'port' => 20001, 'status' => 'active', 'asked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['fir.example.org', 'a.fir.example.org', 'example.org'] as $name) {
            $ask([$name])->assertJsonPath('state', 'name_taken');
        }
        foreach ([[], ['no name'], ["a.example.org\n use_backend x"], ['*.example.org'], [['a']], array_fill(0, 21, 'a.example.org') + [21 => 'b.example.org']] as $i => $bad) {
            $r = $ask($bad);
            $i === 5 ? $r->assertOk() : $r->assertStatus(422);
        }
        $this->assertStringNotContainsString('use_backend x', $this->files()[1]);
        $this->assertSame([$fir, $oak['server_id']], DB::table(EntryNode::TABLE)->orderBy('port')->pluck('server_id')->all());
        // A box with no link gets no answer about the way in.
        $this->fromBox($this->box('Ash', false), ['type' => 'way'])->assertForbidden();
    }

    public function test_a_name_this_box_takes_later_is_not_passed_on_any_more(): void
    {
        $this->certificate('elm.example.test');
        [$oak] = $this->carrying();
        $ask = fn () => $this->fromBox($oak, ['type' => 'entry', 'names' => ['home.oak.example.test', 'club.example.org']])->assertOk()->json('state');
        $this->assertSame('carried', $ask());
        $this->minute($oak);
        $this->assertStringContainsString('-i club.example.org }', $this->files()[1]);
        // The owner of this box puts a site on that name. The linked box never asks again.
        $this->certificate('elm.example.test', 'club.example.org');
        $this->minute($oak);
        $this->assertStringNotContainsString('club.example.org', $this->files()[1]);
        $this->assertStringContainsString('-i home.oak.example.test }', $this->files()[1]);
        $this->assertSame('name_taken', $ask());
        $this->assertStringNotContainsString('club.example.org', $this->files()[1]);
    }

    public function test_an_entry_is_answered_also_when_its_files_cannot_be_written_now(): void
    {
        [$oak] = $this->carrying();
        \Illuminate\Support\Facades\File::deleteDirectory($this->dir.'/entry');
        file_put_contents($this->dir.'/entry', 'not a folder');
        $this->fromBox($oak, ['type' => 'entry', 'names' => ['home.oak.example.test']])->assertOk()->assertJsonPath('state', 'carried');
        unlink($this->dir.'/entry');
        $this->minute($oak);
        $this->assertStringContainsString('home.oak.example.test', $this->files()[1]);
    }

    public function test_the_rules_open_the_entry_port_for_the_chosen_pair_only(): void
    {
        [$a, $b, $c] = array_map(fn ($i) => "0000000$i-0000-4000-8000-000000000000", [1, 2, 3]);
        $links = [$a => [$b, $c], $b => [$a], $c => []];
        $p = NetworkPolicy::build($links, [], [$a => $b]);
        $this->assertSame(['src' => ["tag:n-$b"], 'dst' => ["tag:n-$a"], 'ip' => ['tcp:7481']], end($p['grants']));
        $this->assertCount(3, $p['grants']);
        // Not for a box that does not say that it is linked, not for itself, and not for an unknown one.
        $this->assertCount(2, NetworkPolicy::build($links, [], [$a => $c, $b => $b, $c => 'ffffffff-0000-4000-8000-000000000000'])['grants']);

        $this->serving();
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'way_in' => $this->self()])->assertOk();
        $this->tick();
        $this->assertStringContainsString('"dst":["'.NetworkPolicy::tag($oak['server_id']).'"],"ip":["tcp:7481"]', (string) $this->policy);
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'way_in' => null])->assertOk();
        $this->tick();
        $this->assertStringNotContainsString('tcp:7481', (string) $this->policy);
    }

    public function test_a_box_before_its_database_update_works_as_before(): void
    {
        $oak = $this->box('Oak');
        Schema::drop('node_network_entries');
        $this->refreshApplicationReady();
        $this->follows($oak);
        $this->client('on', $oak['meeting'], self::ME);
        $this->tick();
        $this->others[$oak['url']]['sample'] = ['state' => 'https'];
        $this->assertSame([[$oak['url']], ['state' => 'https']], $this->send($oak));
        $this->fromBox($oak, ['type' => 'way'])->assertOk()->assertJsonPath('state', 'closed');
        $this->getJson('/node/network/data')->assertOk()->assertJsonPath('entry.ready', false);
    }

    /** The class keeps a yes for each application. The next question asks the database again. */
    private function refreshApplicationReady(): void
    {
        (new \ReflectionProperty(PrivatePath::class, 'ready'))->setValue(null, null);
    }

    public function test_the_guard_of_the_home_box_passes_the_address_of_the_visitor_and_opens_nothing_else(): void
    {
        $pass = str_replace("\r", '', (string) file_get_contents(base_path('docker/private-net/pass.cfg')));
        $this->assertStringContainsString("bind 127.0.0.1:7481 accept-proxy\n", $pass);
        $this->assertStringContainsString('server own tlsproxy:7482 send-proxy-v2', $pass);
        // The whole list: signed messages, the visitors, and the two web ports of the household's devices. All inside the client.
        preg_match_all('/^ +bind (\S+)/m', $pass, $binds);
        $this->assertSame(['127.0.0.1:7480', '127.0.0.1:7481', '127.0.0.1:443', '127.0.0.1:80'], $binds[1]);
        // The memory limit of the guard is 64 MB. Without a ceiling HAProxy takes 60 MB of it before the first message.
        $this->assertMatchesRegularExpression('/^global\n(?: +.*\n)*? +maxconn 500\n/m', $pass);
        // A visitor from another home network is not taken for somebody at this home.
        $front = str_replace("\r", '', (string) file_get_contents(base_path('docker/nginx/tls-proxy.conf')));
        $this->assertStringContainsString("    192.168.0.0/16 1;\n", $front);
        $this->assertStringContainsString("    \"7482:1\" 100.64.0.1;\n", $front);
    }

    public function test_a_relay_box_carries_both_kinds_on_one_port(): void
    {
        $lines = implode("\n", RelayPlan::streams('relayed_public', ['a.example.org' => '10.88.0.2:443', 'b.example.org' => 'entry-way:20001'], ['entry-way:20001' => 800]));
        $this->assertStringContainsString("    server box_1 10.88.0.2:443\n", $lines);
        $this->assertStringContainsString('    filter bwlim-in up limit 100000 key int(1)', $lines);
        $this->assertStringEndsWith('    server box_2 entry-way:20001 send-proxy-v2 resolvers box resolve-prefer ipv4 init-addr last,libc,none', $lines);
    }

    public function test_the_list_of_names_has_the_second_port_only_when_streams_are_passed_on(): void
    {
        $this->certificate('elm.example.test');
        $this->assertStringNotContainsString('7482', app(TlsSites::class)->conf(app(TlsSites::class)->served()));
        $this->carrying();
        $conf = app(TlsSites::class)->conf(app(TlsSites::class)->served());
        $this->assertSame(1, substr_count($conf, 'listen 7482 ssl proxy_protocol;'));
        $this->assertNotNull(MeetingPoint::publicHostname());
    }
}
