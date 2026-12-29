<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Activation\BootFront;
use App\Services\Atlas\AtlasOptInState;
use App\Services\Atlas\AtlasPeople;
use App\Services\Atlas\AtlasPoints;
use App\Services\Atlas\AtlasSettings;
use App\Services\Atlas\ResidencePoint;
use App\Services\SubtreeBootService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane atlas-boot (W-0693, W-0718, W-0721).
 *
 * The Atlas opt-in: one nameless point per person at a coarse cell, shown only at or above the
 * floor, merged into a coarser cell below it, removed at once on opt-out. The map background
 * choice: a web service gives a background with no local file, an http address is refused, no
 * address ships as a default. The boot front: opening a deep pending place makes it boot next,
 * a raised place stays ahead of one raised later, and the per-person bound holds.
 *
 * Runs on the sqlite fixture connection. The residence lookup reads a PostGIS column, so the
 * test binds its own residence points.
 */
class AtlasBootTest extends TestCase
{
    /** The residence lookup of this test, with a point per person. */
    private ResidencePoint $homes;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'jurisdictions', 'subtree_boot_items', 'atlas_settings', 'atlas_people_optins', 'atlas_people_cells', 'atlas_listed_points'] as $table) {
            Schema::dropIfExists($table);
        }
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
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('slug');
            $t->string('name')->nullable();
            $t->integer('adm_level')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        foreach (['2026_08_29_213000_create_subtree_boot_items', '2027_01_04_210000_create_atlas_boot_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // The residence of each test person, as [lat, lng]. A person id is also the key of their home place.
        $this->homes = new class extends ResidencePoint
        {
            /** @var array<string, array{0: float, 1: float}> */
            public array $points = [];

            public function placeOf(string $userId): ?string
            {
                return isset($this->points[$userId]) ? $userId : null;
            }

            public function forUser(string $userId): ?array
            {
                return $this->points[$userId] ?? null;
            }

            public function forPlace(string $jurisdictionId): ?array
            {
                return $this->points[$jurisdictionId] ?? null;
            }
        };
        app()->instance(ResidencePoint::class, $this->homes);
    }

    private function person(string $email, bool $operator = false, ?array $home = null): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);
        if ($home !== null) {
            $this->homes->points[$id] = $home;
        }

        return User::query()->findOrFail($id);
    }

    private function setFloor(int $k, ?float $grid = 0.5): void
    {
        $this->assertNull(app(AtlasSettings::class)->saveLayer('test', $grid, $k));
    }

    public function test_opt_in_makes_one_point_and_the_count_shows_at_the_floor(): void
    {
        // W-1116: the floor is 3 at least, so two more people stand in the same cell.
        $this->setFloor(3);
        foreach (['x', 'y'] as $n) {
            $this->assertNull(app(AtlasPeople::class)->optIn((string) $this->person($n.'@example.test', false, [10.1, 20.1])->id));
        }
        $this->assertSame(0, app(AtlasPeople::class)->layer()['people'], 'Two people are below the floor.');
        $a = $this->person('ann@example.test', false, [10.1, 20.1]);

        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => true])->assertOk()->assertJsonPath('on_map', true);
        // A second click while on the map changes nothing.
        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => true])->assertOk();

        $layer = app(AtlasPeople::class)->layer();
        $this->assertCount(1, $layer['points']);
        $this->assertSame(3, $layer['people']);
        // A shown point is a cell centre and a count. No id, no name, no time.
        $this->assertCount(3, $layer['points'][0]);
        $this->assertSame(3, $layer['points'][0][2]);
        // The point sits at the centre of the 0.5 degree cell that holds the residence, not at the residence.
        $this->assertEqualsWithDelta(20.25, $layer['points'][0][0], 0.0001);
        $this->assertEqualsWithDelta(10.25, $layer['points'][0][1], 0.0001);
        $this->assertSame(3, (int) DB::table('atlas_people_cells')->value('people'));

        $state = app(AtlasOptInState::class)->forViewer((string) $a->id);
        $this->assertTrue($state['available']);
        $this->assertTrue($state['on']);
        $this->assertSame('/settings/map/presence', $state['url']);
        $this->assertFalse(app(AtlasOptInState::class)->forViewer(null)['available'], 'A visitor reads the page and cannot opt in.');
    }

    public function test_a_cell_below_the_floor_is_merged_into_a_coarser_cell_and_never_shown_alone(): void
    {
        $this->setFloor(3);
        $this->assertNotNull(app(AtlasSettings::class)->saveLayer('test', 0.5, 2), 'W-1116: a group below 3 is refused.');
        DB::table('atlas_settings')->update(['k_floor' => 1]);
        app()->forgetInstance(AtlasSettings::class);
        $this->assertSame(3, app(AtlasSettings::class)->kFloor(), 'A smaller number saved before reads as 3.');
        $a = $this->person('ann@example.test', false, [10.1, 20.1]);
        $b = $this->person('bo@example.test', false, [10.6, 20.6]);
        $this->assertNull(app(AtlasPeople::class)->optIn((string) $this->person('cy@example.test', false, [10.6, 20.6])->id));

        $this->assertNull(app(AtlasPeople::class)->optIn((string) $a->id));
        $alone = app(AtlasPeople::class)->layer();
        $this->assertSame([], $alone['points'], 'Two people below the floor are not shown.');
        $this->assertSame(0, $alone['people']);

        $this->assertNull(app(AtlasPeople::class)->optIn((string) $b->id));
        // Two different 0.5 degree cells, each below the floor, merge into one 1 degree cell.
        $this->assertSame(2, DB::table('atlas_people_cells')->count());
        $merged = app(AtlasPeople::class)->layer();
        $this->assertCount(1, $merged['points']);
        $this->assertSame(3, $merged['points'][0][2]);
        $this->assertSame(3, $merged['people']);
        $this->assertEqualsWithDelta(20.5, $merged['points'][0][0], 0.0001);
        $this->assertEqualsWithDelta(10.5, $merged['points'][0][1], 0.0001);
    }

    public function test_opt_out_removes_the_point_at_once(): void
    {
        $this->setFloor(3);
        $a = $this->person('ann@example.test', false, [48.2, 16.3]);
        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => true])->assertOk();
        $this->assertSame(1, DB::table('atlas_people_cells')->count());

        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => false])->assertOk()->assertJsonPath('on_map', false);
        $this->assertSame([], app(AtlasPeople::class)->layer()['points']);
        $this->assertSame(0, DB::table('atlas_people_optins')->count());
        $this->assertSame(0, DB::table('atlas_people_cells')->count());
    }

    public function test_a_person_with_no_residence_is_told_why(): void
    {
        $a = $this->person('ann@example.test');
        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => true])->assertStatus(422);
        $this->assertSame(0, DB::table('atlas_people_optins')->count());
    }

    public function test_the_operator_lists_this_node_and_only_the_operator(): void
    {
        $op = $this->person('op@example.test', true, [52.5, 13.4]);
        $citizen = $this->person('cy@example.test', false, [52.5, 13.4]);

        $this->actingAs($citizen)->postJson('/settings/map/node', ['on' => true])->assertStatus(422);
        $this->assertSame([], app(AtlasPoints::class)->nodes());

        // W-1116: the home place of the operator is never taken on its own.
        $this->actingAs($op)->postJson('/settings/map/node', ['on' => true])->assertStatus(422);
        $this->assertSame([], app(AtlasPoints::class)->nodes());
        $this->actingAs($op)->postJson('/settings/map/node', ['on' => true, 'place_id' => (string) $op->id])->assertOk()->assertJsonPath('node_listed', true);
        $nodes = app(AtlasPoints::class)->nodes();
        $this->assertCount(1, $nodes);
        $this->assertTrue($nodes[0]['self']);
        $this->assertNotNull(app(AtlasPoints::class)->ownNodePoint());

        $this->actingAs($op)->postJson('/settings/map/node', ['on' => false])->assertOk();
        $this->assertSame([], app(AtlasPoints::class)->nodes());
        $this->assertNull(AtlasPoints::cleanPoint(['lat' => 95, 'lng' => 0]), 'A point out of range from another node is dropped.');
    }

    /** W-0693: an organization with an address and a linked node each show as one point on their layers. */
    public function test_an_organization_with_a_place_and_a_linked_node_each_show_as_one_point(): void
    {
        Schema::dropIfExists('organizations');
        Schema::dropIfExists('federation_peers');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->string('server_id')->nullable();
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->string('status')->default('trust_established');
            $t->text('metadata')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $agent = $this->person('agent@example.test', false, [48.2, 16.3]);
        $other = $this->person('other@example.test', false, [48.2, 16.3]);
        $orgPlace = (string) Str::uuid();
        $this->homes->points[$orgPlace] = [40.71, -74.01];
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Example Works', 'jurisdiction_id' => $orgPlace, 'created_at' => now(), 'updated_at' => now()]);

        // The agent of the organization, and only the agent, acts for it.
        $owners = \Mockery::mock(\App\Services\Credentials\AssetOwners::class);
        $owners->shouldReceive('manages')->andReturnUsing(fn ($by, $type, $id) => $type === 'organization' && $id === $org && (string) $by->id === (string) $agent->id);
        $owners->shouldReceive('managed')->andReturnUsing(fn ($by) => (string) $by->id === (string) $agent->id ? [['type' => 'organization', 'id' => $org, 'label' => 'Example Works']] : []);
        app()->instance(\App\Services\Credentials\AssetOwners::class, $owners);

        $this->assertSame([], app(AtlasPoints::class)->organizations());
        $this->actingAs($other)->postJson("/settings/map/organizations/$org", ['on' => true])->assertStatus(422);
        $this->assertSame([], app(AtlasPoints::class)->organizations());

        $this->actingAs($agent)->postJson("/settings/map/organizations/$org", ['on' => true])->assertOk()->assertJsonPath('organizations.0.listed', true);
        // A second click changes nothing: the organization is one point.
        $this->actingAs($agent)->postJson("/settings/map/organizations/$org", ['on' => true])->assertOk();
        $orgs = app(AtlasPoints::class)->organizations();
        $this->assertCount(1, $orgs);
        $this->assertSame('Example Works', $orgs[0]['name']);
        // The point is the centre of the grid cell of the organization's place, not the address.
        $this->assertEqualsWithDelta(40.75, $orgs[0]['lat'], 0.0001);
        $this->assertEqualsWithDelta(-74.25, $orgs[0]['lng'], 0.0001);

        $this->actingAs($agent)->postJson("/settings/map/organizations/$org", ['on' => false])->assertOk();
        $this->assertSame([], app(AtlasPoints::class)->organizations());

        // A linked node shows when its checked document carries a point. One that lists no point does not show.
        $this->assertSame([], app(AtlasPoints::class)->nodes());
        DB::table('federation_peers')->insert([
            'id' => (string) Str::uuid(), 'server_id' => 'peer-one', 'name' => 'Peer one', 'status' => 'trust_established',
            'metadata' => json_encode(['reach' => ['name' => 'peer.example.org', 'map_point' => ['lat' => 52.25, 'lng' => 13.25]]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('federation_peers')->insert([
            'id' => (string) Str::uuid(), 'server_id' => 'peer-two', 'name' => 'Peer two', 'status' => 'trust_established',
            'metadata' => json_encode(['reach' => ['name' => 'quiet.example.org']]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $nodes = app(AtlasPoints::class)->nodes();
        $this->assertCount(1, $nodes);
        $this->assertSame('peer.example.org', $nodes[0]['name']);
        $this->assertFalse($nodes[0]['self']);
        $this->assertEqualsWithDelta(52.25, $nodes[0]['lat'], 0.0001);
        $this->assertEqualsWithDelta(13.25, $nodes[0]['lng'], 0.0001);

        // The Atlas page takes its organization and node layers from these two lists.
        $atlas = (string) file_get_contents(app_path('Http/Controllers/System/AtlasController.php'));
        $this->assertStringContainsString("'orgs' => app(\\App\\Services\\Atlas\\AtlasPoints::class)->organizations()", $atlas);
        $this->assertStringContainsString("'nodes' => app(\\App\\Services\\Atlas\\AtlasPoints::class)->nodes()", $atlas);
    }

    /** W-0693: the operator chooses the place of the box point. W-1116: with no place nothing is listed. */
    public function test_the_operator_picks_the_place_of_the_box_point(): void
    {
        $op = $this->person('op@example.test', true, [52.5, 13.4]);
        $chosen = (string) Str::uuid();
        $this->homes->points[$chosen] = [35.6, 139.7];
        $noPoint = (string) Str::uuid();

        // A place with no point on the map is refused with the reason.
        $this->actingAs($op)->postJson('/settings/map/node', ['on' => true, 'place_id' => $noPoint])->assertStatus(422);
        $this->assertNull(app(AtlasPoints::class)->ownNodePoint());

        $this->actingAs($op)->postJson('/settings/map/node', ['on' => true, 'place_id' => $chosen])->assertOk()->assertJsonPath('node_listed', true);
        $point = app(AtlasPoints::class)->ownNodePoint();
        $this->assertEqualsWithDelta(35.75, $point['lat'], 0.0001);
        $this->assertEqualsWithDelta(139.75, $point['lng'], 0.0001);

        // With no place named nothing changes, and the box stays one point at the chosen place.
        $this->actingAs($op)->postJson('/settings/map/node', ['on' => true])->assertStatus(422);
        $this->assertEqualsWithDelta(35.75, app(AtlasPoints::class)->ownNodePoint()['lat'], 0.0001);
        $this->assertCount(1, app(AtlasPoints::class)->nodes());

        // The guided choice holds the place picker for the box.
        $search = (string) file_get_contents(resource_path('js/Components/Map/PlaceSearch.vue'));
        $this->assertStringContainsString('data-test="atb-node-place"', $search);
        $this->assertStringContainsString("'/civic/jurisdictions/search?q='", $search);
        $this->assertStringContainsString("<PlaceSearch v-if=\"type === 'node'\"", (string) file_get_contents(resource_path('js/Components/Map/MapChoiceFlow.vue')));
    }

    public function test_a_web_service_choice_gives_a_background_with_no_local_file(): void
    {
        $op = $this->person('op@example.test', true);
        $citizen = $this->person('cy@example.test');

        // A node whose operator chose nothing uses both: the local file when it is present, else
        // the public map file on the internet, which the browser reads in parts.
        $public = 'https://data.source.coop/protomaps/openstreetmap/v4.pmtiles';
        $this->assertSame($public, config('cga.maps.stream_url'));
        $this->getJson('/api/maps/background')->assertOk()
            ->assertJsonPath('mode', 'both')
            ->assertJsonPath('web_url', null)
            ->assertJsonPath('stream_url', $public)
            ->assertJsonPath('address', null)
            ->assertJsonPath('web_origin', 'https://data.source.coop');

        $tiles = 'https://tiles.example.test/{z}/{x}/{y}.png';
        $this->actingAs($citizen)->putJson('/settings/map/background', ['mode' => 'web', 'url' => $tiles, 'attribution' => 'Example maps'])->assertStatus(403);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => 'http://tiles.example.test/{z}/{x}/{y}.png', 'attribution' => 'Example maps'])->assertStatus(422);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => 'https://tiles.example.test/tiles.png', 'attribution' => 'Example maps'])->assertStatus(422);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => $tiles, 'attribution' => ''])->assertStatus(422);
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'both')->assertJsonPath('stream_url', $public);

        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => $tiles, 'attribution' => 'Example maps'])->assertOk();
        $this->getJson('/api/maps/background')->assertOk()
            ->assertJsonPath('mode', 'web')
            ->assertJsonPath('web_url', $tiles)
            ->assertJsonPath('attribution', 'Example maps')
            ->assertJsonPath('web_origin', 'https://tiles.example.test');
        $this->assertSame(['https://tiles.example.test'], app(AtlasSettings::class)->cspImgSources());

        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'both', 'url' => $tiles, 'attribution' => 'Example maps'])->assertOk();
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'both')->assertJsonPath('web_url', $tiles);

        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'local'])->assertOk();
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'local')->assertJsonPath('web_url', null)->assertJsonPath('stream_url', null);
        $this->assertSame([], app(AtlasSettings::class)->cspImgSources(), 'The page security policy names the host only while the web service is chosen.');
    }

    public function test_the_web_choice_takes_no_address_a_map_file_link_or_a_tile_service(): void
    {
        $op = $this->person('op2@example.test', true);
        $public = (string) config('cga.maps.stream_url');

        // The web with no address: the public map file. No credit text is needed.
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => '', 'attribution' => ''])->assertOk();
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'web')->assertJsonPath('stream_url', $public)->assertJsonPath('web_url', null)->assertJsonPath('address', null);

        // A link to a map file of the operator: read in parts, no credit text needed.
        $own = 'https://maps.example.test/planet/v4.pmtiles';
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'both', 'url' => 'http://maps.example.test/planet/v4.pmtiles'])->assertStatus(422);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'both', 'url' => $own])->assertOk();
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'both')->assertJsonPath('stream_url', $own)->assertJsonPath('web_url', null)
            ->assertJsonPath('address', $own)->assertJsonPath('web_origin', 'https://maps.example.test');

        // A tile service keeps its rules: the three places and the credit text.
        $tiles = 'https://tiles.example.test/{z}/{x}/{y}.png';
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'both', 'url' => $tiles, 'attribution' => 'Example maps'])->assertOk();
        $this->getJson('/api/maps/background')->assertJsonPath('web_url', $tiles)->assertJsonPath('stream_url', null)->assertJsonPath('address', $tiles);

        // A node that turned the internet file off, with no address typed, has only its local file.
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'both', 'url' => ''])->assertOk();
        config(['cga.maps.stream_url' => '']);
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'local')->assertJsonPath('stream_url', null);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => ''])->assertStatus(422);

        $this->assertTrue(AtlasSettings::isFileLink('https://h.example.test/a/b.PMTILES?v=2'));
        $this->assertFalse(AtlasSettings::isFileLink('https://h.example.test/{z}/{x}/{y}.pmtiles'));
        $this->assertFalse(AtlasSettings::isFileLink('https://h.example.test/tiles.png'));
    }

    public function test_opening_a_deep_pending_place_makes_it_boot_next(): void
    {
        $root = $this->place(null, 'root', 0);
        $a = $this->place($root, 'a', 1);
        $b = $this->place($root, 'b', 1);
        $a1 = $this->place($a, 'a1', 2);
        $deep = $this->place($a1, 'a1x', 3);
        $this->item($root, $root, 'root', 0, 'done');
        $this->item($root, $a, 'a', 1);
        $this->item($root, $b, 'b', 1);
        $this->item($root, $a1, 'a1', 2);
        $this->item($root, $deep, 'a1x', 3);

        $this->getJson("/api/jurisdictions/$deep/boot-state")->assertOk()->assertJsonPath('state', 'waiting');

        $opened = app(BootFront::class)->onOpen($deep, 'user:'.Str::uuid());
        $this->assertSame(['state' => 'starting', 'raised' => true], $opened);
        $this->getJson("/api/jurisdictions/$deep/boot-state")->assertJsonPath('state', 'starting');

        // The deep place and its waiting parents boot before the shallower place b.
        $order = [];
        $pile = new SubtreeBootService();
        while (($row = $pile->claim($root)) !== null) {
            $order[] = $row->slug;
            $pile->finalize($row->id, $row->claim_token, 'done');
        }
        $this->assertSame(['a', 'a1', 'a1x', 'b'], $order);
        $this->getJson("/api/jurisdictions/$deep/boot-state")->assertJsonPath('state', 'ready');
    }

    /**
     * W-0721: PostgreSQL refuses a row lock on the nullable side of an outer join. The claim joins
     * the place and the parent row with outer joins, so its lock names the pile row only.
     */
    public function test_the_claim_locks_the_pile_row_only_on_postgresql(): void
    {
        // The PostgreSQL grammar with no database behind it: the SQL text is built, nothing runs.
        $pg = new \Illuminate\Database\PostgresConnection(fn () => throw new \RuntimeException('This test runs no query on PostgreSQL.'), 'none', '', []);
        $sql = (new SubtreeBootService())->candidateQuery((string) Str::uuid(), now()->subMinutes(20), $pg)->toSql();

        $this->assertStringContainsString('from "subtree_boot_items" as "b" left join "jurisdictions" as "j"', $sql);
        $this->assertStringContainsString('left join "subtree_boot_items" as "p"', $sql);
        $this->assertStringEndsWith('for update of b', $sql);
        $this->assertSame(1, substr_count($sql, 'for update'));
        // A place someone opened is taken first, the oldest stamp first, then depth and name.
        $this->assertStringContainsString('order by case when b.boost_at is null then 1 else 0 end, "b"."boost_at" asc, "b"."depth" asc, "b"."slug" asc', $sql);

        // No claim of the service uses the lock of all joined rows.
        $source = (string) file_get_contents(app_path('Services/SubtreeBootService.php'));
        $this->assertStringNotContainsString('->lockForUpdate()', $source);
    }

    public function test_raised_places_are_taken_oldest_first_and_the_per_person_bound_holds(): void
    {
        $root = $this->place(null, 'root', 0);
        $this->item($root, $root, 'root', 0, 'done');
        $places = [];
        foreach (range(0, BootFront::PER_MINUTE + 1) as $n) {
            $slug = 'p'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            $places[$slug] = $this->place($root, $slug, 1);
            $this->item($root, $places[$slug], $slug, 1);
        }
        $front = app(BootFront::class);
        $me = 'user:'.Str::uuid();

        // Opened in reverse name order, a few seconds apart: the oldest raise boots first.
        $opened = array_reverse(array_keys($places));
        $raised = [];
        foreach ($opened as $slug) {
            $this->travel(2)->seconds();
            $r = $front->onOpen($places[$slug], $me);
            if ($r['raised']) {
                $raised[] = $slug;
            }
        }
        $this->assertCount(BootFront::PER_MINUTE, $raised, 'One person raises at most PER_MINUTE places a minute.');
        $last = end($opened);
        $this->assertSame('waiting', $front->onOpen($places[$last], $me)['state']);
        // Opening a raised place again costs nothing and stays at the front.
        $this->assertSame(['state' => 'starting', 'raised' => false], $front->onOpen($places[$raised[0]], $me));
        // Another person is not held by the first person's bound.
        $this->assertTrue($front->onOpen($places[$last], 'user:'.Str::uuid())['raised']);

        $pile = new SubtreeBootService();
        $first = [];
        foreach (range(1, BootFront::PER_MINUTE) as $_) {
            $row = $pile->claim($root);
            $first[] = $row->slug;
            $pile->finalize($row->id, $row->claim_token, 'done');
        }
        $this->assertSame($raised, $first, 'Raised places are taken in the order they were raised.');
    }

    private function place(?string $parent, string $slug, int $adm): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'parent_id' => $parent, 'slug' => $slug, 'name' => strtoupper($slug), 'adm_level' => $adm]);

        return $id;
    }

    private function item(string $root, string $jid, string $slug, int $depth, string $status = 'pending'): void
    {
        DB::table('subtree_boot_items')->insert([
            'id' => (string) Str::uuid(), 'root_id' => $root, 'jurisdiction_id' => $jid, 'slug' => $slug,
            'depth' => $depth, 'status' => $status, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
