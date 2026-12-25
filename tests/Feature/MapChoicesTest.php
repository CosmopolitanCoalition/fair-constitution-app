<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Atlas\AtlasPeople;
use App\Services\Atlas\AtlasPoints;
use App\Services\Atlas\MapChoiceMove;
use App\Services\Atlas\MapChoices;
use App\Services\Atlas\MapSquare;
use App\Services\Atlas\MapViewer;
use App\Services\Atlas\PlaceFacts;
use App\Services\Atlas\ResidencePoint;
use App\Services\Atlas\SpokenMapChoice;
use App\Services\Credentials\AssetOwners;
use App\Services\Feed\ScopeReader;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1116, the choices and the privacy rules: the floor of an area, the size of a square, the child
 * rule, the change of home, the audience of every read, and the proof that no answer and no row
 * holds a position finer than the square.
 *
 * Runs on the sqlite fixture connection. The area of a place and the overlap of a square are
 * PostGIS reads, so the test binds its own answers for those two.
 */
class MapChoicesTest extends TestCase
{
    private PlaceFacts $facts;

    private ScopeReader $scopes;

    /** @var array<string, string> name => id */
    private array $place = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'jurisdictions', 'residency_confirmations', 'organizations', 'household_members', 'map_choices', 'account_pictures',
            'atlas_settings', 'atlas_people_optins', 'atlas_people_cells', 'atlas_listed_points', 'subtree_boot_items'] as $table) {
            Schema::dropIfExists($table);
        }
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
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->integer('adm_level');
            $t->bigInteger('population')->nullable();
            $t->softDeletes();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('type')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('household_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('household_id');
            $t->uuid('user_id');
            $t->string('role');
            $t->string('status')->default('active');
            $t->boolean('is_minor')->default(false);
        });
        foreach (['2027_01_04_210000_create_atlas_boot_tables', '2027_02_03_100000_create_map_choices'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // planet > land > town > hamlet, and another land with a town of its own.
        foreach ([['planet', null, 0, 8000000], ['land', 'planet', 1, 900000], ['town', 'land', 2, 40000], ['hamlet', 'town', 3, 900],
            ['farm', 'hamlet', 4, 40], ['unknown', 'town', 3, null], ['other', 'planet', 1, 700000], ['port', 'other', 2, 60000]] as [$name, $up, $level, $people]) {
            $this->place[$name] = (string) Str::uuid();
            DB::table('jurisdictions')->insert(['id' => $this->place[$name], 'parent_id' => $up ? $this->place[$up] : null, 'name' => ucfirst($name), 'adm_level' => $level, 'population' => $people]);
        }

        $this->facts = new class extends PlaceFacts
        {
            /** @var array<string, float> */
            public array $areas = [];

            public bool $inside = true;

            public function areaKm2(string $placeId): ?float
            {
                return $this->areas[$placeId] ?? null;
            }

            public function touches(string $placeId, MapSquare $square): bool
            {
                return $this->inside;
            }

            public function middle(string $placeId): ?array
            {
                return [48.2, 16.3];
            }
        };
        // 40000 people on 400 km2 are 100 on each. 900 people on 90 km2 are 10 on each.
        $this->facts->areas = [$this->place['town'] => 400.0, $this->place['hamlet'] => 90.0, $this->place['land'] => 90000.0, $this->place['farm'] => 1.0];
        app()->instance(PlaceFacts::class, $this->facts);
        app()->instance(ResidencePoint::class, new class extends ResidencePoint
        {
            public function forPlace(string $jurisdictionId): ?array
            {
                return [48.2, 16.3];
            }
        });

        $this->scopes = new class implements ScopeReader
        {
            /** @var array<string, array<string, string>> */
            public array $homes = [];

            /** @var array<string, array<string, string>> */
            public array $orgs = [];

            public function households(string $userId, bool $writable = false): array
            {
                return $this->homes[$userId] ?? [];
            }

            public function organizations(string $userId): array
            {
                return $this->orgs[$userId] ?? [];
            }

            public function communities(string $userId): array
            {
                return [];
            }

            public function stewards(string $userId, string $scope, string $ref): bool
            {
                return false;
            }
        };
        app()->instance(ScopeReader::class, $this->scopes);
    }

    private function person(string $name, ?string $home = 'hamlet', bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name.' Legal', 'display_name' => $name, 'email' => strtolower($name).'@example.test', 'password' => Hash::make('pw'),
            'languages' => json_encode(['en', 'de']), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);
        if ($home !== null) {
            $this->live($id, $home);
        }

        return User::query()->findOrFail($id);
    }

    private function live(string $userId, string $home): void
    {
        DB::table('residency_confirmations')->where('user_id', $userId)->update(['is_active' => false]);
        for ($id = $this->place[$home]; $id !== null; $id = DB::table('jurisdictions')->where('id', $id)->value('parent_id')) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'jurisdiction_id' => $id, 'is_active' => true]);
        }
    }

    private function choices(): MapChoices
    {
        return app(MapChoices::class);
    }

    private function area(User $by, string $place, array $more = []): ?string
    {
        return $this->choices()->choose($by, 'person', (string) $by->id, $more + ['level' => 'area', 'place_id' => $this->place[$place], 'audience' => 'signed_in', 'fields' => ['name']]);
    }

    private function squareIn(float $lat = 48.2101, float $lng = 16.3702, int $km = 2): array
    {
        $s = MapSquare::at($lat, $lng, $km);

        return ['km' => $s->km, 'row' => $s->row, 'col' => $s->col];
    }

    public function test_everybody_starts_hidden(): void
    {
        $ann = $this->person('Ann');
        $state = $this->choices()->state($ann, 'person', (string) $ann->id);
        $this->assertSame('hidden', $state['level']);
        $this->assertSame([], $state['fields']);
        $this->assertNull($state['audience']);
        $this->assertSame([], $this->choices()->layer(MapViewer::person((string) $ann->id)));
        $this->assertSame(0, DB::table('map_choices')->count(), 'Reading makes no row.');
    }

    public function test_an_area_holds_enough_people_or_the_next_larger_place_is_used(): void
    {
        $ann = $this->person('Ann', 'farm');
        $uses = array_column($this->choices()->state($ann, 'person', (string) $ann->id)['places'], 'uses', 'name');
        $this->assertSame(['Farm', 'Hamlet', 'Town', 'Land', 'Planet'], array_keys($uses));
        $this->assertSame('Town', $uses['Farm']['name']);
        $this->assertSame('Town', $uses['Hamlet']['name']);
        $this->assertSame('Land', $uses['Land']['name']);

        $this->assertNull($this->area($ann, 'farm'));
        $entry = $this->choices()->entry(MapViewer::person((string) Str::uuid()), 'person', (string) $ann->id);
        $this->assertSame(['id' => $this->place['town'], 'name' => 'Town'], $entry['place']);
        $this->assertStringNotContainsString($this->place['farm'], json_encode(DB::table('map_choices')->get()), 'The small place is not written down.');

        // An unknown number of people counts as too few.
        $bo = $this->person('Bo', 'unknown');
        $this->assertNull($this->area($bo, 'unknown'));
        $this->assertSame($this->place['town'], DB::table('map_choices')->where('subject_id', (string) $bo->id)->value('place_id'));

        // The floor is asked again at each read.
        DB::table('jurisdictions')->where('id', $this->place['town'])->update(['population' => 4999]);
        $this->assertNull($this->choices()->entry(MapViewer::person((string) Str::uuid()), 'person', (string) $ann->id));
    }

    public function test_a_person_picks_only_from_the_places_of_the_confirmed_home(): void
    {
        $ann = $this->person('Ann');
        $this->assertNotNull($this->area($ann, 'port'), 'The town of another land.');
        $this->assertNotNull($this->area($ann, 'unknown'), 'A neighbour place, although its parent is one of hers.');
        $lost = $this->person('Lost', null);
        $this->assertNotNull($this->area($lost, 'town'));
        $this->assertNotNull($this->choices()->choose($lost, 'person', (string) $lost->id, ['level' => 'counted']));
        // Nobody chooses for somebody else.
        $this->assertNotNull($this->choices()->choose($lost, 'person', (string) $ann->id, ['level' => 'hidden']));
        $this->assertNotNull($this->choices()->hide($lost, 'person', (string) $ann->id));
        $this->assertNull($this->choices()->state($lost, 'person', (string) $ann->id));
        $this->assertSame(0, DB::table('map_choices')->count());
    }

    public function test_a_square_grows_until_it_has_room_for_enough_people(): void
    {
        // 100 people on each km2: 2 km hold 400, 4 km hold 1600.
        $ann = $this->person('Ann', 'town');
        $s = $this->choices()->square($ann, 'person', (string) $ann->id, ['square' => $this->squareIn()]);
        $this->assertSame(4, $s['km']);
        // 10 people on each km2: 8 km hold 640.
        $bo = $this->person('Bo', 'hamlet');
        $this->assertSame(8, $this->choices()->square($bo, 'person', (string) $bo->id, ['square' => $this->squareIn()])['km']);
        // A place with fewer than 500 people is not a measure. The next larger one is.
        $cy = $this->person('Cy', 'farm');
        $this->assertSame('Hamlet', $this->choices()->square($cy, 'person', (string) $cy->id, ['square' => $this->squareIn()])['place']['name']);
        // A dense place: never below 2 km.
        $this->facts->areas[$this->place['town']] = 4.0;
        $this->assertSame(2, $this->choices()->square($ann, 'person', (string) $ann->id, ['square' => $this->squareIn()])['km']);
        // Nobody lives near: no square is offered.
        $this->facts->areas[$this->place['town']] = 90000000.0;
        $this->assertIsString($this->choices()->square($ann, 'person', (string) $ann->id, ['square' => $this->squareIn()]));
        // The size is not known anywhere: no square.
        $this->facts->areas = [];
        $this->assertIsString($this->choices()->square($ann, 'person', (string) $ann->id, ['square' => $this->squareIn()]));
        $this->facts->areas = [$this->place['town'] => 400.0];
        $this->facts->inside = false;
        $this->assertIsString($this->choices()->square($ann, 'person', (string) $ann->id, ['square' => $this->squareIn()]));
    }

    public function test_every_square_of_the_grid_is_as_large_as_it_says_and_holds_its_point(): void
    {
        mt_srand(7);
        for ($i = 0; $i < 400; $i++) {
            $lat = mt_rand(-890000, 890000) / 10000;
            $lng = mt_rand(-1799999, 1799999) / 10000;
            foreach (MapSquare::sizes() as $km) {
                $s = MapSquare::at($lat, $lng, $km);
                $b = $s->bounds();
                $this->assertTrue($b['south'] <= $lat + 1e-5 && $lat <= $b['north'] + 1e-5 && $b['west'] <= $lng + 1e-5 && $lng <= $b['east'] + 1e-5, "$lat $lng $km");
                $high = ($b['north'] - $b['south']) * 110.574; // the shortest degree of latitude on the earth
                $wide = ($b['east'] - $b['west']) * 111.32 * cos(deg2rad(max(abs($b['north']), abs($b['south']))));
                $this->assertGreaterThanOrEqual($km - 0.01, $high);
                $this->assertTrue($wide >= $km - 0.01 || $b['east'] - $b['west'] >= 359.9, "$lat $lng $km $wide");
                $this->assertEquals($s, MapSquare::of($s->km, $s->row, $s->col));
            }
        }
        // The page makes the smallest square with the same sum (tests/js/mapSquare.test.mjs reads this file too).
        foreach (json_decode((string) file_get_contents(base_path('tests/fixtures/map_squares.json')), true) as [$lat, $lng, $km, $row, $col]) {
            $this->assertEquals(new MapSquare($km, $row, $col), MapSquare::at($lat, $lng, $km), "$lat $lng $km");
        }
        $this->assertNull(MapSquare::of(1, 5, 5), 'A size under the smallest one is no square.');
        $this->assertNull(MapSquare::of(3, 5, 5));
        $this->assertNull(MapSquare::of(2, 99999999, 5));
    }

    public function test_only_the_square_is_kept_and_no_answer_holds_a_finer_position(): void
    {
        $ann = $this->person('Ann', 'town');
        $uid = (string) $ann->id;
        // The page is not able to send a position: the square is three whole numbers.
        $this->actingAs($ann)->postJson('/settings/map/choice/square', ['type' => 'person', 'id' => $uid, 'level' => 'square', 'square' => ['lat' => 48.2101, 'lng' => 16.3702]])->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/map/choice/square', ['type' => 'person', 'id' => $uid, 'level' => 'square', 'square' => $this->squareIn()])
            ->assertOk()->assertJsonPath('km', 4);
        $this->assertSame(0, DB::table('map_choices')->count(), 'A tap saves nothing.');
        $body = ['type' => 'person', 'id' => $uid, 'level' => 'square', 'square' => $this->squareIn(), 'audience' => 'public', 'fields' => ['name'], 'confirm_public' => true];
        $this->actingAs($ann)->postJson('/settings/map/choice/preview', $body)->assertOk()->assertJsonPath('stranger.name', 'Ann')->assertJsonPath('stranger.square.km', 4);
        $this->actingAs($ann)->putJson('/settings/map/choice', $body)->assertOk()->assertJsonPath('choice.level', 'square')->assertJsonPath('choice.square.km', 4);

        $row = (array) DB::table('map_choices')->first();
        $this->assertSame(4, (int) $row['square_km'], 'The size the rules allow, not the one that was sent.');
        $this->assertNull($row['place_id'], 'The home place is not written with a square.');
        $this->assertSame([], array_values(array_filter(array_keys($row), fn ($c) => preg_match('/lat|lng|lon|geom|point/', $c) === 1)));
        $this->assertStringNotContainsString($this->place['town'], json_encode($row));

        // Two people in one square give the same shape, wherever in it they tapped.
        $b = $this->choices()->entry(MapViewer::stranger(), 'person', $uid)['square']['bounds'];
        $near = $this->choices()->square($ann, 'person', $uid, ['square' => $this->squareIn(($b['south'] * 3 + $b['north']) / 4, ($b['west'] * 3 + $b['east']) / 4)]);
        $this->assertSame($b, $near['bounds']);
        foreach ([MapViewer::stranger(), MapViewer::box('peer'), MapViewer::person((string) Str::uuid())] as $viewer) {
            foreach ($this->choices()->layer($viewer) as $entry) {
                $this->assertSame(['bounds', 'col', 'km', 'row'], collect(array_keys($entry['square']))->sort()->values()->all());
                $this->assertGreaterThanOrEqual(2 / 111.7, $entry['square']['bounds']['north'] - $entry['square']['bounds']['south']);
                $this->assertStringNotContainsString($uid, json_encode($entry), 'The id of the person is in no entry that did not tick the card or the picture.');
            }
        }
        // A size written by hand under the smallest one shows nothing.
        DB::table('map_choices')->update(['square_km' => 1]);
        $this->assertNull($this->choices()->entry(MapViewer::stranger(), 'person', $uid));

        // The rules never read the location checks of a residence claim or the position of a device.
        foreach (['MapChoices', 'PlaceFacts', 'MapSquare'] as $class) {
            $this->assertStringNotContainsStringIgnoringCase('location_ping', (string) file_get_contents(app_path("Services/Atlas/$class.php")));
        }
        foreach (['Components/Map/MapChoiceFlow.vue', 'Components/Map/MapShape.vue', 'lib/mapChoice.js'] as $file) {
            $this->assertStringNotContainsStringIgnoringCase('geolocation', (string) file_get_contents(resource_path("js/$file")));
        }
    }

    public function test_each_reader_sees_only_what_was_opened_to_them(): void
    {
        $ann = $this->person('Ann', 'town');
        $friend = $this->person('Friend', 'town');
        $other = $this->person('Other', 'town');
        $home = (string) Str::uuid();
        $this->scopes->homes = [(string) $ann->id => [$home => 'Home'], (string) $friend->id => [$home => 'Home']];
        $see = fn () => array_map(fn ($v) => count($this->choices()->layer($v)), [
            'stranger' => MapViewer::stranger(), 'box' => MapViewer::box('peer'), 'other' => MapViewer::person((string) $other->id),
            'friend' => MapViewer::person((string) $friend->id), 'self' => MapViewer::person((string) $ann->id),
        ]);
        $this->assertNotNull($this->area($ann, 'town', ['audience' => 'household', 'audience_ref' => (string) Str::uuid()]), 'A household she is not in.');
        $this->assertNull($this->area($ann, 'town', ['audience' => 'household', 'audience_ref' => $home]));
        $this->assertSame(['stranger' => 0, 'box' => 0, 'other' => 0, 'friend' => 1, 'self' => 1], $see());
        $this->assertNull($this->area($ann, 'town', ['audience' => 'signed_in']));
        $this->assertSame(['stranger' => 0, 'box' => 0, 'other' => 1, 'friend' => 1, 'self' => 1], $see());
        $this->assertNull($this->area($ann, 'town', ['audience' => 'linked']));
        $this->assertSame(['stranger' => 0, 'box' => 1, 'other' => 1, 'friend' => 1, 'self' => 1], $see());
        // Open to everybody needs the plain yes.
        $this->assertNotNull($this->area($ann, 'town', ['audience' => 'public']));
        $this->assertSame(0, $see()['stranger']);
        $this->assertNull($this->area($ann, 'town', ['audience' => 'public', 'confirm_public' => true]));
        $this->assertSame(['stranger' => 1, 'box' => 1, 'other' => 1, 'friend' => 1, 'self' => 1], $see());

        // Leaving the household ends the view of its members.
        $this->assertNull($this->area($ann, 'town', ['audience' => 'household', 'audience_ref' => $home]));
        $this->scopes->homes[(string) $ann->id] = [];
        $this->assertSame(0, $see()['friend']);

        // A hidden subject, a refused one and an unknown one give the same answer.
        $this->assertNull($this->choices()->entry(MapViewer::stranger(), 'person', (string) $ann->id));
        $this->assertNull($this->choices()->entry(MapViewer::stranger(), 'person', (string) $other->id));
        $this->assertNull($this->choices()->entry(MapViewer::stranger(), 'person', (string) Str::uuid()));
        $this->assertNull($this->choices()->hide($ann, 'person', (string) $ann->id));
        $this->assertSame(['stranger' => 0, 'box' => 0, 'other' => 0, 'friend' => 0, 'self' => 0], $see());
    }

    public function test_only_the_ticked_things_show_and_the_legal_name_never(): void
    {
        $ann = $this->person('Ann', 'town');
        $this->assertNull($this->area($ann, 'town', ['fields' => [], 'note' => 'not ticked']));
        $viewer = MapViewer::person((string) Str::uuid());
        $entry = $this->choices()->entry($viewer, 'person', (string) $ann->id);
        $this->assertSame(['id', 'type', 'level', 'place'], array_keys($entry));

        $this->assertNull($this->area($ann, 'town', ['fields' => ['name', 'languages', 'note', 'password'], 'note' => "I repair\nbicycles"]));
        $entry = $this->choices()->entry($viewer, 'person', (string) $ann->id);
        $this->assertSame(['id', 'type', 'level', 'place', 'name', 'languages', 'note'], array_keys($entry));
        $this->assertSame('Ann', $entry['name']);
        $this->assertSame('I repair bicycles', $entry['note']);
        $this->assertStringNotContainsString('Legal', json_encode($entry));
        $this->assertNotNull($this->area($ann, 'town', ['fields' => ['note'], 'note' => str_repeat('a', 161)]));
    }

    public function test_a_child_is_hidden_or_counted_and_never_named(): void
    {
        $kid = $this->person('Kid', 'town');
        $uid = (string) $kid->id;
        $this->assertNull($this->area($kid, 'town'));
        $this->assertNotNull($this->choices()->entry(MapViewer::person((string) Str::uuid()), 'person', $uid));

        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => (string) Str::uuid(), 'user_id' => $uid, 'role' => 'child']);
        // An entry made before the household said "child" stops at once.
        $this->assertNull($this->choices()->entry(MapViewer::person((string) Str::uuid()), 'person', $uid));
        $this->assertSame(['hidden', 'counted'], $this->choices()->state($kid, 'person', $uid)['levels']);
        $this->assertSame('hidden', $this->choices()->state($kid, 'person', $uid)['level'], 'The page says what readers get.');
        $this->assertNotNull($this->area($kid, 'town'));
        $this->assertIsString($this->choices()->square($kid, 'person', $uid, ['square' => $this->squareIn()]));
        $this->assertNull($this->choices()->choose($kid, 'person', $uid, ['level' => 'counted']));
        $this->assertTrue(app(AtlasPeople::class)->isOn($uid));

        DB::table('household_members')->update(['role' => 'adult', 'is_minor' => true]);
        $this->assertNotNull($this->area($kid, 'town'));
    }

    public function test_a_move_hides_the_entry_until_a_new_choice(): void
    {
        $ann = $this->person('Ann', 'town');
        $uid = (string) $ann->id;
        $this->assertNull($this->area($ann, 'town'));
        $this->live($uid, 'port');
        // The read itself sees the new home, also before the hook has run.
        $this->assertNull($this->choices()->entry(MapViewer::person((string) Str::uuid()), 'person', $uid));
        app(MapChoiceMove::class)->residenceChanged($uid);
        $this->assertTrue($this->choices()->state($ann, 'person', $uid)['held']);
        // A return to the old home does not show the old entry again.
        $this->live($uid, 'town');
        $this->assertNull($this->choices()->entry(MapViewer::person((string) Str::uuid()), 'person', $uid));
        $this->assertSame([], $this->choices()->layer(MapViewer::person($uid)));
        $this->assertNull($this->area($ann, 'town'));
        $this->assertNotNull($this->choices()->entry(MapViewer::person((string) Str::uuid()), 'person', $uid));

        // The nameless count is taken back too, and the residence service calls the rule at a move.
        $this->assertNull($this->choices()->choose($ann, 'person', $uid, ['level' => 'counted']));
        $this->assertTrue(app(AtlasPeople::class)->isOn($uid));
        $this->live($uid, 'port');
        app(MapChoiceMove::class)->residenceChanged($uid);
        $this->assertFalse(app(AtlasPeople::class)->isOn($uid));
        $this->assertStringContainsString('MapChoiceMove::class)->residenceChanged((string) $claim->user_id)', (string) file_get_contents(app_path('Services/ResidencyService.php')));
    }

    public function test_the_levels_never_show_together_and_the_older_switches_keep_their_meaning(): void
    {
        $ann = $this->person('Ann', 'town', true);
        $uid = (string) $ann->id;
        // Somebody counted before this feature stays counted, with no row made for them.
        $this->assertNull(app(AtlasPeople::class)->optIn($uid));
        $this->assertSame('counted', $this->choices()->state($ann, 'person', $uid)['level']);
        $this->assertSame(0, DB::table('map_choices')->count());
        $this->assertNull($this->area($ann, 'town'));
        $this->assertFalse(app(AtlasPeople::class)->isOn($uid), 'An area is not counted a second time.');
        $this->actingAs($ann)->postJson('/settings/map/presence', ['on' => true])->assertOk()->assertJsonPath('choice.level', 'counted');
        $this->assertSame([], $this->choices()->layer(MapViewer::person($uid)));
        $this->actingAs($ann)->postJson('/settings/map/presence', ['on' => false])->assertOk()->assertJsonPath('choice.level', 'hidden');
        $this->assertFalse(app(AtlasPeople::class)->isOn($uid));

        // The node: no place, no entry. The home of the operator is never taken on its own.
        $node = ['level' => 'area', 'audience' => 'linked', 'fields' => ['name']];
        $this->assertNotNull($this->choices()->choose($ann, 'node', 'self', $node));
        $this->actingAs($ann)->postJson('/settings/map/node', ['on' => true])->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/map/node', ['on' => true, 'place_id' => $this->place['port']])->assertOk()->assertJsonPath('node_choice.legacy', true);
        $this->assertNull($this->choices()->choose($ann, 'node', 'self', $node + ['place_id' => $this->place['farm']]));
        $this->assertFalse(app(AtlasPoints::class)->isListed('node', 'self'), 'The older point goes when an area is chosen.');
        $this->assertSame('Town', $this->choices()->entry(MapViewer::box('peer'), 'node', 'self')['place']['name']);
        $this->assertNull($this->choices()->entry(MapViewer::stranger(), 'node', 'self'));
        $this->assertNotNull($this->choices()->choose($ann, 'node', 'self', ['level' => 'counted']));
        $citizen = $this->person('Citizen', 'town');
        $this->assertNotNull($this->choices()->hide($citizen, 'node', 'self'));
        $this->assertNull($this->choices()->hide($ann, 'node', 'self'));
        $this->assertSame([], $this->choices()->layer(MapViewer::box('peer')));
        // Every change raises the revision, so another box can tell the newer one.
        $this->assertSame(2, (int) DB::table('map_choices')->where('subject_type', 'node')->value('revision'));
    }

    public function test_an_organization_shows_its_own_place_or_a_larger_one_by_the_word_of_its_agent(): void
    {
        $agent = $this->person('Agent', 'port');
        $member = $this->person('Member', 'town');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Example Works', 'type' => 'business', 'jurisdiction_id' => $this->place['hamlet'], 'created_at' => now(), 'updated_at' => now()]);
        $owners = \Mockery::mock(AssetOwners::class);
        $owners->shouldReceive('manages')->andReturnUsing(fn ($by, $type, $id) => $id === $org && (string) $by->id === (string) $agent->id);
        $owners->shouldReceive('managed')->andReturn([]);
        app()->instance(AssetOwners::class, $owners);
        $in = ['level' => 'area', 'place_id' => $this->place['hamlet'], 'audience' => 'organization', 'fields' => ['name', 'kind']];

        $this->assertNotNull($this->choices()->choose($member, 'organization', $org, $in));
        $this->assertNotNull($this->choices()->choose($agent, 'organization', $org, ['place_id' => $this->place['port']] + $in), 'The place of the agent is not the place of the organization.');
        $this->assertNull($this->choices()->choose($agent, 'organization', $org, $in));
        $this->scopes->orgs = [(string) $member->id => [$org => 'Example Works']];
        $entry = $this->choices()->entry(MapViewer::person((string) $member->id), 'organization', $org);
        $this->assertSame(['Town', 'Example Works', 'business'], [$entry['place']['name'], $entry['name'], $entry['kind']]);
        $this->assertNull($this->choices()->entry(MapViewer::person((string) Str::uuid()), 'organization', $org));
        $this->assertCount(1, $this->choices()->layer(MapViewer::person((string) $member->id)));
        // The organization moves: hidden until its agent chooses again.
        DB::table('organizations')->update(['jurisdiction_id' => $this->place['port']]);
        $this->assertNull($this->choices()->entry(MapViewer::person((string) $member->id), 'organization', $org));
        $this->assertTrue($this->choices()->state($agent, 'organization', $org)['held']);
    }

    public function test_the_assistant_says_the_choice_and_changes_it_after_one_sentence(): void
    {
        $ann = $this->person('Ann', 'farm');
        $uid = (string) $ann->id;
        $tool = app(SpokenMapChoice::class);
        $this->assertSame('Hidden on the map. Nobody sees it.', $tool->read($uid)['text']);
        foreach ([
            'show me on the map as my area with my name' => ['whose' => 'me', 'level' => 'area', 'place' => 'Town', 'who' => 'signed_in', 'with_name' => true],
            'show me on the map in Land to everybody' => ['whose' => 'me', 'level' => 'area', 'place' => 'Land', 'who' => 'public', 'with_name' => false],
            'count me on the map' => ['whose' => 'me', 'level' => 'counted'],
            'hide me on the map' => ['whose' => 'me', 'level' => 'hidden'],
            'show me on the map in a closer square' => ['whose' => 'me', 'level' => 'square'],
            'hide this box on the map' => ['whose' => 'box', 'level' => 'hidden'],
        ] as $said => $values) {
            $got = $tool->prepared($uid, ['text' => $said]);
            $this->assertSame($values, $got, $said);
            $this->assertSame($got, $tool->prepared($uid, $got), 'The values of the card stay the same when they are read again.');
        }
        $area = $tool->prepared($uid, ['text' => 'show me on the map in Land to everybody']);
        $this->assertNull($tool->missing($uid, $area));
        $this->assertSame('The map shows you as the area Land, without your name. Anybody on the internet can see and copy this.', $tool->sentence($uid, $area));
        $this->assertSame(0, DB::table('map_choices')->count(), 'The card changes nothing.');
        $this->assertSame($tool->sentence($uid, $area), $tool->run($uid, $area)['text']);
        $this->assertSame('Shown on the map as the area Land. Anybody on the internet can see and copy this.', $tool->read($uid)['text']);
        $this->assertStringContainsString('Map settings', (string) $tool->missing($uid, ['level' => 'square']));
        $this->assertNotNull($tool->missing($uid, ['whose' => 'box', 'level' => 'hidden']), 'Only the operator hides the box.');
        $this->assertNull($tool->missing($uid, ['level' => 'hidden']));
        $tool->run($uid, ['level' => 'hidden']);
        $this->assertSame('Hidden on the map. Nobody sees it.', $tool->read($uid)['text']);
        $lost = $this->person('Lost', null);
        $this->assertNotNull($tool->missing((string) $lost->id, ['level' => 'area']));
        // Two households: the person picks one on the page.
        $this->scopes->homes = [$uid => [(string) Str::uuid() => 'One', (string) Str::uuid() => 'Two']];
        $this->assertNotNull($tool->missing($uid, ['level' => 'area', 'who' => 'household']));
    }

    public function test_a_closed_account_leaves_the_map(): void
    {
        $ann = $this->person('Ann', 'town');
        $this->assertNull($this->area($ann, 'town', ['audience' => 'public', 'confirm_public' => true]));
        $this->choices()->accountClosed((string) $ann->id);
        $this->assertSame([], $this->choices()->layer(MapViewer::stranger()));
        $this->assertStringContainsString('MapChoices::class)->accountClosed($userId)', (string) file_get_contents(app_path('Services/Account/AccountClose.php')));
        $this->assertStringContainsString("['map_choices', \$own]", (string) file_get_contents(app_path('Services/Account/AccountPurge.php')));
        $this->assertStringContainsString("'map_choices'", (string) file_get_contents(app_path('Services/Account/ExportSections.php')));
    }

    public function test_the_page_state_needs_a_sign_in_and_bad_input_is_refused(): void
    {
        $this->getJson('/settings/map/data')->assertStatus(401);
        $this->putJson('/settings/map/choice', [])->assertStatus(401);
        $ann = $this->person('Ann', 'town');
        $this->actingAs($ann)->putJson('/settings/map/choice', ['type' => 'person', 'id' => (string) $ann->id, 'level' => 'exact'])->assertStatus(422);
        $this->actingAs($ann)->getJson('/settings/map/data')->assertOk()->assertJsonPath('choice.level', 'hidden')->assertJsonPath('node_choice', null)->assertJsonPath('k_floor_least', 3);
    }
}
