<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Node\CommunityReads;
use App\Services\Node\NodeCapability;
use App\Services\Node\ReachDocument;
use App\Services\Node\RemoteRead;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0550 - what runs here and what comes from another node. The local answer wins when this
 * node serves a thing. A linked node is used when this node does not serve it. With no link the
 * answer is "not available". The read from another node is one signed GET that is bounded and
 * cached, and an answer that fails a check is refused.
 * Runs on the sqlite fixture connection. The other node is a key pair and a faked HTTP client.
 */
class NodeCapabilityTest extends TestCase
{
    /** The made-up nodes of the test, by server id: the secret key and what each answers. */
    private array $nodes = [];

    protected function setUp(): void
    {
        parent::setUp();
        // The page renders without a built front end.
        $this->withoutVite();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
        }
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
        // Stand-ins for the civic tables the community reads use.
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(4);
            $t->uuid('parent_id')->nullable();
            $t->bigInteger('population')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::dropIfExists('residency_confirmations');
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestampTz('confirmed_at')->nullable();
        });
        Schema::dropIfExists('public_records');
        Schema::create('public_records', function ($t) {
            $t->bigIncrements('seq');
            $t->uuid('id');
            $t->string('kind');
            $t->string('title');
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestampTz('published_at')->nullable();
        });
        foreach (['join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_17_150000_instance_settings_tree_name', '2026_12_17_170000_create_join_requests_and_peer_links'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Home box', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Saves the kits this node runs. The Individual kit is always on. */
    private function kits(array $hosted): void
    {
        DB::table('instance_settings')->update(['hosted_node_types' => json_encode(array_merge(['individual'], $hosted))]);
    }

    /** A place on this node, with one line in its public record. Returns its id. */
    private function place(string $name, ?string $parentId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'parent_id' => $parentId, 'population' => 1200, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('public_records')->insert(['id' => (string) Str::uuid(), 'kind' => 'act', 'title' => "An act of $name", 'jurisdiction_id' => $id, 'published_at' => now()]);

        return $id;
    }

    /**
     * A second node that this node trusts. `stores` is what its checked reach document listed.
     * `communities` is what it answers to a community list read.
     */
    private function otherNode(string $name, array $stores = ['community_record'], string $status = 'trust_established'): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = [
            'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'communities' => [['id' => (string) Str::uuid(), 'name' => "$name Town"]],
            // What a test changes in the signed answer, and the key it signs with instead of its own.
            'change' => [], 'sign_with' => null, 'padding' => 0,
        ];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => $status, 'relation' => 'sovereign',
            'metadata' => json_encode(['reach' => ['name' => Str::slug($name).'.earth', 'datastores' => $stores, 'addresses' => []]]),
            'created_at' => now(), 'updated_at' => now()]);

        return $this->nodes[$node['server_id']] = $node;
    }

    /** An approved link between this person and the other node. */
    private function link(User $by, array $node, string $kind = 'community', array $scopes = ['members']): void
    {
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(),
            'direction' => 'outgoing', 'kind' => $kind, 'target_label' => $node['name'], 'requester_user_id' => $by->id, 'requester_name' => $by->name,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode($scopes), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** Every made-up node answers a read at its own address with a signed answer. Any other address answers 404. */
    private function serveNodes(): void
    {
        Http::fake(function (OutgoingRequest $request) {
            foreach ($this->nodes as $node) {
                if (! str_starts_with($request->url(), $node['url'].RemoteRead::PATH)) {
                    continue;
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $what = (string) ($query['what'] ?? '');
                $data = $what === 'communities'
                    ? ['node' => $node['name'], 'communities' => $node['communities']]
                    : ['node' => $node['name'], 'community' => ['id' => (string) ($query['id'] ?? ''), 'name' => $node['name'].' Town'], 'parent' => 'Earth', 'population' => 900,
                        'records' => [['kind' => 'act', 'title' => 'A public act', 'published_at' => '2026-12-01 10:00:00']]];
                $payload = json_encode(array_merge([
                    'protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $node['server_id'],
                    'what' => $what, 'id' => $query['id'] ?? null, 'nonce' => $query['nonce'] ?? '', 'issued_at' => now()->timestamp, 'data' => $data,
                ], $node['change']), JSON_UNESCAPED_SLASHES);
                $signature = sodium_bin2base64(sodium_crypto_sign_detached($payload, $node['sign_with'] ?? $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

                return Http::response(['protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $node['server_id'],
                    'payload' => $payload, 'signature' => $signature, 'padding' => str_repeat('x', $node['padding'])], 200);
            }

            return Http::response('', 404);
        });
    }

    /** The other node asks this node for one read, with a signed GET. */
    private function fromNode(array $node, string $target): TestResponse
    {
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('GET', $target, $at, ''), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('GET', $target, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    public function test_the_local_answer_wins_when_this_node_serves_the_community_record(): void
    {
        // A node with no saved profile runs every kit, so it serves the community record itself.
        $ann = $this->person('ann@example.test');
        $elm = $this->place('Elm Town');
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'jurisdiction_id' => $elm, 'is_active' => true, 'depth' => 0, 'confirmed_at' => now()]);
        $this->link($ann, $this->otherNode('Oak'));
        $this->serveNodes();

        $capability = app(NodeCapability::class);
        $this->assertTrue($capability->servedHere('community_record'));
        $this->assertSame(NodeCapability::HERE, $capability->store('community_record', $ann)['state']);
        $this->assertSame(NodeCapability::HERE, $capability->feature('community_list', $ann)['state']);
        $this->assertContains('community_record', app(ReachDocument::class)->datastores());

        $answer = app(CommunityReads::class)->forPerson($ann);
        $this->assertSame('here', $answer['source']);
        $this->assertSame([['id' => $elm, 'name' => 'Elm Town', 'node' => null]], $answer['communities']);

        $summary = app(CommunityReads::class)->summaryFor($ann, $elm);
        $this->assertTrue($summary['ok']);
        $this->assertSame('Elm Town', $summary['summary']['community']['name']);
        $this->assertSame('An act of Elm Town', $summary['summary']['records'][0]['title']);

        // The linked node was never asked.
        Http::assertNothingSent();
    }

    public function test_a_linked_node_is_used_when_this_node_does_not_serve_it(): void
    {
        $this->kits([]);
        $ann = $this->person('ann@example.test');
        $oak = $this->otherNode('Oak');
        $this->link($ann, $oak);
        $this->serveNodes();

        $capability = app(NodeCapability::class);
        $this->assertFalse($capability->servedHere('community_record'));
        $this->assertNotContains('community_record', app(ReachDocument::class)->datastores());
        $where = $capability->feature('community_list', $ann);
        $this->assertSame(NodeCapability::LINKED, $where['state']);
        $this->assertSame($oak['server_id'], $where['nodes'][0]['server_id']);
        $this->assertTrue($where['readable']);
        // A feature with no read from another node says so.
        $this->assertFalse($capability->feature('civic_pages', $ann)['readable']);

        $list = $this->actingAs($ann)->getJson('/settings/runs-where/communities')->assertOk();
        $list->assertJsonPath('source', 'linked')->assertJsonPath('communities.0.name', 'Oak Town')
            ->assertJsonPath('communities.0.node.server_id', $oak['server_id'])->assertJsonPath('nodes.0.ok', true);

        $id = $oak['communities'][0]['id'];
        $this->getJson("/settings/runs-where/communities/$id?node={$oak['server_id']}")->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('source', 'linked')
            ->assertJsonPath('summary.community.name', 'Oak Town')->assertJsonPath('summary.records.0.title', 'A public act');

        // Each request to the other node was a signed GET. Nothing was posted.
        Http::assertSent(fn (OutgoingRequest $r) => $r->method() === 'GET' && $r->hasHeader('X-Federation-Signature'));
        Http::assertNotSent(fn (OutgoingRequest $r) => $r->method() !== 'GET');

        // The map for the page says the same.
        $map = $this->getJson('/settings/runs-where/data')->assertOk()->json();
        $row = collect($map['stores'])->firstWhere('id', 'community_record');
        $this->assertSame('linked', $row['state']);
        $this->assertSame($oak['server_id'], $map['nodes'][0]['server_id']);
        $this->assertTrue($map['nodes'][0]['known']);
    }

    public function test_with_no_link_the_answer_is_not_available(): void
    {
        $this->kits([]);
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        // Oak is trusted and serves communities, but only Bo holds a link to it.
        $oak = $this->otherNode('Oak');
        $this->link($bo, $oak);
        // Ann holds a link to a node this node no longer trusts, and to a node that serves no community.
        $this->link($ann, $this->otherNode('Ash', ['community_record'], 'departed'));
        $this->link($ann, $this->otherNode('Fir', ['calendar']));
        $this->serveNodes();

        $where = app(NodeCapability::class)->store('community_record', $ann);
        $this->assertSame(NodeCapability::NONE, $where['state']);
        $this->assertSame('kit_off', $where['why']);

        $answer = app(CommunityReads::class)->forPerson($ann);
        $this->assertSame('none', $answer['source']);
        $this->assertSame([], $answer['communities']);

        // A summary from a node the person is not linked to is refused before any request.
        $summary = app(CommunityReads::class)->summaryFor($ann, (string) Str::uuid(), $oak['server_id']);
        $this->assertFalse($summary['ok']);
        $this->assertSame('not_linked', $summary['reason']);
        $this->assertSame('not_served', app(CommunityReads::class)->summaryFor($ann, (string) Str::uuid())['reason']);

        // A store that is not public needs a link that allows the datastore scope.
        $this->kits(['community']);
        $cy = $this->person('cy@example.test');
        $elm = $this->otherNode('Elm', ['household_notes']);
        $this->link($cy, $elm, 'household', ['calendar']);
        $this->assertSame(NodeCapability::NONE, app(NodeCapability::class)->store('household_notes', $cy)['state']);
        $this->link($cy, $elm, 'household', ['datastore']);
        $this->assertSame(NodeCapability::LINKED, app(NodeCapability::class)->store('household_notes', $cy)['state']);

        // Only the reach document of Fir and Ash could have been asked for. No read was sent.
        Http::assertNotSent(fn (OutgoingRequest $r) => str_contains($r->url(), RemoteRead::PATH));
    }

    public function test_the_read_from_another_node_is_bounded_and_cached(): void
    {
        $this->kits([]);
        $oak = $this->otherNode('Oak');
        $many = [];
        for ($i = 0; $i < RemoteRead::MAX_ROWS + 30; $i++) {
            $many[] = ['id' => (string) Str::uuid(), 'name' => "Place $i", 'extra' => 'dropped'];
        }
        $this->nodes[$oak['server_id']]['communities'] = $many;
        $this->serveNodes();
        $remote = app(RemoteRead::class);

        $first = $remote->read($oak['server_id'], 'communities');
        $this->assertTrue($first['ok']);
        $this->assertFalse($first['cached']);
        // The list is cut at the row limit and only the known fields are kept.
        $this->assertCount(RemoteRead::MAX_ROWS, $first['data']['communities']);
        $this->assertSame(['id', 'name'], array_keys($first['data']['communities'][0]));

        // The same read again comes from the kept answer. The other node is asked once.
        $second = $remote->read($oak['server_id'], 'communities');
        $this->assertTrue($second['cached']);
        $this->assertSame($first['data'], $second['data']);
        Http::assertSentCount(1);

        // A read of a kind this node does not know, or with an id that is not an id, sends nothing.
        $this->assertSame('unknown_kind', $remote->read($oak['server_id'], 'people')['reason']);
        $this->assertSame('unknown_kind', $remote->read($oak['server_id'], 'community_summary', 'not-an-id')['reason']);
        // A node this node does not know is not asked.
        $this->assertSame('unknown_node', $remote->read((string) Str::uuid(), 'communities')['reason']);
        Http::assertSentCount(1);

        // An answer that is too large is refused. The failure is kept too, so the node is not asked again at once.
        $ash = $this->otherNode('Ash');
        $this->nodes[$ash['server_id']]['padding'] = 70000;
        $this->assertSame('too_large', $remote->read($ash['server_id'], 'communities')['reason']);
        $again = $remote->read($ash['server_id'], 'communities');
        $this->assertFalse($again['ok']);
        $this->assertTrue($again['cached']);
        Http::assertSentCount(2);
    }

    public function test_a_forged_answer_is_refused(): void
    {
        $this->kits([]);
        $ann = $this->person('ann@example.test');
        $remote = app(RemoteRead::class);
        $this->serveNodes();

        // Signed with a key that is not the key this node holds for Oak.
        $oak = $this->otherNode('Oak');
        $this->nodes[$oak['server_id']]['sign_with'] = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->link($ann, $oak);
        $forged = $remote->read($oak['server_id'], 'communities');
        $this->assertFalse($forged['ok']);
        $this->assertNull($forged['data']);
        $this->assertSame('signature', $forged['reason']);

        // The page shows no community from that answer and names the node that failed.
        $answer = app(CommunityReads::class)->forPerson($ann);
        $this->assertSame('linked', $answer['source']);
        $this->assertSame([], $answer['communities']);
        $this->assertFalse($answer['nodes'][0]['ok']);
        $this->assertSame('signature', $answer['nodes'][0]['reason']);

        // A real signature on an answer to another question is refused.
        $ash = $this->otherNode('Ash');
        $this->nodes[$ash['server_id']]['change'] = ['nonce' => 'an-old-answer-kept-by-someone'];
        $this->assertSame('mismatch', $remote->read($ash['server_id'], 'communities')['reason']);

        // A real signature on an answer that names another node is refused.
        $fir = $this->otherNode('Fir');
        $this->nodes[$fir['server_id']]['change'] = ['server_id' => (string) Str::uuid()];
        $this->assertSame('wrong_box', $remote->read($fir['server_id'], 'communities')['reason']);

        // A real signature on an old answer is refused.
        $yew = $this->otherNode('Yew');
        $this->nodes[$yew['server_id']]['change'] = ['issued_at' => now()->timestamp - 3600];
        $this->assertSame('stale', $remote->read($yew['server_id'], 'communities')['reason']);
    }

    public function test_this_node_answers_a_trusted_node_with_a_signed_public_answer(): void
    {
        $oak = $this->otherNode('Oak');
        $earth = $this->place('Earth');
        $elm = $this->place('Elm Town', $earth);
        $nonce = Str::random(32);

        $list = $this->fromNode($oak, RemoteRead::PATH."?what=communities&nonce=$nonce")->assertOk();
        $identity = app(InstanceIdentityService::class);
        $opened = app(RemoteRead::class)->open($list->json(), $identity->serverId(), $identity->publicKey(), 'communities', null, $nonce);
        $this->assertNull($opened['reason']);
        // The list holds the places at the top of this node's tree.
        $this->assertSame([['id' => $earth, 'name' => 'Earth']], $opened['data']['communities']);
        $this->assertSame('Home box', $opened['data']['node']);

        $one = $this->fromNode($oak, RemoteRead::PATH."?what=community_summary&nonce=$nonce&id=$elm")->assertOk();
        $opened = app(RemoteRead::class)->open($one->json(), $identity->serverId(), $identity->publicKey(), 'community_summary', $elm, $nonce);
        $this->assertSame('Elm Town', $opened['data']['community']['name']);
        $this->assertSame('Earth', $opened['data']['parent']);
        $this->assertSame(1200, $opened['data']['population']);
        $this->assertSame('An act of Elm Town', $opened['data']['records'][0]['title']);

        // A place this node does not have, and a kind it does not know.
        $missing = (string) Str::uuid();
        $this->fromNode($oak, RemoteRead::PATH."?what=community_summary&nonce=$nonce&id=$missing")->assertNotFound();
        $this->fromNode($oak, RemoteRead::PATH."?what=people&nonce=$nonce")->assertStatus(422);

        // A request with no signature is refused.
        $this->getJson(RemoteRead::PATH."?what=communities&nonce=$nonce")->assertUnauthorized();
    }

    public function test_a_node_that_does_not_host_a_community_answers_that_it_does_not_serve_it(): void
    {
        $this->kits([]);
        $oak = $this->otherNode('Oak');
        $this->place('Earth');

        $this->fromNode($oak, RemoteRead::PATH.'?what=communities&nonce='.Str::random(32))
            ->assertNotFound()->assertJsonPath('state', 'not_served');
    }

    public function test_every_signed_in_person_opens_the_page_and_a_guest_does_not(): void
    {
        $this->get('/settings/runs-where')->assertRedirect();
        $this->getJson('/settings/runs-where/data')->assertUnauthorized();
        $this->getJson('/settings/runs-where/communities')->assertUnauthorized();

        $this->kits(['household']);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->get('/settings/runs-where')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/RunsWhere')
            ->where('is_operator', false)
            ->has('map.features', count(NodeCapability::FEATURES))
            ->where('map.features.0.id', 'community_list')->where('map.features.0.state', 'none')->where('map.features.0.why', 'kit_off')
            ->where('map.features.4.id', 'household_pages')->where('map.features.4.state', 'here')
            ->where('map.nodes', []));

        // A store that no box runs yet says so.
        $map = $this->getJson('/settings/runs-where/data')->assertOk()->json();
        $files = collect($map['stores'])->firstWhere('id', 'files');
        $this->assertSame('none', $files['state']);
        $this->assertSame('not_built', $files['why']);
        $calendar = collect($map['stores'])->firstWhere('id', 'calendar');
        $this->assertSame('here', $calendar['state']);
    }
}
