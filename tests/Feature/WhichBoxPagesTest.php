<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\PageSource;
use App\Services\Node\RemoteRead;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane which-box (W-0550). Two civic read pages ask the capability map through PageSource
 * before they read. On a box that does not keep the community record, the page shows data read
 * from a linked node and marks it with that node, falls back to the next node when one does not
 * answer, and shows a plain message when no node runs the part.
 * Runs on the sqlite fixture connection. The second node is a key pair and a faked HTTP client,
 * the same pattern as NodeCapabilityTest. No read crosses two real machines here.
 */
class WhichBoxPagesTest extends TestCase
{
    /** The made-up nodes of the test, by server id. */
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

    /** Saves the kits this node runs. With no Community kit this box does not keep the community record. */
    private function kits(array $hosted): void
    {
        DB::table('instance_settings')->update(['hosted_node_types' => json_encode(array_merge(['individual'], $hosted))]);
    }

    /** A second node this node trusts, whose checked reach document lists the community record. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = [
            'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'communities' => [['id' => (string) Str::uuid(), 'name' => "$name Town"]],
            'down' => false,
        ];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign',
            'metadata' => json_encode(['reach' => ['name' => Str::slug($name).'.earth', 'datastores' => ['community_record'], 'addresses' => []]]),
            'created_at' => now(), 'updated_at' => now()]);

        return $this->nodes[$node['server_id']] = $node;
    }

    /** An approved link between this person and the other node. `$age` orders the links, oldest first. */
    private function link(User $by, array $node, int $age = 0): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert(['id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(),
            'direction' => 'outgoing', 'kind' => 'community', 'target_label' => $node['name'], 'requester_user_id' => $by->id, 'requester_name' => $by->name,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode(['members']), 'status' => 'active',
            'created_at' => now()->subMinutes($age), 'updated_at' => now()]);

        return $id;
    }

    /** Every made-up node answers a read with a signed answer. A node that is down answers 500. */
    private function serveNodes(): void
    {
        Http::fake(function (OutgoingRequest $request) {
            foreach ($this->nodes as $node) {
                if (! str_starts_with($request->url(), $node['url'].RemoteRead::PATH)) {
                    continue;
                }
                if ($node['down']) {
                    return Http::response('', 500);
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $what = (string) ($query['what'] ?? '');
                $data = $what === 'communities'
                    ? ['node' => $node['name'], 'communities' => $node['communities']]
                    : ['node' => $node['name'], 'community' => ['id' => (string) ($query['id'] ?? ''), 'name' => $node['name'].' Town'], 'parent' => 'Earth', 'population' => 900,
                        'records' => [
                            ['kind' => 'act', 'title' => 'A public act of '.$node['name'], 'published_at' => '2026-12-01 10:00:00'],
                            ['kind' => 'vote', 'title' => 'A vote of '.$node['name'], 'published_at' => '2026-12-02 10:00:00'],
                        ]];
                $payload = json_encode([
                    'protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $node['server_id'],
                    'what' => $what, 'id' => $query['id'] ?? null, 'nonce' => $query['nonce'] ?? '', 'issued_at' => now()->timestamp, 'data' => $data,
                ], JSON_UNESCAPED_SLASHES);
                $signature = sodium_bin2base64(sodium_crypto_sign_detached($payload, $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

                return Http::response(['protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $node['server_id'],
                    'payload' => $payload, 'signature' => $signature], 200);
            }

            return Http::response('', 404);
        });
    }

    public function test_a_box_that_keeps_the_community_record_reads_its_own_tables(): void
    {
        // A node with no saved profile runs every kit. The helper answers null and asks no node.
        $ann = $this->person('ann@example.test');
        $this->link($ann, $this->otherNode('Oak'));
        $this->serveNodes();

        $pages = app(PageSource::class);
        $this->assertNull($pages->check('community_list', $ann));
        $this->assertNull($pages->communityList($ann));
        $this->assertNull($pages->publicRecords($ann));
        $this->assertNull($pages->publicRecords(null));
        Http::assertNothingSent();
    }

    public function test_a_page_served_from_the_linked_node_is_marked_with_that_node(): void
    {
        $this->kits([]);
        $ann = $this->person('ann@example.test');
        $oak = $this->otherNode('Oak');
        $this->link($ann, $oak);
        $this->serveNodes();

        $this->actingAs($ann)->get('/jurisdictions')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Jurisdictions/Browse')
            ->where('places.data', [])
            ->where('node_source.state', 'linked')
            ->where('node_source.feature', 'community_list')
            ->where('node_source.read_only', true)
            ->where('node_source.communities.0.name', 'Oak Town')
            ->where('node_source.communities.0.node.server_id', $oak['server_id'])
            ->where('node_source.communities.0.node.name', 'Oak')
            ->where('node_source.answers.0.ok', true));

        $this->get('/system/public-records')->assertOk()->assertInertia(fn (Assert $p) => $p->component('System/PublicRecords')
            ->where('node_source.state', 'linked')
            ->where('node_source.feature', 'community_summary')
            ->where('node_source.answers.0.server_id', $oak['server_id'])
            ->where('can.statement', false)
            ->has('records.data', 2)
            ->where('records.data.0.title', 'A public act of Oak')
            ->where('records.data.0.seq', null)
            ->where('records.data.0.audit_seq', null)
            ->where('records.data.0.jurisdiction.name', 'Oak Town')
            ->where('records.data.0.source.server_id', $oak['server_id'])
            ->where('records.data.0.source.name', 'Oak'));

        // The kind filter of the page works on the rows that arrived.
        $this->get('/system/public-records?kinds[]=vote')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('records.data', 1)->where('records.data.0.title', 'A vote of Oak')->where('node_source.cached', true));

        // Every request to the other node was a signed GET. The second page view used the kept answers.
        Http::assertSent(fn (OutgoingRequest $r) => $r->method() === 'GET' && $r->hasHeader('X-Federation-Signature'));
        Http::assertNotSent(fn (OutgoingRequest $r) => $r->method() !== 'GET');
        $sent = count(Http::recorded());
        $this->get('/system/public-records')->assertOk();
        $this->assertCount($sent, Http::recorded());
    }

    public function test_the_next_node_is_asked_when_the_first_does_not_answer(): void
    {
        $this->kits([]);
        $ann = $this->person('ann@example.test');
        $oak = $this->otherNode('Oak');
        $ash = $this->otherNode('Ash');
        // Oak is the older link, so it is asked first. It is down.
        $this->link($ann, $oak, 10);
        $this->link($ann, $ash, 1);
        $this->nodes[$oak['server_id']]['down'] = true;
        $this->serveNodes();

        $this->actingAs($ann)->get('/system/public-records')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('node_source.state', 'linked')
            ->where('node_source.answers.0.server_id', $oak['server_id'])
            ->where('node_source.answers.0.ok', false)
            ->where('node_source.answers.0.reason', 'refused')
            ->where('node_source.answers.1.server_id', $ash['server_id'])
            ->where('node_source.answers.1.ok', true)
            ->where('records.data.0.title', 'A public act of Ash')
            ->where('records.data.0.source.name', 'Ash'));

        // The community list shows what answered and names the node that did not.
        $this->get('/jurisdictions')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('node_source.state', 'linked')
            ->has('node_source.communities', 1)
            ->where('node_source.communities.0.name', 'Ash Town')
            ->where('node_source.answers.0.ok', false));
    }

    public function test_a_missing_part_gives_the_plain_message_and_not_an_error(): void
    {
        $this->kits([]);
        $ann = $this->person('ann@example.test');
        $this->serveNodes();

        // No link: the page opens and says what is missing and where to turn it on.
        $this->actingAs($ann)->get('/jurisdictions')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Jurisdictions/Browse')
            ->where('node_source.state', 'none')
            ->where('node_source.why', 'kit_off')
            ->where('node_source.kit', 'community')
            ->where('node_source.signed_in', true)
            ->where('node_source.can_switch_kits', false)
            ->where('node_source.places.kit', '/node')
            ->where('node_source.places.join', '/settings/sharing?part=links')
            ->where('node_source.communities', []));
        $this->get('/system/public-records')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('node_source.state', 'none')->where('records.data', []));

        // The owner of the box is shown the switch.
        $this->actingAs($this->person('owner@example.test', true))->get('/jurisdictions')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('node_source.can_switch_kits', true));

        Http::assertNothingSent();
    }

    public function test_a_guest_gets_the_plain_message(): void
    {
        $this->kits([]);
        $this->link($this->person('ann@example.test'), $this->otherNode('Oak'));
        $this->serveNodes();

        $this->get('/system/public-records')->assertOk()->assertInertia(fn (Assert $p) => $p->component('System/PublicRecords')
            ->where('node_source.state', 'none')->where('node_source.signed_in', false)->where('records.data', []));
        Http::assertNothingSent();
    }

    public function test_an_ended_link_refuses_the_next_read(): void
    {
        $this->kits([]);
        $ann = $this->person('ann@example.test');
        $link = $this->link($ann, $this->otherNode('Oak'));
        $this->serveNodes();

        $this->actingAs($ann)->get('/system/public-records')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('node_source.state', 'linked')->has('records.data', 2));

        // The link ends. The kept answer is not shown: the check is made again at the next read.
        DB::table('peer_links')->where('id', $link)->update(['status' => 'ended']);
        $this->get('/system/public-records')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('node_source.state', 'none')->where('records.data', []));
    }
}
