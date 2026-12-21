<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Law;
use App\Models\Legislature;
use App\Services\AuditService;
use App\Services\ElectionLifecycleService;
use App\Services\Legislature\NextDistrictMap;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0717: the next district map is picked by the census rule and takes effect at
 * the next term; a recorded legislative act can name a different map.
 *
 * Runs on a named sqlite fixture connection. AuditService is mocked (the audit chain uses a
 * Postgres-only lock). The pick, the term boundary and the race plan are the real code.
 */
class NextDistrictMapTest extends TestCase
{
    private const PLACE = '71700000-0000-4000-8000-000000000001';
    private const LEG = '71700000-0000-4000-8000-000000000010';
    private const MAP_NOW = '71700000-0000-4000-8000-0000000000a1';
    private const MAP_CENSUS = '71700000-0000-4000-8000-0000000000a2';
    private const MAP_ACT = '71700000-0000-4000-8000-0000000000a3';

    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config(['database.connections.ndm_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::setDefaultConnection('ndm_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());

        $this->makeTables();
        (require base_path('database/migrations/2027_01_28_110000_create_legislature_next_maps.php'))->up();

        $now = now()->subYear();
        DB::table('jurisdictions')->insert(['id' => self::PLACE, 'name' => 'Test place', 'population' => 2744000, 'population_year' => 2020, 'adm_level' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => self::PLACE, 'legislature_min_seats' => 5, 'legislature_max_seats' => 9]);
        DB::table('legislatures')->insert([
            'id' => self::LEG, 'jurisdiction_id' => self::PLACE, 'status' => 'active', 'type_a_seats' => 14, 'type_b_seats' => 0, 'total_seats' => 14,
            'term_number' => 1, 'term_ends_on' => now()->addYear()->toDateString(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->map(self::MAP_NOW, 'Map of 2020', 'active', $now, [7, 7]);

        $this->mock(AuditService::class, fn ($m) => $m->shouldReceive('append')->andReturn(new AuditEntry));
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    public function test_a_loaded_census_year_marks_the_derived_draft_and_the_term_boundary_applies_it(): void
    {
        $next = app(NextDistrictMap::class);

        // The census year 2030 is loaded. No draft is derived yet: nothing is picked.
        DB::table('jurisdictions')->where('id', self::PLACE)->update(['population_year' => 2030]);
        self::assertNull($next->censusLoaded(self::LEG, 2030));
        self::assertSame('waiting', DB::table('legislature_next_maps')->where('legislature_id', self::LEG)->value('status'));

        // The districting tools derive a draft. It is the next map. Nobody changed a status by hand.
        $this->map(self::MAP_CENSUS, 'Map of 2030', 'draft', now(), [5, 5, 4]);
        $pick = $next->pick(self::LEG);
        self::assertSame(self::MAP_CENSUS, (string) $pick->map_id);
        self::assertSame('census_rule', $pick->source);
        self::assertSame(2030, (int) $pick->census_year);
        self::assertSame('marked', $pick->status);
        self::assertSame('draft', $this->mapStatus(self::MAP_CENSUS));

        // The current map stays active until the term ends: an election made now uses it.
        self::assertSame('active', $this->mapStatus(self::MAP_NOW));
        self::assertSame(self::MAP_NOW, $this->planMap());

        // The term ends (the general election is certified). The next map becomes the active map.
        $legislature = Legislature::query()->findOrFail(self::LEG);
        self::assertSame(self::MAP_CENSUS, $next->applyAtTermBoundary($legislature));
        self::assertSame('active', $this->mapStatus(self::MAP_CENSUS));
        self::assertSame('archived', $this->mapStatus(self::MAP_NOW));
        self::assertSame('applied', DB::table('legislature_next_maps')->where('map_id', self::MAP_CENSUS)->value('status'));
        self::assertSame(1, DB::table('legislature_district_maps')->where('legislature_id', self::LEG)->where('status', 'active')->count());

        // The first election of the next term draws its races from the new map.
        $plan = app(ElectionLifecycleService::class)->racePlan($legislature->refresh());
        self::assertSame(self::MAP_CENSUS, $plan['district_map_id']);
        self::assertSame('districts', $plan['kinds']['type_a']['mode']);
        self::assertSame([4, 5, 5], $plan['kinds']['type_a']['districts']->pluck('seats')->map(fn ($s) => (int) $s)->sort()->values()->all());

        // A second boundary with no new pick changes nothing.
        self::assertNull($next->applyAtTermBoundary($legislature));
        self::assertSame('active', $this->mapStatus(self::MAP_CENSUS));
    }

    public function test_the_certification_applies_the_next_map_before_the_successor_election_is_made(): void
    {
        // The general branch of the certification: the term advances, the next map is applied,
        // and only then the successor election (with its races) is opened.
        $source = (string) file_get_contents(app_path('Services/CertificationService.php'));
        $advance = strpos($source, '$this->advanceLegislatureTerm($legislature, $window);');
        $apply = strpos($source, 'NextDistrictMap::class)->applyAtTermBoundary($legislature);');
        $successor = strpos($source, '$this->lifecycle->openSuccessor($election)');
        self::assertNotFalse($advance);
        self::assertNotFalse($apply);
        self::assertNotFalse($successor);
        self::assertTrue($advance < $apply && $apply < $successor);
        self::assertSame(1, substr_count($source, 'applyAtTermBoundary'));

        // No path other than the manual activation and the term boundary makes a map active.
        self::assertSame(0, substr_count((string) file_get_contents(app_path('Console/Commands/DistrictsCensusYearCommand.php')), 'STATUS_ACTIVE'));
    }

    public function test_a_recorded_legislative_act_names_a_different_map_and_that_map_is_used(): void
    {
        $next = app(NextDistrictMap::class);

        $this->map(self::MAP_CENSUS, 'Map of 2030', 'draft', now(), [5, 5, 4]);
        $this->map(self::MAP_ACT, 'Map of the chamber', 'draft', now(), [7, 7]);
        self::assertSame(self::MAP_CENSUS, (string) $next->censusLoaded(self::LEG, 2030, self::MAP_CENSUS)->map_id);

        // An act of another legislature names the map: it is not an act of this chamber.
        $foreign = $this->law((string) Str::uuid());
        self::assertNull($next->onLawEnacted($foreign, 'The next district map is '.self::MAP_ACT.'.'));
        self::assertSame(self::MAP_CENSUS, (string) $next->pick(self::LEG)->map_id);

        // An act that names no map changes nothing.
        $plain = $this->law(self::LEG);
        self::assertNull($next->onLawEnacted($plain, 'An act about the roads of the place.'));

        // The act of this legislature names the other draft by its id.
        $law = $this->law(self::LEG);
        $pick = $next->onLawEnacted($law, 'The next district map of this legislature is the map '.self::MAP_ACT.'.');
        self::assertSame(self::MAP_ACT, (string) $pick->map_id);
        self::assertSame('legislative_act', $pick->source);
        self::assertSame((string) $law->id, (string) $pick->law_id);

        // Until the term ends the current map stays active.
        self::assertSame(self::MAP_NOW, $this->planMap());

        // At the term boundary the map of the act is used, not the map of the census rule.
        $legislature = Legislature::query()->findOrFail(self::LEG);
        self::assertSame(self::MAP_ACT, $next->applyAtTermBoundary($legislature));
        self::assertSame('active', $this->mapStatus(self::MAP_ACT));
        self::assertSame('draft', $this->mapStatus(self::MAP_CENSUS));
        self::assertSame('archived', $this->mapStatus(self::MAP_NOW));
        self::assertSame(self::MAP_ACT, $this->planMap());
        self::assertSame('replaced', DB::table('legislature_next_maps')->where('map_id', self::MAP_CENSUS)->value('status'));

        // The enactment of a bill calls the same step.
        self::assertStringContainsString('NextDistrictMap::class)->onLawEnacted($law', (string) file_get_contents(app_path('Services/EnactmentService.php')));
    }

    public function test_a_legislature_with_no_active_map_and_an_earlier_census_year_pick_nothing(): void
    {
        $next = app(NextDistrictMap::class);

        // No active map: the first map of a legislature is not a next map.
        $other = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $other, 'jurisdiction_id' => self::PLACE, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        self::assertNull($next->censusLoaded($other, 2030));
        self::assertSame(0, DB::table('legislature_next_maps')->where('legislature_id', $other)->count());

        // A draft made before the census load is not the derived draft.
        $this->map(self::MAP_ACT, 'Older draft', 'draft', now()->subMonth(), [7, 7]);
        self::assertNull($next->censusLoaded(self::LEG, 2030));

        // An earlier census year does not replace the later one.
        $next->censusLoaded(self::LEG, 2025);
        self::assertSame([2030], DB::table('legislature_next_maps')->where('legislature_id', self::LEG)->whereIn('status', ['waiting', 'marked'])->pluck('census_year')->map(fn ($y) => (int) $y)->all());

        // A map with no district is not applied.
        $empty = (string) Str::uuid();
        $this->map($empty, 'Empty draft', 'draft', now()->addMinute(), []);
        self::assertSame($empty, (string) $next->pick(self::LEG)->map_id);
        self::assertNull($next->applyAtTermBoundary(Legislature::query()->findOrFail(self::LEG)));
        self::assertSame('active', $this->mapStatus(self::MAP_NOW));

        // A map the race plan refuses (a district above the district ceiling) is not applied.
        DB::table('legislature_district_maps')->where('id', $empty)->delete();
        $over = (string) Str::uuid();
        $this->map($over, 'Draft with a district of 14', 'draft', now()->addMinutes(2), [14]);
        self::assertSame($over, (string) $next->pick(self::LEG)->map_id);
        self::assertNull($next->applyAtTermBoundary(Legislature::query()->findOrFail(self::LEG)));
        self::assertSame('draft', $this->mapStatus($over));
        self::assertSame('active', $this->mapStatus(self::MAP_NOW));
        self::assertSame(self::MAP_NOW, $this->planMap());
    }

    // ── fixture ──────────────────────────────────────────────────────────────

    private function planMap(): ?string
    {
        return app(ElectionLifecycleService::class)->racePlan(Legislature::query()->findOrFail(self::LEG))['district_map_id'];
    }

    private function mapStatus(string $mapId): string
    {
        return (string) DB::table('legislature_district_maps')->where('id', $mapId)->value('status');
    }

    private function law(string $legislatureId): Law
    {
        $law = new Law;
        $law->forceFill(['id' => (string) Str::uuid(), 'jurisdiction_id' => self::PLACE, 'legislature_id' => $legislatureId, 'act_number' => 'ACT-'.Str::random(4), 'title' => 'Act'])->save();

        return $law;
    }

    /** @param list<int> $seats */
    private function map(string $id, string $name, string $status, \DateTimeInterface $at, array $seats): void
    {
        DB::table('legislature_district_maps')->insert([
            'id' => $id, 'legislature_id' => self::LEG, 'name' => $name, 'status' => $status,
            'effective_start' => $status === 'active' ? $at->format('Y-m-d') : null, 'created_at' => $at, 'updated_at' => $at,
        ]);
        foreach ($seats as $i => $n) {
            DB::table('legislature_districts')->insert([
                'id' => (string) Str::uuid(), 'legislature_id' => self::LEG, 'map_id' => $id, 'jurisdiction_id' => self::PLACE,
                'district_number' => $i + 1, 'seats' => $n, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    private function makeTables(): void
    {
        foreach (['jurisdictions', 'legislatures', 'constitutional_settings', 'laws', 'legislature_district_maps', 'legislature_districts', 'legislature_next_maps'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->integer('population')->default(0);
            $t->integer('population_year')->nullable();
            $t->integer('adm_level')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislatures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->integer('type_a_seats')->default(0);
            $t->integer('type_b_seats')->default(0);
            $t->integer('total_seats')->default(0);
            $t->integer('term_number')->nullable();
            $t->date('term_starts_on')->nullable();
            $t->date('term_ends_on')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('constitutional_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->unique();
            $t->integer('legislature_min_seats')->nullable();
            $t->integer('legislature_max_seats')->nullable();
        });
        Schema::create('laws', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('legislature_id')->nullable();
            $t->string('act_number')->nullable();
            $t->string('title')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_district_maps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('name');
            $t->string('status')->default('draft');
            $t->date('effective_start')->nullable();
            $t->date('effective_end')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_districts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('map_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->integer('district_number')->default(1);
            $t->integer('seats')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
    }
}
