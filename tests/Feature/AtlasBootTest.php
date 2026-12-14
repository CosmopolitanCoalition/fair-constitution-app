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

    public function test_opt_in_makes_one_point_and_the_count_is_one_at_the_floor(): void
    {
        $this->setFloor(1);
        $a = $this->person('ann@example.test', false, [10.1, 20.1]);

        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => true])->assertOk()->assertJsonPath('on_map', true);
        // A second click while on the map changes nothing.
        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => true])->assertOk();

        $layer = app(AtlasPeople::class)->layer();
        $this->assertCount(1, $layer['points']);
        $this->assertSame(1, $layer['people']);
        // A shown point is a cell centre and a count. No id, no name, no time.
        $this->assertCount(3, $layer['points'][0]);
        $this->assertSame(1, $layer['points'][0][2]);
        // The point sits at the centre of the 0.5 degree cell that holds the residence, not at the residence.
        $this->assertEqualsWithDelta(20.25, $layer['points'][0][0], 0.0001);
        $this->assertEqualsWithDelta(10.25, $layer['points'][0][1], 0.0001);
        $this->assertSame(1, (int) DB::table('atlas_people_cells')->value('people'));

        $state = app(AtlasOptInState::class)->forViewer((string) $a->id);
        $this->assertTrue($state['available']);
        $this->assertTrue($state['on']);
        $this->assertSame('/settings/map/presence', $state['url']);
        $this->assertFalse(app(AtlasOptInState::class)->forViewer(null)['available'], 'A visitor reads the page and cannot opt in.');
    }

    public function test_a_cell_below_the_floor_is_merged_into_a_coarser_cell_and_never_shown_alone(): void
    {
        $this->setFloor(2);
        $a = $this->person('ann@example.test', false, [10.1, 20.1]);
        $b = $this->person('bo@example.test', false, [10.6, 20.6]);

        $this->assertNull(app(AtlasPeople::class)->optIn((string) $a->id));
        $alone = app(AtlasPeople::class)->layer();
        $this->assertSame([], $alone['points'], 'One person below the floor is not shown.');
        $this->assertSame(0, $alone['people']);

        $this->assertNull(app(AtlasPeople::class)->optIn((string) $b->id));
        // Two different 0.5 degree cells, each below the floor, merge into one 1 degree cell.
        $this->assertSame(2, DB::table('atlas_people_cells')->count());
        $merged = app(AtlasPeople::class)->layer();
        $this->assertCount(1, $merged['points']);
        $this->assertSame(2, $merged['points'][0][2]);
        $this->assertSame(2, $merged['people']);
        $this->assertEqualsWithDelta(20.5, $merged['points'][0][0], 0.0001);
        $this->assertEqualsWithDelta(10.5, $merged['points'][0][1], 0.0001);
    }

    public function test_opt_out_removes_the_point_at_once(): void
    {
        $this->setFloor(1);
        $a = $this->person('ann@example.test', false, [48.2, 16.3]);
        $this->actingAs($a)->postJson('/settings/map/presence', ['on' => true])->assertOk();
        $this->assertSame(1, app(AtlasPeople::class)->layer()['people']);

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

        $this->actingAs($op)->postJson('/settings/map/node', ['on' => true])->assertOk()->assertJsonPath('node_listed', true);
        $nodes = app(AtlasPoints::class)->nodes();
        $this->assertCount(1, $nodes);
        $this->assertTrue($nodes[0]['self']);
        $this->assertNotNull(app(AtlasPoints::class)->ownNodePoint());

        $this->actingAs($op)->postJson('/settings/map/node', ['on' => false])->assertOk();
        $this->assertSame([], app(AtlasPoints::class)->nodes());
        $this->assertNull(AtlasPoints::cleanPoint(['lat' => 95, 'lng' => 0]), 'A point out of range from another node is dropped.');
    }

    public function test_a_web_service_choice_gives_a_background_with_no_local_file(): void
    {
        $op = $this->person('op@example.test', true);
        $citizen = $this->person('cy@example.test');

        // No tile service address ships as a default.
        $this->getJson('/api/maps/background')->assertOk()->assertJsonPath('mode', 'local')->assertJsonPath('web_url', null);

        $tiles = 'https://tiles.example.test/{z}/{x}/{y}.png';
        $this->actingAs($citizen)->putJson('/settings/map/background', ['mode' => 'web', 'url' => $tiles, 'attribution' => 'Example maps'])->assertStatus(403);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => 'http://tiles.example.test/{z}/{x}/{y}.png', 'attribution' => 'Example maps'])->assertStatus(422);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => 'https://tiles.example.test/tiles.png', 'attribution' => 'Example maps'])->assertStatus(422);
        $this->actingAs($op)->putJson('/settings/map/background', ['mode' => 'web', 'url' => $tiles, 'attribution' => ''])->assertStatus(422);
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'local');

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
        $this->getJson('/api/maps/background')->assertJsonPath('mode', 'local')->assertJsonPath('web_url', null);
        $this->assertSame([], app(AtlasSettings::class)->cspImgSources(), 'The page security policy names the host only while the web service is chosen.');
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
