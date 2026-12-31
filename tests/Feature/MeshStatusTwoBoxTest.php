<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Atlas\MapChoices;
use App\Services\Atlas\MapExchange;
use App\Services\Atlas\PlaceFacts;
use App\Services\AuditService;
use App\Services\Backup\BackupStatus;
use App\Services\Credentials\DomainAssets;
use App\Services\Mesh\MeshAttention;
use App\Services\Mesh\MeshHealth;
use App\Services\Mesh\MeshStatusTools;
use App\Services\Mesh\NodeChecks;
use App\Services\Mesh\PeerContact;
use App\Services\Mesh\WaitingDeliveries;
use App\Services\Node\TlsSites;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-1116, the mesh status page and its list "Needs your attention", with two boxes in one test (MeshBoxes).
 *
 * Birch box is switched off. The page of Ash box says that it does not answer, with one entry in the
 * list. Birch box is switched on, and the entry goes with the next check. The other tests take each
 * source of the list in turn.
 */
class MeshStatusTwoBoxTest extends TestCase
{
    use MeshBoxes;

    private User $ann;

    private User $bo;

    private string $birch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        config(['cga.app_release' => '1.4.0']);
        app()->instance(PlaceFacts::class, new class extends PlaceFacts
        {
            public function areaKm2(string $placeId): ?float
            {
                return 400.0;
            }
        });
        $this->app->instance(TlsSites::class, $this->sites([]));
        $this->makeBoxes(['a' => ['Ash box', 'https://box-a.example.test'], 'b' => ['Birch box', 'https://box-b.example.test']]);
        $this->boxesKnowEachOther('a', 'b');
        $this->useBox('a');
        $this->birch = $this->boxIds['b']['server_id'];
        $this->ann = $this->person('Ann', true);
        $this->bo = $this->person('Bo');
    }

    protected function tearDown(): void
    {
        $this->endBoxes();
        parent::tearDown();
    }

    protected function boxServices(): array
    {
        return [MeshHealth::class, MeshAttention::class, NodeChecks::class, WaitingDeliveries::class, PeerContact::class, MapChoices::class, MapExchange::class];
    }

    protected function boxTables(string $box): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->json('languages')->nullable();
            $t->string('locale')->nullable();
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('tree_name')->nullable();
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->string('constitutional_version')->nullable();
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
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('last_answer_at')->nullable();
            $t->timestampTz('last_received_at')->nullable();
            $t->string('last_error')->nullable();
            $t->timestampTz('last_error_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2026_12_18_130000_create_replication_tables',
            '2026_12_25_150000_create_node_connections', '2027_01_05_130000_create_peer_refusals', '2027_01_07_130000_create_peer_blocks_and_carried_filings',
            '2027_01_07_160000_create_node_care_tables', '2027_02_03_100000_create_map_choices', '2027_02_03_110000_create_map_entry_exchange', '2027_02_03_120000_create_mesh_node_checks'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function person(string $name, bool $operator = false): User
    {
        $u = new User;
        $u->forceFill(['id' => (string) Str::uuid(), 'name' => $name, 'display_name' => $name, 'email' => strtolower($name).'@example.test', 'password' => Hash::make('a-test-word'), 'is_operator' => $operator])->save();

        return $u;
    }

    private function page(User $by): array
    {
        return $this->actingAs($by)->getJson('/settings/mesh-health/data')->assertOk()->json();
    }

    /** One entry of a kind, or null. A second one of the kind is a fault. */
    private function entry(array $page, string $kind): ?array
    {
        $of = array_values(array_filter($page['attention']['entries'], fn ($e) => $e['kind'] === $kind));
        $this->assertLessThanOrEqual(1, count($of), "one entry of $kind");

        return $of[0] ?? null;
    }

    private function asked(): int
    {
        return count(array_filter($this->carried, fn ($c) => $c['from'] === 'a' && $c['path'] === NodeChecks::PATH));
    }

    private function sites(array $pairs): TlsSites
    {
        return new class($pairs) extends TlsSites
        {
            public function __construct(private readonly array $given) {}

            public function pairs(): array
            {
                return $this->given;
            }
        };
    }

    public function test_a_stopped_box_is_one_entry_that_goes_when_the_box_is_back(): void
    {
        $this->artisan('mesh:check-nodes')->assertSuccessful();
        $page = $this->page($this->bo);
        $this->assertSame(['answers', []], [$page['nodes'][0]['status'], $page['attention']['entries']]);

        // The box stops. Nothing is sent to it but the check. A message also waits for it, and a copy is on it.
        $this->travel(6)->minutes();
        $this->boxDown['b'] = true;
        DB::table('join_requests')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'target_label' => 'Lee', 'requester_name' => 'Bo', 'direction' => 'outgoing', 'kind' => 'person', 'peer_server_id' => $this->birch, 'status' => 'pending', 'owed' => 'request',
            'scopes' => '[]', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
        DB::table('node_copy_homes')->insert(['id' => (string) Str::uuid(), 'link_id' => (string) Str::uuid(), 'peer_server_id' => $this->birch, 'peer_name' => 'Birch box',
            'status' => 'active', 'every_hours' => 24, 'created_at' => now()->subDays(9), 'updated_at' => now()]);
        $this->artisan('mesh:check-nodes')->assertSuccessful();
        foreach ([$this->bo, $this->ann] as $who) {
            $page = $this->page($who);
            $this->assertSame('away', $page['nodes'][0]['status']);
            $this->assertSame(1, $page['attention']['count'], 'one entry for one stopped box');
            $entry = $this->entry($page, 'no_contact');
            $this->assertSame(['bad', 'Birch box does not answer', $this->birch], [$entry['tone'], $entry['title'], $entry['server_id']]);
            $this->assertStringContainsString('Messages that wait for it: 1.', $entry['text']);
            $this->assertSame($page['nodes'][0]['last_answer_at'], $entry['at']);
        }
        $this->actingAs($this->ann)->getJson('/settings/mesh-health/brief')->assertOk()->assertExactJson(['ready' => true, 'enabled' => true, 'linked' => 1, 'answer' => 0,
            'attention' => ['entries' => [$entry], 'count' => 1]]);

        // The box is back. The next check of the minute finds it, and the entry is gone. What waited is told until it is delivered.
        $this->boxDown['b'] = false;
        $this->travel(1)->minutes();
        $this->artisan('mesh:check-nodes')->assertSuccessful();
        $page = $this->page($this->bo);
        $this->assertSame('answers', $page['nodes'][0]['status']);
        $this->assertNull($this->entry($page, 'no_contact'));
        $this->assertSame('warn', $this->entry($page, 'waiting')['tone']);
        $this->assertNotNull($this->entry($this->page($this->ann), 'old_copy'));
        DB::table('join_requests')->delete();
        $this->assertSame([], $this->page($this->bo)['attention']['entries']);
    }

    public function test_a_box_that_is_off_behind_a_tunnel_does_not_answer_and_is_still_one_entry(): void
    {
        app(NodeChecks::class)->run();
        // What it ran before, and what this box refused of it in the day before, are not told beside "does not answer".
        DB::table(NodeChecks::TABLE)->update(['app_release' => 'v0.0.1-old', 'rules_version' => 'old']);
        DB::table('peer_refusals')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->birch, 'reason' => 'refused_entry', 'path' => 'api/federation/x', 'count' => 3,
            'first_at' => now(), 'last_at' => now()]);
        $kinds = fn () => array_column($this->page($this->ann)['attention']['entries'], 'kind');
        $this->assertEqualsCanonicalizing(['refused', 'version'], $kinds());
        foreach ([502, 530] as $status) {
            $this->travel(6)->minutes();
            $this->boxGateway['b'] = $status;
            app(NodeChecks::class)->run(true);
            $this->assertSame('no_answer', DB::table(NodeChecks::TABLE)->value('result'));
            $this->assertSame(['no_contact'], $kinds(), "the gateway said $status");
        }
        $this->boxGateway = [];
        $this->travel(1)->minutes();
        app(NodeChecks::class)->run();
        $this->assertNotContains('no_contact', $kinds());
    }

    public function test_a_check_asks_only_the_boxes_that_are_due(): void
    {
        $run = fn () => app(NodeChecks::class)->run();
        $this->assertSame(['asked' => 1, 'answer' => 1], $run());
        $this->travel(2)->minutes();
        $this->assertSame(0, $run()['asked'], 'a box that answered a moment ago is not asked');
        $this->travel(4)->minutes();
        $this->assertSame(1, $run()['asked']);

        // Another message was answered in between: no question is needed.
        $this->travel(4)->minutes();
        DB::table('federation_peers')->update(['last_answer_at' => now()]);
        $this->travel(2)->minutes();
        $this->assertSame(0, $run()['asked']);

        // A box that does not answer: each minute in the first hour, then every five minutes.
        $this->boxDown['b'] = true;
        $this->travel(5)->minutes();
        $this->assertSame(['asked' => 1, 'answer' => 0], $run());
        $since = DB::table(NodeChecks::TABLE)->value('since');
        $this->travel(1)->minutes();
        $this->assertSame(1, $run()['asked']);
        $this->assertSame($since, DB::table(NodeChecks::TABLE)->value('since'), 'the time it started stays');
        $this->travel(61)->minutes();
        $this->assertSame(1, $run()['asked']);
        $this->travel(1)->minutes();
        $this->assertSame(0, $run()['asked']);

        // A blocked box and a box whose trust ended get no question. Links that are off send none at all.
        $before = $this->asked();
        $this->boxDown['b'] = false;
        DB::table('peer_blocks')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->birch, 'reason' => 'Test', 'blocked_by_name' => 'Ann', 'blocked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->app->forgetInstance(NodeChecks::class);
        $this->assertSame(0, app(NodeChecks::class)->run(true)['asked']);
        $this->assertSame(0, DB::table(NodeChecks::TABLE)->count(), 'the old result of a blocked box goes');
        DB::table('peer_blocks')->delete();
        DB::table('federation_peers')->update(['status' => 'defederated']);
        $this->assertSame(0, app(NodeChecks::class)->run(true)['asked']);
        DB::table('federation_peers')->update(['status' => 'trust_established']);
        DB::table('instance_settings')->update(['federation_enabled' => false]);
        $this->assertSame(0, app(NodeChecks::class)->run(true)['asked']);
        $this->assertSame($before, $this->asked());
    }

    public function test_only_the_operator_asks_now(): void
    {
        $this->actingAs($this->bo)->postJson('/settings/mesh-health/check')->assertForbidden();
        $this->assertSame(0, $this->asked());
        $this->boxDown['b'] = true;
        $this->actingAs($this->ann)->postJson('/settings/mesh-health/check')->assertOk()
            ->assertJsonPath('checked', ['asked' => 1, 'answer' => 0])->assertJsonPath('nodes.0.status', 'away')->assertJsonPath('can_check', true);
        // The recovery control is never held back by the check that failed a moment ago.
        $this->boxDown['b'] = false;
        $this->actingAs($this->ann)->postJson('/settings/mesh-health/check')->assertOk()
            ->assertJsonPath('checked', ['asked' => 1, 'answer' => 1])->assertJsonPath('nodes.0.status', 'answers')->assertJsonPath('attention.count', 0);
    }

    public function test_a_box_that_was_linked_before_it_had_a_name_gets_its_name(): void
    {
        $names = fn (string $box) => $this->on($box, fn () => DB::table('federation_peers')->value('name'));
        DB::table('instance_settings')->update(['instance_name' => 'Ash']);
        $this->on('b', fn () => DB::table('instance_settings')->update(['instance_name' => 'Birch']));
        $this->on('b', fn () => DB::table('federation_peers')->update(['name' => 'Unnamed Instance']));

        // One question carries both names. A box that has a name already keeps the name it was approved with.
        $kept = $names('a');
        app(NodeChecks::class)->run(true);
        $this->assertSame('Ash', $names('b'));
        $this->assertSame($kept, $names('a'));

        // A plain address is no name either.
        DB::table('federation_peers')->update(['name' => (string) parse_url((string) DB::table('federation_peers')->value('url'), PHP_URL_HOST)]);
        app(NodeChecks::class)->run(true);
        $this->assertSame('Birch', $names('a'));

        // A box without a name says nothing, so the known name stays.
        $this->on('b', fn () => DB::table('instance_settings')->update(['instance_name' => 'Unnamed Instance']));
        app(NodeChecks::class)->run(true);
        $this->assertSame('Birch', $names('a'));
    }

    public function test_a_key_the_other_side_does_not_accept_is_a_trust_entry_on_both_boxes(): void
    {
        $this->mock(AuditService::class, fn ($m) => $m->shouldReceive('append')->once()->andReturn(new \App\Models\AuditEntry)); // the real chain needs PostgreSQL
        $other = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $this->on('b', fn () => DB::table('federation_peers')->update(['public_key' => base64_encode($other)]));
        app(NodeChecks::class)->run();
        $page = $this->page($this->bo);
        $this->assertSame('refused', $page['nodes'][0]['status']);
        $this->assertSame(1, $page['attention']['count']);
        $this->assertSame('Birch box does not accept this box', $this->entry($page, 'trust')['title']);

        // Birch box refused the message, and its own page says so in one entry.
        $page = $this->on('b', fn () => $this->page($this->person('Cy')));
        $this->assertStringContainsString('Ash box signs with a key', $this->entry($page, 'trust')['title']);

        // The key is right again. The next message is taken, and both entries go.
        $this->on('b', fn () => DB::table('federation_peers')->update(['public_key' => $this->boxIds['a']['public']]));
        $this->travel(1)->minutes();
        $this->assertSame(0, app(NodeChecks::class)->run()['asked'], 'a box that refuses is asked twice an hour');
        $this->travel(30)->minutes();
        app(NodeChecks::class)->run();
        $this->assertSame(0, $this->page($this->bo)['attention']['count']);
        $this->on('b', fn () => $this->assertNull($this->entry($this->page(User::query()->first()), 'trust')));
    }

    public function test_the_operator_also_reads_the_care_of_the_box(): void
    {
        app(NodeChecks::class)->run();
        // Each source in turn, from its own place.
        DB::table(NodeChecks::TABLE)->update(['app_release' => '1.3.0']);
        DB::table('node_copy_homes')->insert(['id' => (string) Str::uuid(), 'link_id' => (string) Str::uuid(), 'peer_server_id' => $this->birch, 'peer_name' => 'Birch box',
            'status' => 'active', 'every_hours' => 24, 'created_at' => now()->subDays(9), 'updated_at' => now()]);
        DB::table('join_requests')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'target_label' => 'Ash box', 'requester_name' => 'Bo', 'direction' => 'local', 'kind' => 'community', 'status' => 'pending', 'scopes' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('peer_refusals')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->birch, 'reason' => 'too_large', 'path' => '/x', 'count' => 3, 'first_at' => now(), 'last_at' => now()]);
        $cert = fn (string $name, int $days, bool $valid) => ['name' => $name, 'pattern' => $name, 'source' => 'domain', 'file' => $name, 'expires_at' => now()->addDays($days)->getTimestamp(), 'valid' => $valid, 'reason' => $valid ? null : 'The key does not fit.'];
        $this->app->instance(TlsSites::class, $this->sites([$cert('fine.example.test', 25, true), $cert('soon.example.test', 9, true)]));
        $this->app->instance(BackupStatus::class, new class extends BackupStatus
        {
            public function __construct() {}

            public function health(bool $detail): array
            {
                return [['kind' => 'people', 'what' => 'delivery', 'at' => now()->toIso8601String(), 'detail' => null]];
            }
        });
        $this->app->instance(DomainAssets::class, new class extends DomainAssets
        {
            public function __construct() {}

            public function list(User $by): array
            {
                $row = fn (string $name, bool $mine, int $days) => ['name' => $name, 'can_manage' => $mine, 'renews_at' => now()->addDays($days)->toDateString()];

                return [$row('mine.example.test', true, 5), $row('later.example.test', true, 90), $row('of-another.example.test', false, 5)];
            }
        });
        $page = $this->page($this->ann);
        $kinds = array_column($page['attention']['entries'], 'kind');
        $this->assertSame('backup', $kinds[0], 'the most serious one is first');
        $this->assertEqualsCanonicalizing(['backup', 'refused', 'old_copy', 'certificate', 'domain', 'version', 'join'], $kinds);
        $this->assertStringContainsString('soon.example.test', $this->entry($page, 'certificate')['title']);
        $this->assertStringContainsString('mine.example.test', $this->entry($page, 'domain')['title']);
        $this->assertSame('info', $this->entry($page, 'version')['tone']);
        foreach ($page['attention']['entries'] as $e) {
            $this->assertNotSame('', $e['title'].$e['text']);
            $this->assertStringStartsWith('/', $e['href']);
        }
        // The rules differ: that is more serious than the release, and still one entry.
        DB::table(NodeChecks::TABLE)->update(['rules_version' => 'cv1.other']);
        $this->assertSame('warn', $this->entry($this->page($this->ann), 'version')['tone']);

        // Somebody who does not run the box reads what the page shows anyway, and nothing of the care of the box.
        $page = $this->page($this->bo);
        $this->assertSame(['refused'], array_column($page['attention']['entries'], 'kind'));
        $this->assertStringNotContainsString('example.test"', json_encode($page['attention']));
        $brief = $this->actingAs($this->ann)->getJson('/settings/mesh-health/brief')->assertOk()->json();
        $this->assertSame([3, 7], [count($brief['attention']['entries']), $brief['attention']['count']]);
    }

    public function test_the_assistant_says_what_the_page_says_and_only_the_owner_checks(): void
    {
        $tools = fn (string $by, string $tool) => app(MeshStatusTools::class)->run($by, $tool)['text'];
        $this->boxDown['b'] = true;
        app(NodeChecks::class)->run();
        $this->assertSame('0 of 1 linked box answers. This needs your attention: Birch box does not answer.', $tools((string) $this->bo->id, 'msh_status'));
        $before = $this->asked();
        $this->assertSame('Only the owner of this box can do this.', $tools((string) $this->bo->id, 'msh_check'));
        $this->boxDown['b'] = false;
        $this->assertSame($before, $this->asked());
        $this->assertSame('Boxes asked: 1. Boxes that answered: 1. 1 of 1 linked box answers. Nothing needs your attention.', $tools((string) $this->ann->id, 'msh_check'));
        DB::table('federation_peers')->delete();
        $this->assertSame('This box is not linked with another box. Nothing needs your attention.', $tools((string) $this->bo->id, 'msh_status'));
    }

    public function test_the_map_of_the_boxes_shows_what_each_box_chose_and_no_more(): void
    {
        $square = ['km' => 5, 'row' => 3, 'col' => 4, 'bounds' => ['south' => 48.2, 'west' => 16.3, 'north' => 48.25, 'east' => 16.36]];
        $hold = fn (string $type, string $audience, array $entry) => DB::table('map_entries_held')->insert(['id' => (string) Str::uuid(), 'source_server_id' => $this->birch, 'entry_id' => (string) Str::uuid(), 'seq' => 1,
            'subject_type' => $type, 'audience' => $audience, 'entry' => json_encode(['type' => $type] + $entry), 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($this->page($this->bo)['nodes'][0]['map'], 'no choice, no place');
        $hold('person', 'public', ['id' => 'p', 'square' => $square]);
        $this->assertNull($this->page($this->bo)['nodes'][0]['map'], 'a person of the box says nothing about the box');
        $hold('node', 'linked', ['id' => 'n', 'square' => $square]);
        $page = $this->page($this->bo);
        $this->assertSame($square, $page['nodes'][0]['map']['square']);
        $this->assertArrayNotHasKey('server_id', $page['nodes'][0]['map']);
        $this->assertSame(['name' => 'Ash box', 'map' => null], $page['here']);
        // The link ended: the place goes with it.
        DB::table('federation_peers')->update(['status' => 'defederated']);
        $this->assertNull($this->page($this->bo)['nodes'][0]['map']);
    }
}
