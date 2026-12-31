<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Node\BoxResolver;
use App\Services\Node\ReachDocument;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * W-0500 - a client finds its nearest box.
 * The node serves a signed "where to reach me" document. The resolver walks an address chain from
 * the right through the documents of known peers, checks every signature, stops at the hop limit,
 * reuses fetched documents, and orders the boxes by nearness.
 * Runs on the sqlite fixture connection. Every outside request is faked.
 */
class NearestBoxTest extends TestCase
{
    private const CHAIN = 'rivers.meck.nc.usa.earth';

    /** The made-up boxes of the test, by tree name: id, keys, url, and the document each serves. */
    private array $boxes = [];

    /** When true, every made-up box answers with an error. */
    private bool $down = false;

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
        // The one settings row of the node, with the columns the node key and the node profile use.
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
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('federation_peers');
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
        (require base_path('database/migrations/2026_12_17_150000_instance_settings_tree_name.php'))->up();

        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(),
            'instance_name' => 'Test node',
            'federation_enabled' => true,
            'tree_name' => self::CHAIN,
            'setup_completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config(['cga.federation_self_url' => 'https://rivers.example.test']);
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function selfId(): string
    {
        return app(InstanceIdentityService::class)->serverId();
    }

    /** Makes a box with its own key. The key is `label`, so two boxes can carry one tree name. */
    private function box(string $label, string $name, array $stores = ['calendar', 'tasks']): array
    {
        $keypair = sodium_crypto_sign_keypair();

        return $this->boxes[$label] = [
            'label' => $label,
            'server_id' => (string) Str::uuid(),
            'name' => $name,
            'url' => "https://{$label}.example.test",
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($keypair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'secret' => sodium_crypto_sign_secretkey($keypair),
            'stores' => $stores,
            'lists' => [],
            'document' => [],
            'sign_with' => null,
        ];
    }

    /** This node holds a key for the box and trusts it. */
    private function pin(string $label, string $status = FederationPeer::STATUS_TRUST_ESTABLISHED): void
    {
        $box = $this->boxes[$label];
        DB::table('federation_peers')->insert([
            'id' => (string) Str::uuid(),
            'server_id' => $box['server_id'],
            'name' => $label,
            'url' => $box['url'],
            'public_key' => $box['public'],
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** How one box lists another in its document. */
    private function listing(string $label): array
    {
        $box = $this->boxes[$label];

        return ['server_id' => $box['server_id'], 'name' => $box['name'], 'public_key' => $box['public'], 'addresses' => [['transport' => 'https', 'url' => $box['url']]], 'datastores' => $box['stores']];
    }

    /** The signed document a box serves. `document` changes fields. `sign_with` signs with another key. */
    private function envelope(array $box): array
    {
        $document = array_merge([
            'protocol' => ReachDocument::PROTOCOL,
            'version' => ReachDocument::VERSION,
            'server_id' => $box['server_id'],
            'public_key' => $box['public'],
            'name' => $box['name'],
            'addresses' => [['transport' => 'https', 'url' => $box['url']]],
            'datastores' => $box['stores'],
            'peers' => array_map(fn (string $label) => $this->listing($label), $box['lists']),
            'issued_at' => now()->timestamp,
            'expires_at' => now()->timestamp + 3600,
        ], $box['document']);
        $payload = json_encode($document, JSON_UNESCAPED_SLASHES);
        $signature = sodium_bin2base64(sodium_crypto_sign_detached($payload, $box['sign_with'] ?? $box['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return ['protocol' => ReachDocument::PROTOCOL, 'version' => ReachDocument::VERSION, 'server_id' => $box['server_id'], 'payload' => $payload, 'signature' => $signature];
    }

    /**
     * Every made-up box answers at its own address. Any other address answers 404.
     * Http::fake keeps the first answer it gets, so a test fakes once and changes the boxes after that.
     */
    private function serve(): void
    {
        Http::fake(function ($request) {
            if ($this->down) {
                return Http::response('', 503);
            }
            foreach ($this->boxes as $box) {
                if (str_starts_with($request->url(), $box['url'].'/')) {
                    return Http::response($this->envelope($box), 200);
                }
            }

            return Http::response('', 404);
        });
    }

    /**
     * The tree of the test: earth > usa > nc > meck > the household mesh (this node and a second
     * box). Only earth is pinned. Earth also lists mars, which is not on the chain.
     */
    private function tree(): void
    {
        $this->box('earth', 'earth');
        $this->box('usa', 'usa.earth');
        $this->box('nc', 'nc.usa.earth', ['community_record']);
        $this->box('meck', 'meck.nc.usa.earth');
        $this->box('second', self::CHAIN);
        $this->box('mars', 'mars');
        $this->boxes['earth']['lists'] = ['usa', 'mars'];
        $this->boxes['usa']['lists'] = ['nc'];
        $this->boxes['nc']['lists'] = ['meck'];
        $this->boxes['meck']['lists'] = ['second'];
        $this->pin('earth');
        $this->serve();
    }

    private function names(array $result): array
    {
        return array_map(fn (array $b) => $b['tier'].':'.$b['name'], $result['boxes']);
    }

    public function test_the_node_serves_a_signed_document_and_hides_it_when_federation_is_off(): void
    {
        $this->box('second', self::CHAIN);
        $this->box('far', 'far.mars', ['inbox']);
        $this->box('other', 'other.mars', ['never_offered_here']);
        foreach (['second', 'far', 'other'] as $label) {
            $this->pin($label);
        }
        $this->serve();
        // The node reads each trusted peer once and keeps what it said.
        $this->assertSame(['read' => 3, 'refused' => 0], app(BoxResolver::class)->refreshPeers());

        $envelope = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->json();
        $identity = app(InstanceIdentityService::class);
        $this->assertSame(ReachDocument::PROTOCOL, $envelope['protocol']);
        $this->assertTrue(InstanceIdentityService::verify($identity->publicKey(), $envelope['payload'], $envelope['signature']));
        $this->assertFalse(InstanceIdentityService::verify($identity->publicKey(), $envelope['payload'].' ', $envelope['signature']));

        $document = json_decode($envelope['payload'], true);
        $this->assertSame($identity->serverId(), $document['server_id']);
        $this->assertSame(self::CHAIN, $document['name']);
        $this->assertSame([['transport' => 'https', 'url' => 'https://rivers.example.test']], $document['addresses']);
        $this->assertContains('calendar', $document['datastores']);
        $this->assertGreaterThan(now()->timestamp, $document['expires_at']);
        // A peer is listed when it offers one of the same datastores or sits on the same branch of the tree.
        $listed = array_column($document['peers'], 'name');
        sort($listed);
        $this->assertSame(['far.mars', self::CHAIN], $listed);
        $this->assertStringNotContainsString('private', strtolower($envelope['payload']));

        DB::table('instance_settings')->update(['federation_enabled' => false]);
        $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertNotFound();
    }

    public function test_an_address_is_read_from_the_right(): void
    {
        $parsed = BoxResolver::parse(' Alex+Work@Rivers.Meck.NC.usa.earth.worldofstatecraft.org ');
        $this->assertSame('Alex', $parsed['person']);
        $this->assertSame(['Work'], $parsed['subprofiles']);
        $this->assertSame(self::CHAIN, $parsed['chain']);
        $this->assertSame(['rivers', 'meck', 'nc', 'usa', 'earth'], $parsed['labels']);
        $this->assertSame('earth', BoxResolver::parse('@earth')['chain']);
        $this->assertNull(BoxResolver::parse('@earth')['person']);

        foreach (['', 'alex@', 'alex@bad name.earth', 'alex@-x.earth', 'a@'.implode('.', array_fill(0, 13, 'x'))] as $bad) {
            try {
                BoxResolver::parse($bad);
                $this->fail("The address [{$bad}] must be refused.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_walk_goes_from_the_right_and_orders_the_boxes_by_nearness(): void
    {
        $this->tree();
        $result = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);

        $this->assertSame([
            'this_box:'.self::CHAIN,
            'home:'.self::CHAIN,
            'tree:meck.nc.usa.earth',
            'tree:nc.usa.earth',
            'tree:usa.earth',
            'tree:earth',
        ], $this->names($result));
        $this->assertSame($this->selfId(), $result['boxes'][0]['server_id']);
        $this->assertSame($this->boxes['second']['server_id'], $result['boxes'][1]['server_id']);
        $this->assertSame('https://second.example.test', $result['boxes'][1]['url']);
        $this->assertSame(5, $result['hops']);
        $this->assertNull($result['stopped']);
        $this->assertSame([], $result['refused']);
        $this->assertSame('alex', $result['address']['person']);

        // Earth is checked with the pinned key. The boxes below it are checked with the key the box above gave.
        $byName = array_column($result['boxes'], null, 'name');
        $this->assertSame('pinned', $byName['earth']['trust']);
        $this->assertSame('delegated', $byName['usa.earth']['trust']);
        $this->assertTrue($byName['usa.earth']['vouched']);

        // The walk asks the boxes on the chain, the right end first. Mars is never asked.
        $asked = [];
        Http::assertSent(function ($request) use (&$asked) {
            $asked[] = parse_url($request->url(), PHP_URL_HOST);

            return true;
        });
        $this->assertSame(['earth.example.test', 'usa.example.test', 'nc.example.test', 'meck.example.test', 'second.example.test'], $asked);
        Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization') || $request->hasHeader('Cookie'));

        // With a datastore, only the boxes that offer it are returned.
        $calendar = app(BoxResolver::class)->resolve('alex@'.self::CHAIN, 'calendar');
        $this->assertNotContains('tree:nc.usa.earth', $this->names($calendar));
        $this->assertCount(5, $calendar['boxes']);

        // What the pinned peer said is kept on its row.
        $peer = FederationPeer::query()->where('server_id', $this->boxes['earth']['server_id'])->firstOrFail();
        $this->assertSame('earth', $peer->metadata['reach']['name']);

        // An address on another branch shares only the places above the split.
        $this->assertSame(['tree:usa.earth', 'tree:earth'], $this->names(app(BoxResolver::class)->resolve('maria@wake.ga.usa.earth')));
    }

    public function test_a_document_with_a_wrong_signature_is_refused(): void
    {
        $this->tree();
        // Earth's document is signed with a key that is not the pinned key.
        $this->boxes['earth']['sign_with'] = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

        $result = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);
        $this->assertSame(['this_box:'.self::CHAIN], $this->names($result));
        $this->assertSame([['server_id' => $this->boxes['earth']['server_id'], 'reason' => 'signature']], $result['refused']);
        // Nothing the refused document listed is followed.
        Http::assertSentCount(1);
        $peer = FederationPeer::query()->where('server_id', $this->boxes['earth']['server_id'])->firstOrFail();
        $this->assertNull($peer->metadata['reach'] ?? null);
    }

    public function test_a_document_is_refused_when_it_is_old_or_names_another_box_or_another_place(): void
    {
        $this->tree();
        // A box below earth signs correctly, but the document says another place than the one earth listed.
        $this->boxes['usa']['document'] = ['name' => 'earth'];
        $result = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);
        $this->assertSame(['this_box:'.self::CHAIN, 'tree:earth'], $this->names($result));
        $this->assertSame([['server_id' => $this->boxes['usa']['server_id'], 'reason' => 'name']], $result['refused']);

        // An old document is refused.
        Cache::flush();
        $this->boxes['usa']['document'] = [];
        $this->boxes['earth']['document'] = ['expires_at' => now()->timestamp - 5];
        $this->assertSame('expired', app(BoxResolver::class)->resolve('alex@'.self::CHAIN)['refused'][0]['reason']);

        // A document that carries another box id is refused.
        Cache::flush();
        $this->boxes['earth']['document'] = ['server_id' => (string) Str::uuid()];
        $this->assertSame('wrong_box', app(BoxResolver::class)->resolve('alex@'.self::CHAIN)['refused'][0]['reason']);

        // A box this node no longer trusts is not asked at all.
        Cache::flush();
        $this->boxes['earth']['document'] = [];
        DB::table('federation_peers')->update(['status' => FederationPeer::STATUS_DEPARTED]);
        $sent = Http::recorded()->count();
        $this->assertSame(['this_box:'.self::CHAIN], $this->names(app(BoxResolver::class)->resolve('alex@'.self::CHAIN)));
        $this->assertSame($sent, Http::recorded()->count());
    }

    public function test_a_listed_box_with_an_address_on_this_machine_or_network_is_not_asked(): void
    {
        $this->tree();
        // Earth lists the box below it at an address on the reader's own machine.
        $this->boxes['usa']['url'] = 'https://127.0.0.1';

        $result = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);
        $this->assertSame(['this_box:'.self::CHAIN, 'tree:earth'], $this->names($result));
        Http::assertSentCount(1);

        Cache::flush();
        $this->boxes['usa']['url'] = 'https://redis';
        $this->assertSame(['this_box:'.self::CHAIN, 'tree:earth'], $this->names(app(BoxResolver::class)->resolve('alex@'.self::CHAIN)));
        Http::assertSentCount(2);
    }

    public function test_the_walk_stops_at_the_hop_limit(): void
    {
        $this->tree();
        config(['cga.reach.hop_limit' => 2]);

        $result = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);
        $this->assertSame(2, $result['hops']);
        $this->assertSame('hops', $result['stopped']);
        $this->assertSame(['this_box:'.self::CHAIN, 'tree:usa.earth', 'tree:earth'], $this->names($result));
        Http::assertSentCount(2);

        // A setting above the hard limit is cut to the hard limit.
        config(['cga.reach.hop_limit' => 500]);
        Cache::flush();
        $this->assertLessThanOrEqual(BoxResolver::MAX_HOPS, app(BoxResolver::class)->resolve('alex@'.self::CHAIN)['hops']);
    }

    public function test_a_fetched_document_is_reused_from_the_cache(): void
    {
        $this->tree();
        $first = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);
        $second = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);

        $this->assertSame(5, $first['hops']);
        $this->assertSame(0, $second['hops']);
        $this->assertSame($this->names($first), $this->names($second));
        Http::assertSentCount(5);

        // A box that did not answer is not asked again at once.
        Cache::flush();
        $this->down = true;
        $down = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);
        $this->assertSame('unreachable', $down['refused'][0]['reason']);
        $again = app(BoxResolver::class)->resolve('alex@'.self::CHAIN);
        $this->assertSame(0, $again['hops']);
        $this->assertSame('unreachable', $again['refused'][0]['reason']);
    }

    public function test_a_signed_in_person_reads_their_boxes_and_only_the_operator_names_the_box(): void
    {
        $this->tree();
        $ann = $this->person('ann@example.test');
        $op = $this->person('op@example.test', true);

        $this->getJson('/settings/boxes/list')->assertUnauthorized();
        $this->actingAs($ann)->get('/settings/boxes', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('component', 'Personal/Boxes')->assertJsonPath('props.can_name', false);

        $list = $this->actingAs($ann)->getJson('/settings/boxes/list')->assertOk()->json();
        $this->assertSame(self::CHAIN, $list['chain']);
        $this->assertSame('this_box', $list['boxes'][0]['tier']);
        $this->assertSame('home', $list['boxes'][1]['tier']);
        $this->assertCount(6, $list['boxes']);
        $this->assertCount(5, $this->actingAs($ann)->getJson('/settings/boxes/list?store=calendar')->assertOk()->json('boxes'));

        $this->actingAs($ann)->getJson('/settings/boxes/find?address='.urlencode('maria@wake.ga.usa.earth'))->assertOk()->assertJsonPath('boxes.0.name', 'usa.earth');
        $this->actingAs($ann)->getJson('/settings/boxes/find?address='.urlencode('not an address@'))->assertStatus(422);

        // Reading is open to every signed-in person. Naming the box is the operator's act.
        $this->actingAs($ann)->postJson('/settings/boxes/name', ['name' => 'x.earth'])->assertForbidden();
        $this->actingAs($op)->postJson('/settings/boxes/name', ['name' => 'bad name'])->assertStatus(422);
        $this->actingAs($op)->postJson('/settings/boxes/name', ['name' => 'Lake.Meck.NC.usa.earth.'])->assertOk()->assertJsonPath('this_box.name', 'lake.meck.nc.usa.earth');
        $this->assertSame('lake.meck.nc.usa.earth', app(ReachDocument::class)->treeName());

        // A box with no name still gives the person this box.
        $this->actingAs($op)->postJson('/settings/boxes/name', ['name' => ''])->assertOk()->assertJsonPath('this_box.name', null);
        $bare = $this->actingAs($ann)->getJson('/settings/boxes/list')->assertOk()->json();
        $this->assertNull($bare['chain']);
        $this->assertCount(1, $bare['boxes']);
        $this->assertSame('this_box', $bare['boxes'][0]['tier']);
    }

    public function test_the_boxes_a_person_linked_as_their_own_are_on_the_list_with_no_place_in_the_tree(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        foreach (['peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                foreach (['kind', 'direction', 'status', 'requester_user_id', 'target_id', 'peer_server_id', 'peer_name'] as $c) {
                    $t->string($c)->nullable();
                }
                $t->boolean('own_box')->default(false);
                $t->timestampsTz();
            });
        }
        $n = 0;
        foreach ([['Kitchen', 'outgoing', $ann->id, 'active', true], ['Hall', 'incoming', $ann->id, 'active', true], ['Old', 'outgoing', $ann->id, 'revoked', true],
            ['Friend', 'outgoing', $ann->id, 'active', false], ['Other', 'incoming', $bo->id, 'active', true]] as [$name, $way, $who, $status, $own]) {
            $server = (string) Str::uuid();
            FederationPeer::query()->create(['id' => (string) Str::uuid(), 'server_id' => $server, 'name' => $name, 'url' => 'http://192.0.2.'.(++$n).':8080/', 'public_key' => 'k', 'status' => FederationPeer::STATUS_TRUST_ESTABLISHED]);
            DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'kind' => 'person', 'direction' => $way, 'status' => $status, 'own_box' => $own, 'peer_server_id' => $server, 'peer_name' => $name,
                'requester_user_id' => $way === 'outgoing' ? $who : null, 'target_id' => $way === 'incoming' ? $who : null, 'created_at' => now()->addSeconds($n)]);
        }
        $boxes = collect($this->actingAs($ann)->getJson('/settings/boxes/list')->assertOk()->json('boxes'));
        $this->assertSame('this_box', $boxes[0]['tier']);
        $this->assertEqualsCanonicalizing(['Kitchen', 'Hall'], $boxes->where('tier', 'home')->pluck('name')->all());
        $this->assertSame('http://192.0.2.1:8080', $boxes->firstWhere('name', 'Kitchen')['url']);
        Schema::drop('peer_links');
        Schema::drop('join_requests');
    }
}
