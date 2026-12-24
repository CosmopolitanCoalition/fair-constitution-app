<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Node\CopyMapFromNodeJob;
use App\Models\FoundationSyncCursor;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\FoundationDrainService;
use App\Services\Federation\FoundationServeService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Node\MapSourceCopy;
use App\Services\Node\MapSources;
use App\Services\Node\RemoteRead;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0610 - where the map data of a node comes from: this box first, then a linked node, then the
 * official public sources. The page shows the state of each source. A copy from a linked node is
 * recorded and runs in bounded steps only when the node operator asks for it.
 *
 * Runs on the sqlite fixture connection. The other nodes are key pairs and a faked HTTP client,
 * the same pattern as NodeCapabilityTest. A real copy between two machines is not run here.
 */
class MapSourcesTest extends TestCase
{
    /** The made-up nodes of the test, by server id. */
    private array $nodes = [];

    /** A folder this test makes for the map-data roots. */
    private ?string $root = null;

    protected function setUp(): void
    {
        parent::setUp();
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
            $t->timestampTz('map_accepted_at')->nullable();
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
        // A stand-in for the map table: only the columns the map state reads.
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->integer('adm_level')->default(1);
            $t->uuid('parent_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['join_link_events', 'peer_links', 'join_requests', 'map_source_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_17_150000_instance_settings_tree_name', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_120000_create_map_source_requests'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'New box', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // The map-data roots point at an empty folder of this test, never at the real /archive.
        $this->root = sys_get_temp_dir().'/msr-'.Str::random(8);
        @mkdir($this->root, 0775, true);
        config(['cga.map_sources.roots' => [$this->root]]);
        // W-0794: the baseline folder is a folder of this test too.
        config(['cga.baseline.dir' => $this->root.'/baseline']);
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        if ($this->root !== null && is_dir($this->root)) {
            $this->removeDir($this->root);
        }
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The planet row exists on every box. A country row means a map is loaded. */
    private function loadMap(): void
    {
        $earth = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $earth, 'name' => 'Earth', 'adm_level' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Country', 'adm_level' => 1, 'parent_id' => $earth, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A trusted node that serves the community record. `map` is what it answers about its map. */
    private function otherNode(string $name, bool $map = true): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = [
            'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'map' => $map, 'answers' => true,
        ];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign',
            'metadata' => json_encode(['reach' => ['name' => Str::slug($name).'.earth', 'datastores' => ['community_record'], 'addresses' => []]]),
            'created_at' => now(), 'updated_at' => now()]);

        return $this->nodes[$node['server_id']] = $node;
    }

    /** An approved link between this person and the other node. */
    private function link(User $by, array $node): void
    {
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(),
            'direction' => 'outgoing', 'kind' => 'community', 'target_label' => $node['name'], 'requester_user_id' => $by->id, 'requester_name' => $by->name,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode(['members']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** Every made-up node answers the map data read with a signed answer, unless it is set to stay silent. */
    private function serveNodes(): void
    {
        Http::fake(function (OutgoingRequest $request) {
            foreach ($this->nodes as $node) {
                if (! str_starts_with($request->url(), $node['url'].RemoteRead::PATH) || ! $node['answers']) {
                    continue;
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $payload = json_encode([
                    'protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $node['server_id'],
                    'what' => $query['what'] ?? '', 'id' => null, 'nonce' => $query['nonce'] ?? '', 'issued_at' => now()->timestamp,
                    'data' => ['node' => $node['name'], 'loaded' => $node['map'], 'accepted' => $node['map'], 'places_estimate' => $node['map'] ? 4200 : null,
                        'baseline_files' => $node['map'], 'manifest_sha256' => $node['map'] ? str_repeat('c', 64) : null, 'commit' => $node['map'] ? 'abcdef1' : null,
                        'serve_from' => $node['serve_from'] ?? []],
                ], JSON_UNESCAPED_SLASHES);
                $signature = sodium_bin2base64(sodium_crypto_sign_detached($payload, $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

                return Http::response(['protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $node['server_id'],
                    'payload' => $payload, 'signature' => $signature], 200);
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

    public function test_the_page_shows_the_three_sources_in_order_and_this_box_with_a_map(): void
    {
        Http::fake();
        $this->loadMap();
        DB::table('instance_settings')->update(['map_accepted_at' => now()]);
        $ann = $this->person('ann@example.test');
        // A guest reads nothing.
        $this->getJson('/settings/map-sources/data')->assertUnauthorized();
        $this->getJson('/settings/map-sources/linked')->assertUnauthorized();

        $this->actingAs($ann)->getJson('/settings/map-sources/data')->assertOk()
            ->assertJsonPath('order', ['here', 'linked', 'official'])
            ->assertJsonPath('here.state', 'present')
            ->assertJsonPath('here.loaded', true)
            ->assertJsonPath('can_copy', false)
            ->assertJsonPath('setup_open', false)
            ->assertJsonCount(3, 'official')
            ->assertJsonPath('official.0.id', 'geoboundaries')
            ->assertJsonPath('official.0.licence', 'CC BY 4.0')
            ->assertJsonPath('official.1.id', 'worldpop')
            ->assertJsonPath('official.1.licence', 'CC BY 4.0')
            ->assertJsonPath('official.2.id', 'openstreetmap')
            ->assertJsonPath('official.2.licence', 'ODbL');
        $this->assertNotNull(app(MapSources::class)->here()['accepted_at']);
        // The page asked no other node.
        Http::assertNothingSent();
    }

    public function test_this_box_with_no_map_and_with_map_files_only(): void
    {
        // The planet row alone is not a map.
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Earth', 'adm_level' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $ann = $this->person('ann@example.test');

        $this->actingAs($ann)->getJson('/settings/map-sources/data')->assertOk()
            ->assertJsonPath('here.state', 'absent')->assertJsonPath('here.loaded', false)
            ->assertJsonPath('here.files.boundaries', false)->assertJsonPath('here.places_estimate', null);

        // Map files in a folder this box reads, but nothing loaded.
        @mkdir($this->root.'/geoBoundaries_repo/releaseData/gbOpen', 0775, true);
        $this->getJson('/settings/map-sources/data')->assertOk()
            ->assertJsonPath('here.state', 'files')->assertJsonPath('here.files.boundaries', true)->assertJsonPath('here.files.population', false);

        // A box with no map table at all says absent and does not fail.
        Schema::dropIfExists('jurisdictions');
        $this->assertFalse(app(MapSources::class)->loaded());
    }

    public function test_a_linked_node_that_holds_the_map_is_found_through_the_capability_read(): void
    {
        $ann = $this->person('ann@example.test', true);
        $oak = $this->otherNode('Oak');
        $fir = $this->otherNode('Fir', false);
        $ash = $this->otherNode('Ash');
        $this->nodes[$ash['server_id']]['answers'] = false;
        $this->link($ann, $oak);
        $this->link($ann, $fir);
        $this->link($ann, $ash);
        // Bo is linked to nobody.
        $bo = $this->person('bo@example.test');
        $this->serveNodes();

        $nodes = collect($this->actingAs($ann)->getJson('/settings/map-sources/linked')->assertOk()->json('nodes'))->keyBy('name');
        $this->assertSame('holds', $nodes['Oak']['state']);
        $this->assertSame(4200, $nodes['Oak']['places_estimate']);
        $this->assertTrue($nodes['Oak']['accepted']);
        $this->assertSame('empty', $nodes['Fir']['state']);
        $this->assertSame('silent', $nodes['Ash']['state']);
        $this->assertSame('refused', $nodes['Ash']['reason']);

        // Every request to another node was a signed GET of the map data read.
        Http::assertSent(fn (OutgoingRequest $r) => $r->method() === 'GET' && str_contains($r->url(), 'what=map_data') && $r->hasHeader('X-Federation-Signature'));
        Http::assertNotSent(fn (OutgoingRequest $r) => $r->method() !== 'GET');

        $this->actingAs($bo)->getJson('/settings/map-sources/linked')->assertOk()->assertJsonPath('nodes', []);
    }

    public function test_the_linked_nodes_pass_through_the_baseline_files_and_the_holders_are_named_on(): void
    {
        $ann = $this->person('ann@example.test', true);
        $oak = $this->otherNode('Oak');
        $fir = $this->otherNode('Fir', false);
        $far = (string) Str::uuid();
        $this->nodes[$fir['server_id']]['serve_from'] = [['server_id' => $far, 'url' => 'https://far.example.test'], ['server_id' => 'bad', 'url' => 'x']];
        $this->link($ann, $oak);
        $this->link($ann, $fir);
        $this->serveNodes();

        $nodes = collect($this->actingAs($ann)->getJson('/settings/map-sources/linked')->assertOk()->json('nodes'))->keyBy('name');
        $this->assertTrue($nodes['Oak']['baseline_files']);
        $this->assertSame(str_repeat('c', 64), $nodes['Oak']['manifest_sha256']);
        $this->assertSame('abcdef1', $nodes['Oak']['commit']);
        $this->assertFalse($nodes['Fir']['baseline_files']);
        $this->assertSame([['server_id' => $far, 'url' => 'https://far.example.test']], $nodes['Fir']['serve_from']);

        // This node now names Oak to a node that asks it.
        // W-0793: with the sha256 of Oak's list, so the asking node can take the same files from any box.
        $this->assertSame([['server_id' => $oak['server_id'], 'url' => $oak['url'], 'manifest_sha256' => str_repeat('c', 64)]], app(MapSources::class)->serve()['serve_from']);
        $this->assertFalse(app(MapSources::class)->serve()['baseline_files']);

        // The page state carries the baseline state. Nothing was fetched.
        $this->getJson('/settings/map-sources/data')->assertOk()->assertJsonPath('baseline.state', 'absent');
    }

    public function test_this_node_answers_the_map_data_read_with_a_signed_public_answer(): void
    {
        $this->loadMap();
        $oak = $this->otherNode('Oak');
        $nonce = Str::random(32);

        $answer = $this->fromNode($oak, RemoteRead::PATH."?what=map_data&nonce=$nonce")->assertOk();
        $identity = app(InstanceIdentityService::class);
        $opened = app(RemoteRead::class)->open($answer->json(), $identity->serverId(), $identity->publicKey(), 'map_data', null, $nonce);
        $this->assertNull($opened['reason']);
        $this->assertTrue($opened['data']['loaded']);
        $this->assertFalse($opened['data']['accepted']);
        $this->assertSame('New box', $opened['data']['node']);

        // Unknown fields from another node are dropped, and a wrong type is not kept.
        $clean = MapSources::cleanAnswer(['loaded' => 'yes', 'accepted' => true, 'places_estimate' => -4, 'secret' => 'x']);
        $this->assertSame(['node' => null, 'loaded' => false, 'accepted' => true, 'places_estimate' => null,
            'baseline_files' => false, 'manifest_sha256' => null, 'commit' => null, 'serve_from' => []], $clean);
        // W-0794: a box with no baseline files says so, and names no other holder.
        $this->assertFalse($opened['data']['baseline_files']);
        $this->assertSame([], $opened['data']['serve_from']);
    }

    public function test_the_operator_asks_for_a_copy_and_it_is_recorded_and_queued(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $oak = $this->otherNode('Oak');
        $fir = $this->otherNode('Fir', false);
        $this->link($op, $oak);
        $this->link($op, $fir);
        $this->link($ann, $oak);
        $this->serveNodes();

        // A person who is not the operator cannot ask.
        $this->actingAs($ann)->postJson('/settings/map-sources/copy', ['server_id' => $oak['server_id']])->assertForbidden();
        // A node with no map, and a node the operator is not linked to, are refused.
        $this->actingAs($op)->postJson('/settings/map-sources/copy', ['server_id' => $fir['server_id']])->assertStatus(422)->assertJsonPath('reason', 'no_map');
        $this->postJson('/settings/map-sources/copy', ['server_id' => (string) Str::uuid()])->assertStatus(422)->assertJsonPath('reason', 'not_linked');
        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('map_source_requests')->count());

        $ok = $this->postJson('/settings/map-sources/copy', ['server_id' => $oak['server_id']])->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('request.state', 'requested')->assertJsonPath('request.node_name', 'Oak');
        $id = $ok->json('request.id');
        Queue::assertPushed(CopyMapFromNodeJob::class, fn ($job) => $job->requestId === $id);

        // A second request while one runs is refused. The page shows the running one.
        $this->postJson('/settings/map-sources/copy', ['server_id' => $oak['server_id']])->assertStatus(409)->assertJsonPath('reason', 'busy');
        $this->getJson('/settings/map-sources/data')->assertOk()->assertJsonPath('requests.0.id', $id)->assertJsonPath('requests.0.state', 'requested');

        // The operator stops it. A person who is not the operator cannot.
        $this->actingAs($ann)->postJson("/settings/map-sources/copy/$id/stop")->assertForbidden();
        $this->actingAs($op)->postJson("/settings/map-sources/copy/$id/stop")->assertOk()->assertJsonPath('request.state', 'stopped');
        $this->postJson("/settings/map-sources/copy/$id/stop")->assertStatus(409)->assertJsonPath('reason', 'not_running');

        // A box that already holds a map is not copied over.
        $this->loadMap();
        $this->postJson('/settings/map-sources/copy', ['server_id' => $oak['server_id']])->assertStatus(409)->assertJsonPath('reason', 'already_here');
    }

    public function test_a_copy_that_did_not_finish_goes_on_from_the_same_node_only(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->otherNode('Oak');
        $elm = $this->otherNode('Elm');
        $this->link($op, $oak);
        $this->link($op, $elm);
        $this->serveNodes();
        // A copy from Oak started, put map rows on this box, and was stopped.
        DB::table('map_source_requests')->insert(['id' => (string) Str::uuid(), 'server_id' => $oak['server_id'], 'node_name' => 'Oak', 'state' => 'stopped',
            'rows_copied' => 2, 'steps' => 1, 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(4),
            'created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(4)]);
        $this->loadMap();

        $this->actingAs($op)->getJson('/settings/map-sources/data')->assertOk()
            ->assertJsonPath('here.state', 'partial')->assertJsonPath('here.loaded', true)->assertJsonPath('here.resume_from', $oak['server_id']);
        // This node does not offer a half-copied map to another node.
        $this->assertFalse(app(MapSources::class)->serve()['loaded']);

        // Another node is refused. The same node goes on.
        $this->postJson('/settings/map-sources/copy', ['server_id' => $elm['server_id']])->assertStatus(409)->assertJsonPath('reason', 'already_here');
        $this->postJson('/settings/map-sources/copy', ['server_id' => $oak['server_id']])->assertOk()->assertJsonPath('request.state', 'requested');
        Queue::assertPushed(CopyMapFromNodeJob::class, 1);
        DB::table('map_source_requests')->where('state', 'requested')->update(['state' => 'failed']);

        // A map the operator accepted has no copy to go on with.
        DB::table('instance_settings')->update(['map_accepted_at' => now()]);
        $this->getJson('/settings/map-sources/data')->assertOk()->assertJsonPath('here.state', 'present')->assertJsonPath('here.resume_from', null);
        $this->postJson('/settings/map-sources/copy', ['server_id' => $oak['server_id']])->assertStatus(409)->assertJsonPath('reason', 'already_here');
    }

    public function test_a_copy_runs_in_bounded_steps_through_the_foundation_transfer(): void
    {
        $oak = $this->otherNode('Oak');
        $id = (string) Str::uuid();
        DB::table('map_source_requests')->insert(['id' => $id, 'server_id' => $oak['server_id'], 'node_name' => 'Oak', 'state' => 'requested',
            'rows_copied' => 0, 'steps' => 0, 'created_at' => now(), 'updated_at' => now()]);

        // The transfer is the existing foundation drain. Here it is a stand-in that reports one
        // table per step: the first step leaves the first table open, the second step finishes all.
        $calls = [];
        $round = 0;
        $drain = \Mockery::mock(FoundationDrainService::class);
        $drain->shouldReceive('drainTable')->andReturnUsing(function ($peer, string $table, int $pages) use (&$calls, &$round) {
            $calls[] = [$round, $table, $pages];
            $cursor = new FoundationSyncCursor;
            $done = $round > 0;
            $cursor->forceFill(['status' => $done ? FoundationSyncCursor::STATUS_COMPLETE : FoundationSyncCursor::STATUS_OPEN, 'rows_applied' => $done ? 10 : 5, 'total_rows' => 10]);

            return $cursor;
        });
        $this->app->instance(FoundationDrainService::class, $drain);
        // W-0779: a finished copy ends with the map acceptance; PrebuiltCommunityDataTest pins it.
        $accept = \Mockery::mock(\App\Services\Setup\MapAcceptanceService::class);
        $accept->shouldReceive('accept')->andReturn(new \App\Services\Setup\MapAcceptanceResult(\App\Services\Setup\MapAcceptanceResult::ACCEPTED));
        $this->app->instance(\App\Services\Setup\MapAcceptanceService::class, $accept);
        config(['cga.map_sources.pages_per_step' => 3]);
        $copy = app(MapSourceCopy::class);

        $this->assertTrue($copy->step($id));
        $row = $copy->find($id);
        $this->assertSame('copying', $row['state']);
        $this->assertSame('open', $row['tables']['cosmic_addresses']['status']);
        $this->assertSame('waiting', $row['tables']['jurisdictions']['status']);
        // A table starts only after the one before it is complete, and each step is bounded.
        $this->assertSame([[0, 'cosmic_addresses', 3]], $calls);

        $round = 1;
        $this->assertFalse($copy->step($id));
        $row = $copy->find($id);
        $this->assertSame('done', $row['state']);
        $this->assertSame(10 * count(FoundationServeService::tables()), $row['rows_copied']);
        $this->assertSame(2, $row['steps']);
        // A finished request does nothing more.
        $this->assertFalse($copy->step($id));
    }
}
