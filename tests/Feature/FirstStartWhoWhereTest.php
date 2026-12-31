<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\FirstStart\OwnerAccount;
use App\Services\ResidencyService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * First start, lane S4: who you are, your home, what you want, where this box is, your places.
 *
 * The owner is made only while the box has none. The home is a household of one. The answers of
 * "What you want" switch on their parts and add their steps. A person keeps more than one place;
 * the first fixed place is the home and its residency goes through the one residency path; a place
 * "on the move" has no jurisdiction and files no residency. The typed-place search reads the name
 * table only. Runs on the sqlite fixture connection; PostGIS reads are replaced by a mock of
 * ResidencyService (locateJurisdiction, ancestorChain, openClaimFor, declareHome).
 */
class FirstStartWhoWhereTest extends TestCase
{
    private const J_PLANET = '00000000-0000-4000-8000-000000000000';

    private const J_COUNTRY = '00000000-0000-4000-8000-000000000001';

    private const J_TOWN = '00000000-0000-4000-8000-000000000004';

    private const J_HOOD = '00000000-0000-4000-8000-000000000006';

    private const J_WORK = '00000000-0000-4000-8000-000000000044';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('operator_accounts');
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
            $t->string('locale')->default('en');
            $t->timestampTz('terms_accepted_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();

        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('type');
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['org_staff_grants', 'household_setting_rules', 'household_homes', 'person_places'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_09_13_190000_org_staff_grants', '2026_12_25_100000_household_kit', '2027_01_03_140000_household_setting_rules',
            '2027_01_06_100000_create_household_homes', '2027_01_12_100100_create_person_places'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function settings(): ?object
    {
        return DB::table('instance_settings')->first();
    }

    private function firstRun(): array
    {
        return (array) json_decode((string) $this->settings()->first_run, true);
    }

    /** Makes the owner through the Who screen and acts as them. */
    private function owner(string $way = 'pair'): User
    {
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => '  Kitchen   box ', 'sign_in' => $way])->assertOk();
        $owner = User::query()->firstOrFail();
        $this->actingAs($owner);

        return $owner;
    }

    /** The planet-first chain the residency service gives for one of the fixture places. */
    private static function chainFor(string $id): array
    {
        $rows = [
            (object) ['id' => self::J_PLANET, 'name' => 'Earth', 'slug' => 'earth', 'adm_level' => 0],
            (object) ['id' => self::J_COUNTRY, 'name' => 'Velmora', 'slug' => 'velmora', 'adm_level' => 1],
            (object) ['id' => self::J_TOWN, 'name' => 'Marrowford', 'slug' => 'marrowford', 'adm_level' => 4],
        ];
        if ($id === self::J_HOOD) {
            $rows[] = (object) ['id' => self::J_HOOD, 'name' => 'Willow Bend', 'slug' => 'willow-bend', 'adm_level' => 6];
        }
        if ($id === self::J_WORK) {
            $rows[] = (object) ['id' => self::J_WORK, 'name' => 'Harbor Row', 'slug' => 'harbor-row', 'adm_level' => 6];
        }

        return $rows;
    }

    /** Replaces the PostGIS reads and the residency filing. */
    private function residency(int $declares, ?string $home = null): void
    {
        $this->mock(ResidencyService::class, function (MockInterface $m) use ($declares, $home) {
            $m->shouldReceive('ancestorChain')->andReturnUsing(fn (string $id) => self::chainFor($id));
            $m->shouldReceive('locateJurisdiction')->andReturnUsing(fn (float $lat, float $lng) => (object) ['id' => self::J_WORK, 'name' => 'Harbor Row', 'slug' => 'harbor-row', 'adm_level' => 6]);
            $m->shouldReceive('openClaimFor')->andReturn(null);
            // The rule the page shows: the server's answer, passed through as it is.
            $m->shouldReceive('rule')->andReturn(['instant' => false, 'days' => 30]);
            $expect = $m->shouldReceive('declareHome')->times($declares);
            if ($home !== null) {
                $expect->withArgs(fn (User $u, string $id) => $id === $home);
            }
            $expect->andReturn(true);
        });
    }

    public function test_the_owner_is_made_only_while_the_box_has_none(): void
    {
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => '  Kitchen   box ', 'sign_in' => 'pair'])
            ->assertOk()->assertJsonPath('sign_in', 'pair')->assertJsonPath('box_name', 'Kitchen box')->assertJsonPath('placeholder_email', true);

        $owner = User::query()->firstOrFail();
        $this->assertTrue((bool) $owner->is_operator);
        $this->assertSame((string) $owner->id, (string) $this->settings()->first_run_owner_id);
        $this->assertSame('Kitchen box', $this->settings()->instance_name);
        $this->assertTrue(OwnerAccount::placeholderEmail($owner->email));
        $this->assertStringEndsNotWith('.invalid', $owner->email);
        $this->assertSame('pair', $this->firstRun()['owner_sign_in']);
        $this->assertAuthenticatedAs($owner);

        // A second visitor, signed in or not, cannot make another owner.
        $this->signOut();
        $this->postJson('/first-start/who', ['name' => 'Mallory', 'box_name' => 'Mine', 'sign_in' => 'pair'])->assertStatus(409);
        $this->actingAs($owner)->postJson('/first-start/who', ['name' => 'Again', 'box_name' => 'Again', 'sign_in' => 'pair'])->assertStatus(409);
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame('Kitchen box', $this->settings()->instance_name);
    }

    public function test_an_account_made_another_way_blocks_the_owner_step(): void
    {
        DB::table('users')->insert(['id' => (string) Str::uuid(), 'name' => 'Early', 'email' => 'early@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Box', 'sign_in' => 'pair'])->assertStatus(409);
        $this->assertNull($this->settings()?->first_run_owner_id);
    }

    public function test_the_password_way_is_the_last_choice_and_needs_its_fields(): void
    {
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Box', 'sign_in' => 'password'])->assertStatus(422);
        $this->assertSame(0, DB::table('users')->count());

        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Box', 'sign_in' => 'password', 'email' => 'lena@example.test',
            'password' => 'a-long-test-phrase', 'password_confirmation' => 'a-long-test-phrase', 'timezone' => 'Europe/Warsaw'])
            ->assertOk()->assertJsonPath('placeholder_email', false);
        $owner = User::query()->firstOrFail();
        $this->assertSame('lena@example.test', $owner->email);
        $this->assertTrue(Hash::check('a-long-test-phrase', $owner->password));
        $this->assertSame('Europe/Warsaw', $owner->timezone);
        $this->assertSame(['passkey', 'pair', 'password'], OwnerAccount::SIGN_IN);
    }

    public function test_the_passkey_and_pair_ways_store_no_known_password(): void
    {
        $owner = $this->owner('passkey');
        $this->assertFalse(Hash::check('', $owner->password));
        $this->assertSame('passkey', $this->firstRun()['owner_sign_in']);

        // Read on a virtual PC with no passkey: the owner cancelled, and the last page still said "passkey".
        Schema::dropIfExists('user_passkeys');
        Schema::create('user_passkeys', fn ($t) => $t->string('user_id'));
        $this->postJson('/first-start/summary')->assertOk()->assertJsonPath('sign_in', 'pair');
        DB::table('user_passkeys')->insert(['user_id' => $owner->id]);
        $this->postJson('/first-start/summary')->assertOk()->assertJsonPath('sign_in', 'passkey');
    }

    public function test_the_home_is_a_household_of_one_made_once(): void
    {
        $owner = $this->owner();

        $first = $this->postJson('/first-start/home', ['member' => 'nohome'])->assertOk()->assertJsonPath('member', 'nohome')->json();
        $again = $this->postJson('/first-start/home', ['member' => 'live'])->assertOk()->json();

        $this->assertSame($first['household']['id'], $again['household']['id']);
        $members = DB::table('household_members')->where('household_id', $first['household']['id'])->get();
        $this->assertCount(1, $members);
        $this->assertSame((string) $owner->id, (string) $members[0]->user_id);
        $this->assertSame('head', $members[0]->role);
        $this->assertSame(1, DB::table('households')->count());
        $this->assertSame('live', $this->firstRun()['member']);
    }

    public function test_a_person_from_another_box_of_their_own_keeps_the_same_household(): void
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        \App\Services\Household\HomeHousehold::$from = ['id' => $id, 'name' => 'Linden house'];
        try {
            $this->postJson('/first-start/who', ['name' => 'Ann', 'box_name' => 'Second box', 'sign_in' => 'pair'])->assertOk();
        } finally {
            \App\Services\Household\HomeHousehold::$from = null;
        }
        $out = $this->postJson('/first-start/home', ['member' => 'live'])->assertOk()->json();
        $this->assertSame(['id' => $id, 'name' => 'Linden house'], $out['household']);
        $this->assertSame(1, DB::table('households')->count());
    }

    public function test_a_person_who_lives_here_names_the_household(): void
    {
        $this->owner();

        $out = $this->postJson('/first-start/home', ['member' => 'live', 'household_name' => 'Linden house'])->assertOk()->json();
        $this->assertSame('Linden house', $out['household']['name']);
        $this->assertSame('Linden house', DB::table('households')->value('name'));
    }

    public function test_the_answers_switch_on_their_parts_and_add_their_steps(): void
    {
        $owner = $this->owner();
        // A saved profile with only the Individual kit, so the switch is visible.
        DB::table('instance_settings')->update(['hosted_node_types' => json_encode(['individual'])]);

        $out = $this->postJson('/first-start/uses', ['uses' => ['business', 'household', 'household']])->assertOk()->json();

        $this->assertSame(['household', 'business'], $out['uses']);
        $this->assertSame(['individual', 'household', 'organization'], $out['kits']);
        $this->assertSame(['household', 'organization'], $out['switched_on']);
        $this->assertSame(['people', 'reach', 'organization'], $out['steps']);
        $hosted = json_decode((string) $this->settings()->hosted_node_types, true);
        $this->assertContains('household', $hosted);
        $this->assertContains('organization', $hosted);
        $this->assertNotContains('community', $hosted);
        $this->assertSame(['household', 'business'], $this->firstRun()['uses']);

        // An unknown answer is refused. A person who is not the owner cannot switch parts.
        $this->postJson('/first-start/uses', ['uses' => ['casino']])->assertStatus(422);
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Guest', 'email' => 'guest@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::query()->findOrFail($id))->postJson('/first-start/uses', ['uses' => ['community']])->assertForbidden();
        $this->assertNotContains('community', json_decode((string) $this->settings()->hosted_node_types, true));
        $this->assertNotNull($owner->id);
    }

    public function test_a_person_keeps_more_than_one_place_and_the_first_is_the_home(): void
    {
        $this->residency(1, self::J_HOOD);
        $owner = $this->owner();

        $out = $this->postJson('/first-start/places', ['places' => [
            ['label' => 'Home', 'mode' => 'place', 'jurisdiction_id' => self::J_HOOD],
            ['label' => 'Work', 'mode' => 'coords', 'lat' => 51.21, 'lng' => -2.64],
            ['label' => 'Second home', 'mode' => 'place', 'jurisdiction_id' => self::J_TOWN],
        ]])->assertOk()->json();

        $this->assertSame('confirmed', $out['residency']);
        $this->assertSame(['instant' => false, 'days' => 30], $out['rule'], 'the rule is the answer of the residency service');
        $this->assertSame(['Home', 'Work', 'Second home'], array_column($out['places'], 'label'));
        $this->assertSame([true, false, false], array_column($out['places'], 'is_home'));
        $this->assertSame(['Willow Bend', 'Marrowford', 'Velmora', 'Earth'], array_column($out['places'][0]['chain'], 'name'));
        $this->assertSame(self::J_WORK, $out['places'][1]['jurisdiction_id']);

        $rows = DB::table('person_places')->where('user_id', (string) $owner->id)->orderBy('position')->get();
        $this->assertCount(3, $rows);
        $this->assertFalse(Schema::hasColumn('person_places', 'lat'), 'coordinates are never stored');
        $this->assertSame(['mode' => 'place', 'label' => 'Home', 'jurisdiction_id' => self::J_HOOD], $this->firstRun()['box_place']);

        // Saving again replaces the list; it never grows by itself. The same home files no second claim.
        $this->postJson('/first-start/places', ['places' => [['label' => 'Home', 'mode' => 'place', 'jurisdiction_id' => self::J_HOOD]]])->assertOk()
            ->assertJsonPath('residency', 'kept');
        $this->assertSame(1, DB::table('person_places')->where('user_id', (string) $owner->id)->count());
    }

    public function test_the_clocks_of_a_country_are_offered_once_each(): void
    {
        $us = \App\Support\CountryZones::forCountry('USA');
        $zones = array_column($us, 'zone');
        foreach (['America/New_York', 'America/Chicago', 'America/Denver', 'America/Phoenix', 'America/Los_Angeles', 'Pacific/Honolulu'] as $zone) {
            $this->assertContains($zone, $zones);
        }
        $this->assertNotContains('America/Detroit', $zones, 'it has the same clock as New York');
        $this->assertLessThan(10, count($us));
        $this->assertSame('New York', array_column($us, 'city', 'zone')['America/New_York']);
        $this->assertSame(['Atlantic/Canary', 'Europe/Madrid'], array_column(\App\Support\CountryZones::forCountry('ESP'), 'zone'));
        $this->assertSame(['Europe/Berlin'], array_column(\App\Support\CountryZones::forCountry('DEU'), 'zone'));
        $this->assertSame([], \App\Support\CountryZones::forCountry(''));
        $this->assertSame([], \App\Support\CountryZones::forCountry('XKX'));
    }

    public function test_the_time_zone_is_asked_and_kept_only_while_the_person_has_none(): void
    {
        $this->residency(1, self::J_HOOD);
        $owner = $this->owner();
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('iso_code')->nullable();
        });
        DB::table('jurisdictions')->insert(['id' => self::J_HOOD, 'iso_code' => 'USA']);
        $ask = fn () => $this->postJson('/first-start/where/locate', ['jurisdiction_id' => self::J_HOOD])->assertOk()->json('zones');
        $this->assertContains('America/New_York', array_column($ask(), 'zone'));
        $save = fn (string $zone) => $this->postJson('/first-start/places', ['timezone' => $zone, 'places' => [['label' => 'Home', 'mode' => 'place', 'jurisdiction_id' => self::J_HOOD]]]);
        $save('Nowhere/Town')->assertStatus(422);
        $save('America/New_York')->assertOk();
        $this->assertSame('America/New_York', DB::table('users')->where('id', $owner->id)->value('timezone'));
        $this->app['auth']->user()?->refresh();
        $this->assertSame([], $ask());
        $save('Europe/Madrid')->assertOk();
        $this->assertSame('America/New_York', DB::table('users')->where('id', $owner->id)->value('timezone'));
    }

    public function test_on_the_move_has_no_place_and_files_no_residency(): void
    {
        $this->residency(0);
        $owner = $this->owner();

        $out = $this->postJson('/first-start/places', ['places' => [['label' => 'The van', 'mode' => 'move']]])->assertOk()->json();

        $this->assertSame('none', $out['residency']);
        $this->assertNull($out['rule'], 'no fixed home, no rule to show');
        $this->assertNull($out['places'][0]['jurisdiction_id']);
        $this->assertNull($out['places'][0]['chain']);
        $this->assertFalse($out['places'][0]['is_home']);
        $this->assertSame('move', DB::table('person_places')->where('user_id', (string) $owner->id)->value('mode'));
        $this->assertSame('move', $this->firstRun()['box_place']['mode']);

        // A fixed place given after "on the move" is still the home.
        $this->residency(1, self::J_TOWN);
        $out = $this->postJson('/first-start/places', ['places' => [
            ['label' => 'The van', 'mode' => 'move'],
            ['label' => 'Winter home', 'mode' => 'place', 'jurisdiction_id' => self::J_TOWN],
        ]])->assertOk()->json();
        $this->assertSame([false, true], array_column($out['places'], 'is_home'));
    }

    public function test_the_typed_place_search_reads_the_name_table_only(): void
    {
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->smallInteger('adm_level');
            $t->uuid('parent_id')->nullable();
            $t->softDeletes();
        });
        $rows = [
            [self::J_COUNTRY, 'Velmora', 1, null],
            [self::J_TOWN, 'Springfield', 4, self::J_COUNTRY],
            [self::J_HOOD, 'Springfield Heights', 6, self::J_TOWN],
            [(string) Str::uuid(), 'Spring_less', 4, self::J_COUNTRY],
        ];
        foreach ($rows as [$id, $name, $adm, $parent]) {
            DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'adm_level' => $adm, 'parent_id' => $parent]);
        }

        // The first visitor of a box with no account may search.
        $out = $this->postJson('/first-start/where/search', ['q' => 'springfield, Velmora'])->assertOk()->json();
        $this->assertSame('names', $out['source']);
        $this->assertSame(['Springfield', 'Springfield Heights'], array_column($out['places'], 'name'));
        $this->assertSame('Velmora', $out['places'][0]['within']);
        $this->assertSame('city', $out['places'][0]['level']);

        // A LIKE wildcard in the typed text is a letter, not a wildcard.
        $this->assertSame(['Spring_less'], array_column($this->postJson('/first-start/where/search', ['q' => 'spring_'])->json('places'), 'name'));

        // Once the box has an owner, a visitor who is not signed in is refused.
        $this->owner();
        $this->signOut();
        $this->postJson('/first-start/where/search', ['q' => 'spring'])->assertForbidden();
    }

    public function test_a_typed_address_finds_its_town(): void
    {
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->smallInteger('adm_level');
            $t->uuid('parent_id')->nullable();
            $t->softDeletes();
        });
        foreach (['Sometown', 'Sometown Cape', 'Cadale', 'Camford', 'Mainz'] as $name) {
            DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => $name, 'adm_level' => 4, 'parent_id' => null]);
        }
        $names = fn (string $q) => array_column($this->postJson('/first-start/where/search', ['q' => $q])->assertOk()->json('places'), 'name');

        $this->assertSame('Sometown', $names('123 Main St, Sometown, CA')[0], 'street, town and state');
        $this->assertSame('Sometown', $names('123 Main St, Sometown CA 90210')[0], 'the state and the postcode in the part of the town');
        $this->assertSame('Sometown', $names('123 Main St, 90210 Sometown')[0], 'the postcode before the town');
        $this->assertSame('Sometown', $names('Sometown, CA 90210')[0], 'town, state and postcode');
        $this->assertSame(['Sometown', 'Sometown Cape'], $names('123 Main St, Somet'), 'a later part of 4 letters or more may be a start');

        // A short later part is a whole name or nothing: "CA" does not give every name that starts with it.
        $this->assertSame([], $names('123 Main St, CA'));
        $this->assertSame([], $names('123 Main St, CA 90210'));
        // Not more than four parts are read.
        $this->assertSame([], $names('1 a, 2 b, 3 c, 4 d, Sometown'));
    }

    public function test_a_search_before_the_places_are_loaded_says_the_map_is_not_ready(): void
    {
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->smallInteger('adm_level');
            $t->uuid('parent_id')->nullable();
            $t->softDeletes();
        });
        $this->postJson('/first-start/where/search', ['q' => 'Cambridge'])
            ->assertStatus(503)->assertJsonPath('message', 'The map is not ready on this node yet.');

        // With places loaded, an unknown name is an ordinary "no match".
        DB::table('jurisdictions')->insert(['id' => self::J_COUNTRY, 'name' => 'Velmora', 'adm_level' => 1, 'parent_id' => null]);
        $this->assertSame([], $this->postJson('/first-start/where/search', ['q' => 'Cambridge'])->assertOk()->json('places'));
    }

    public function test_a_search_while_the_map_loads_ends_and_says_why(): void
    {
        $source = (string) file_get_contents(app_path('Http/Controllers/Setup/WhoWhereController.php'));

        $this->assertSame(2, substr_count($source, '$this->whileMapLoads('), 'search and locate are both bounded');
        $this->assertStringContainsString("SET LOCAL statement_timeout = '10s'", $source);
        $this->assertStringContainsString("503, __('The map is not ready on this node yet.')", $source);
    }
}
