<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Jurisdiction;
use App\Models\User;
use App\Services\Activation\FoundingNotices;
use App\Services\ActivationService;
use App\Services\AuditService;
use App\Support\CivicPopulation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1094 (ruling chamber-size-few-residents, 2026-12-20).
 *
 * The place page shows the map population and the people on the mesh. A place with no active
 * government shows its maps marked as a simulation. A forming government gets a notice with
 * the suggested founding map when its people reach a number that needs more seats, districts
 * or a panel. The place accepts the map, or makes its own through its election board. No seat,
 * district or map row is written.
 *
 * Runs on a named sqlite fixture connection. AuditService is mocked (the audit chain uses a
 * Postgres-only lock).
 */
class FoundingNoticeTest extends TestCase
{
    private const PLACE = '10940000-0000-4000-8000-000000000001';
    private const CHILD_A = '10940000-0000-4000-8000-000000000002';
    private const CHILD_B = '10940000-0000-4000-8000-000000000003';
    private const LEG = '10940000-0000-4000-8000-000000000010';
    private const MAP = '10940000-0000-4000-8000-0000000000a1';
    private const BOARD = '10940000-0000-4000-8000-0000000000b1';

    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config(['database.connections.fnt_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::setDefaultConnection('fnt_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());

        $this->makeTables();
        (require base_path('database/migrations/2027_01_28_120000_create_place_founding_notices.php'))->up();

        $now = now();
        // The map data says 50,000 people. The seat law gives the map a chamber of 37.
        DB::table('jurisdictions')->insert([
            ['id' => self::PLACE, 'parent_id' => null, 'name' => 'Test town', 'slug' => 'test-town', 'population' => 50000, 'adm_level' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['id' => self::CHILD_A, 'parent_id' => self::PLACE, 'name' => 'North', 'slug' => 'north', 'population' => 30000, 'adm_level' => 3, 'created_at' => $now, 'updated_at' => $now],
            ['id' => self::CHILD_B, 'parent_id' => self::PLACE, 'name' => 'South', 'slug' => 'south', 'population' => 20000, 'adm_level' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => self::PLACE, 'legislature_min_seats' => 5, 'legislature_max_seats' => 9]);
        DB::table('legislatures')->insert(['id' => self::LEG, 'jurisdiction_id' => self::PLACE, 'status' => 'forming', 'type_a_seats' => 37, 'type_b_seats' => 0, 'total_seats' => 37, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('jurisdiction_activations')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => self::PLACE, 'state' => 'bootstrapping', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('legislature_district_maps')->insert(['id' => self::MAP, 'legislature_id' => self::LEG, 'name' => 'Founding map', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        foreach ([9, 9, 9, 5, 5] as $i => $seats) {
            DB::table('legislature_districts')->insert(['id' => (string) Str::uuid(), 'map_id' => self::MAP, 'legislature_id' => self::LEG, 'district_number' => $i + 1, 'seats' => $seats, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('election_boards')->insert(['id' => self::BOARD, 'jurisdiction_id' => self::PLACE, 'legislature_id' => self::LEG, 'is_bootstrap' => false, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);

        $this->mock(AuditService::class, fn ($m) => $m->shouldReceive('append')->andReturn(new AuditEntry));
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    public function test_the_thresholds_come_from_the_seat_law_and_are_not_a_second_rule(): void
    {
        // The seat law: 166 people give 5 seats (the smallest chamber), 167 give 6.
        $this->assertSame(5, ActivationService::cubeRootSeats(166));
        $this->assertSame(6, ActivationService::cubeRootSeats(167));
        $this->assertSame([], FoundingNotices::needs(166, 0, 5, 9));
        $this->assertSame(['seats'], FoundingNotices::needs(167, 0, 5, 9));
        // 857 people give 9 seats (one district). 858 give 10: districts are needed.
        $this->assertSame(['seats'], FoundingNotices::needs(857, 1, 5, 9));
        $this->assertSame(['seats', 'districts'], FoundingNotices::needs(858, 1, 5, 9));
        // A panel is for people in two or more of the places inside. The number of people is not read.
        $this->assertSame(['panel'], FoundingNotices::needs(2, 2, 5, 9));
        $this->assertSame([], FoundingNotices::needs(100, 1, 5, 9));
    }

    public function test_the_notice_with_the_suggested_founding_map_is_filed_at_the_first_threshold(): void
    {
        $notices = app(FoundingNotices::class);
        $before = $this->mapState();

        $this->residents(self::PLACE, 166);
        $this->assertSame([], $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE)));
        $this->assertSame(0, DB::table('place_founding_notices')->count());

        $this->residents(self::PLACE, 1); // the person number 167
        $this->assertSame(['seats'], $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE)));

        $row = DB::table('place_founding_notices')->first();
        $this->assertSame('seats', $row->need);
        $this->assertSame('open', $row->status);
        $this->assertSame(167, (int) $row->people_at_notice);
        $this->assertSame(6, (int) $row->seats_for_people);
        $this->assertSame(self::MAP, $row->suggested_map_id);
        $this->assertSame(self::LEG, $row->legislature_id);

        // A second look files nothing more.
        $this->assertSame([], $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE)));
        $this->assertSame(1, DB::table('place_founding_notices')->count());

        // The seat law, the chamber and the map are as they were.
        $this->assertSame($before, $this->mapState());
    }

    public function test_the_place_page_shows_both_numbers_and_the_notice(): void
    {
        $this->residents(self::PLACE, 167);
        $member = $this->person('Board member');
        DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => self::BOARD, 'user_id' => $member->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);

        $notices = app(FoundingNotices::class);
        $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE));
        $place = Jurisdiction::query()->findOrFail(self::PLACE);

        $page = $notices->forPlacePage($place, $member, true);
        $this->assertSame(50000, $page['map_population']);
        $this->assertSame(167, $page['mesh_people']);
        $this->assertSame('people in the map data', $page['map_label']);
        $this->assertSame('people on the mesh here', $page['mesh_label']);

        $this->assertCount(1, $page['notices']);
        $notice = $page['notices'][0];
        $this->assertSame('This place needs more seats', $notice['title']);
        $this->assertStringContainsString('With 167 people on the mesh here, the seat rule gives 6 representatives.', $notice['text']);
        $this->assertSame('/legislatures/'.self::LEG.'/districts', $notice['map_href']);
        $this->assertTrue($notice['can_accept']);
        $this->assertTrue($notice['can_own']);

        // A reader with no seat sees the notice and no answer button.
        $reader = $notices->forPlacePage($place, $this->person('Reader'), true);
        $this->assertFalse($reader['notices'][0]['can_accept']);
        $this->assertFalse($reader['notices'][0]['can_own']);
        $this->assertFalse($notices->forPlacePage($place, null, true)['notices'][0]['can_accept']);

        // The page of the place sends these values and draws them.
        $controller = (string) file_get_contents(app_path('Http/Controllers/JurisdictionController.php'));
        $this->assertStringContainsString("\$props['place_people'] = rescue(", $controller);
        $home = (string) file_get_contents(resource_path('js/Pages/Jurisdictions/Home.vue'));
        $this->assertStringContainsString('<PlacePeopleCard v-if="place_people" :people="place_people" />', $home);
    }

    public function test_an_inactive_place_shows_its_maps_marked_as_a_simulation(): void
    {
        $notices = app(FoundingNotices::class);
        $place = Jurisdiction::query()->findOrFail(self::PLACE);

        // A forming government is not in office: the maps are a simulation.
        $page = $notices->forPlacePage($place, null, true);
        $this->assertSame('Simulation', $page['simulation']['mark']);
        $this->assertStringContainsString('show as a simulation until a government is in office', $page['simulation']['text']);
        $this->assertSame('/legislatures/'.self::LEG.'/districts', $page['simulation']['map_href']);

        // A place with no government at all: the same mark, and no notice is filed for it.
        $child = Jurisdiction::query()->findOrFail(self::CHILD_A);
        $this->residents(self::CHILD_A, 200);
        $this->assertSame([], $notices->evaluate(self::CHILD_A));
        $childPage = $notices->forPlacePage($child, null, false);
        $this->assertSame('Simulation', $childPage['simulation']['mark']);
        $this->assertNull($childPage['simulation']['map_href']);
        $this->assertSame(200, $childPage['mesh_people']);
        $this->assertSame([], $childPage['notices']);

        // A government in office: no simulation mark, and no founding notice.
        DB::table('legislatures')->where('id', self::LEG)->update(['status' => 'active']);
        $this->residents(self::PLACE, 900);
        $this->assertNull($notices->forPlacePage($place, null, true)['simulation']);
        $this->assertSame([], $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE)));
    }

    public function test_a_member_of_the_election_board_accepts_the_suggested_founding_map(): void
    {
        $this->residents(self::PLACE, 167);
        app(FoundingNotices::class)->evaluate(self::PLACE, CivicPopulation::of(self::PLACE));
        $noticeId = (string) DB::table('place_founding_notices')->value('id');
        $before = $this->mapState();
        $url = '/api/jurisdictions/'.self::PLACE.'/founding-notices/'.$noticeId.'/accept';

        // A person with no seat is refused. A visitor is not let in.
        $this->postJson($url)->assertUnauthorized();
        $this->actingAs($this->person('Reader'))->postJson($url)->assertForbidden();
        $this->assertSame('open', DB::table('place_founding_notices')->value('status'));

        // The notice of this place is not reached through the address of another place.
        $member = $this->person('Board member');
        DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => self::BOARD, 'user_id' => $member->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($member)->postJson('/api/jurisdictions/'.self::CHILD_A.'/founding-notices/'.$noticeId.'/accept')->assertNotFound();

        $this->actingAs($member)->postJson($url)->assertOk()->assertJsonPath('status', 'accepted');
        $row = DB::table('place_founding_notices')->first();
        $this->assertSame('accepted', $row->status);
        $this->assertSame((string) $member->id, $row->decided_by);
        $this->assertNotNull($row->decided_at);

        // The answer is given once.
        $this->actingAs($member)->postJson($url)->assertStatus(409);

        // The page says the answer. The map and the chamber are as they were.
        $page = app(FoundingNotices::class)->forPlacePage(Jurisdiction::query()->findOrFail(self::PLACE), $member, true);
        $this->assertSame('The place accepted the suggested founding map.', $page['notices'][0]['answer']);
        $this->assertFalse($page['notices'][0]['can_accept']);
        $this->assertSame($before, $this->mapState());
    }

    public function test_the_place_makes_its_own_map_through_its_election_board_and_the_other_needs_arrive(): void
    {
        $notices = app(FoundingNotices::class);

        // People in two places inside: the panel notice comes first.
        $this->residents(self::CHILD_A, 1);
        $this->residents(self::CHILD_B, 1);
        $this->residents(self::PLACE, 2);
        $this->assertSame(['panel'], $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE)));

        // 858 people: more seats and districts, each filed once.
        $this->residents(self::PLACE, 856);
        $this->assertSame(['seats', 'districts'], $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE)));
        $this->assertSame(3, DB::table('place_founding_notices')->count());
        $this->assertSame(10, (int) DB::table('place_founding_notices')->where('need', 'districts')->value('seats_for_people'));

        // A legislator of the place says the place makes its own map.
        $legislator = $this->person('Legislator');
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => self::LEG, 'user_id' => $legislator->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        $districts = (string) DB::table('place_founding_notices')->where('need', 'districts')->value('id');
        $this->actingAs($legislator)->postJson('/api/jurisdictions/'.self::PLACE.'/founding-notices/'.$districts.'/own-map')
            ->assertOk()->assertJsonPath('status', 'own_map')->assertJsonPath('href', '/legislatures/'.self::LEG.'/districts');
        $this->assertSame('own_map', DB::table('place_founding_notices')->where('id', $districts)->value('status'));

        // With no founding map drawn, the notice is filed with no map and only the own-map answer is open.
        DB::table('place_founding_notices')->delete();
        DB::table('legislature_districts')->delete();
        $this->assertSame(['panel', 'seats', 'districts'], $notices->evaluate(self::PLACE, CivicPopulation::of(self::PLACE)));
        $this->assertNull(DB::table('place_founding_notices')->where('need', 'seats')->value('suggested_map_id'));
        $page = $notices->forPlacePage(Jurisdiction::query()->findOrFail(self::PLACE), $legislator, false);
        $this->assertFalse($page['notices'][0]['can_accept']);
        $this->assertTrue($page['notices'][0]['can_own']);
        $seats = (string) DB::table('place_founding_notices')->where('need', 'seats')->value('id');
        $this->actingAs($legislator)->postJson('/api/jurisdictions/'.self::PLACE.'/founding-notices/'.$seats.'/accept')->assertStatus(422);
    }

    public function test_the_operator_answers_only_while_the_board_of_the_place_is_the_first_temporary_board(): void
    {
        $notices = app(FoundingNotices::class);
        $operator = $this->person('Operator', true);

        $this->assertFalse($notices->mayDecide($operator, self::PLACE));
        DB::table('election_boards')->where('id', self::BOARD)->update(['is_bootstrap' => true]);
        $this->assertTrue($notices->mayDecide($operator, self::PLACE));
        $this->assertFalse($notices->mayDecide($this->person('Reader'), self::PLACE));
        $this->assertFalse($notices->mayDecide($operator, self::CHILD_A));
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** The seat and map rows of the place, to prove that this row writes none of them. */
    private function mapState(): array
    {
        return [
            (array) DB::table('legislatures')->where('id', self::LEG)->first(['type_a_seats', 'type_b_seats', 'total_seats', 'status']),
            DB::table('legislature_district_maps')->orderBy('id')->get(['id', 'status'])->map(fn ($m) => (array) $m)->all(),
            DB::table('legislature_districts')->orderBy('district_number')->pluck('seats')->all(),
            (int) DB::table('jurisdictions')->where('id', self::PLACE)->value('population'),
        ];
    }

    private function residents(string $placeId, int $count): void
    {
        // Each resident is a real person of the node (a real community counts real people only).
        $people = [];
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $userId = (string) Str::uuid();
            $people[] = ['id' => $userId, 'name' => 'Resident', 'email' => 'resident-'.$userId.'@example.org'];
            $rows[] = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'jurisdiction_id' => $placeId, 'is_active' => true];
        }
        foreach (array_chunk($people, 200) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('residency_confirmations')->insert($chunk);
        }
    }

    private function person(string $name, bool $operator = false): User
    {
        $user = new User();
        $user->forceFill(['id' => (string) Str::uuid(), 'name' => $name, 'email' => Str::slug($name).'-'.Str::random(6).'@example.org', 'password' => bcrypt(Str::random(24)), 'is_operator' => $operator]);
        $user->save();

        return $user;
    }

    private function makeTables(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->boolean('is_operator')->default(false);
            $t->string('remember_token')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('jurisdictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->unsignedBigInteger('population')->nullable();
            $t->unsignedInteger('population_year')->nullable();
            $t->integer('adm_level')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('constitutional_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->integer('legislature_min_seats')->nullable();
            $t->integer('legislature_max_seats')->nullable();
            $t->timestamps();
        });
        Schema::create('legislatures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status');
            $t->integer('type_a_seats')->default(0);
            $t->integer('type_b_seats')->default(0);
            $t->integer('total_seats')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id')->nullable();
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('jurisdiction_activations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('state');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_district_maps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('name')->nullable();
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_districts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('map_id');
            $t->uuid('legislature_id');
            $t->integer('district_number');
            $t->integer('seats');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('election_boards', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->boolean('is_bootstrap')->default(false);
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('election_board_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('election_board_id');
            $t->uuid('user_id')->nullable();
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('residency_confirmations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });
    }
}
