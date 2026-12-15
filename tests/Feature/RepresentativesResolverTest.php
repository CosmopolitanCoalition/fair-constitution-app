<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RepresentativesResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\RepresentationTables;
use Tests\TestCase;

/**
 * PIN (2027-01-09, the My profile 503): the resolver returns the person's OWN
 * representatives, the members of the district, race or panel their place
 * belongs to, never a whole chamber. A chamber whose unit is not resolved comes
 * back as a count and a link. Names are read for the matched members only, at
 * most RepresentativesResolver::NAME_CHUNK ids per users read.
 *
 * Runs on the sqlite fixture connection only. It drops and rebuilds its tables.
 */
class RepresentativesResolverTest extends TestCase
{
    use RepresentationTables;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::connection()->getDriverName());

        foreach (['users', 'jurisdictions', 'residency_confirmations', 'legislatures', 'legislature_members'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->uuid('parent_id')->nullable();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestamp('confirmed_at')->nullable();
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->uuid('user_id');
            $t->string('seat_type', 1)->default('a');
            $t->integer('seat_no')->nullable();
            $t->string('status')->default('seated');
            $t->boolean('is_speaker')->default(false);
            $t->date('term_ends_on')->nullable();
            $t->uuid('district_id')->nullable();
            $t->uuid('elected_in_race_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $this->makeRepresentationTables();
    }

    public function test_only_the_members_of_the_persons_own_units_are_returned(): void
    {
        $earth = $this->place('Earth', 0);
        $land = $this->place('Homeland', 1, $earth);
        $elsewhere = $this->place('Farland', 1, $earth);
        $town = $this->place('Rivertown', 2, $land);
        $ann = $this->person('Ann');
        $this->lives($ann, $earth, $land, $town);

        // The planet chamber: two districts, per-child Type B races and two clumps.
        $planet = $this->row('legislatures', ['jurisdiction_id' => $earth, 'status' => 'active']);
        $mine = $this->district($planet, $land);
        $theirs = $this->district($planet, $elsewhere);
        $expected = $this->members($planet, 5, ['district_id' => $mine]);
        $this->members($planet, 6, ['district_id' => $theirs]);
        $childRace = $this->row('election_races', ['jurisdiction_id' => $land, 'seat_kind' => 'type_b']);
        $otherChildRace = $this->row('election_races', ['jurisdiction_id' => $elsewhere, 'seat_kind' => 'type_b']);
        $expected = array_merge($expected, $this->members($planet, 2, ['seat_type' => 'b', 'elected_in_race_id' => $childRace]));
        $this->members($planet, 2, ['seat_type' => 'b', 'elected_in_race_id' => $otherChildRace]);
        $myPanel = (string) Str::uuid();
        $otherPanel = (string) Str::uuid();
        DB::table('legislature_type_b_panel_jurisdictions')->insert(['id' => (string) Str::uuid(), 'panel_id' => $myPanel, 'jurisdiction_id' => $land]);
        DB::table('legislature_type_b_panel_jurisdictions')->insert(['id' => (string) Str::uuid(), 'panel_id' => $otherPanel, 'jurisdiction_id' => $elsewhere]);
        $clump = $this->row('election_races', ['jurisdiction_id' => $earth, 'type_b_panel_id' => $myPanel, 'seat_kind' => 'type_b']);
        $otherClump = $this->row('election_races', ['jurisdiction_id' => $earth, 'type_b_panel_id' => $otherPanel, 'seat_kind' => 'type_b']);
        $expected = array_merge($expected, $this->members($planet, 1, ['seat_type' => 'b', 'elected_in_race_id' => $clump]));
        $this->members($planet, 1, ['seat_type' => 'b', 'elected_in_race_id' => $otherClump]);
        // A former member of Ann's own district is not a representative.
        $this->members($planet, 1, ['district_id' => $mine, 'status' => 'vacated']);

        // The national chamber: its district is drawn on subdivisions, so Ann's unit does not resolve.
        $national = $this->row('legislatures', ['jurisdiction_id' => $land, 'status' => 'active']);
        $split = $this->row('legislature_districts', ['legislature_id' => $national, 'district_number' => 1, 'seats' => 6]);
        DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $split, 'subdivision_id' => (string) Str::uuid()]);
        $this->members($national, 6, ['district_id' => $split]);

        // The town council: three members, no district and no race: one at-large unit.
        $council = $this->row('legislatures', ['jurisdiction_id' => $town, 'status' => 'active']);
        $expected = array_merge($expected, $this->members($council, 3, []));

        // A legislature of a place Ann does not live in.
        $far = $this->row('legislatures', ['jurisdiction_id' => $elsewhere, 'status' => 'active']);
        $this->members($far, 3, []);

        $queries = $this->usersReads(function () use ($ann, &$result) {
            $result = app(RepresentativesResolver::class)->resolve($ann);
        });

        $got = array_column($result['members'], 'member_id');
        sort($got);
        sort($expected);
        $this->assertSame($expected, $got);

        // Most-local first: the council, then the planet.
        $this->assertSame(2, $result['members'][0]['jurisdiction']['adm_level']);
        $this->assertSame(0, end($result['members'])['jurisdiction']['adm_level']);
        $this->assertNotNull($result['members'][0]['name']);

        $this->assertSame([[
            'legislature_id' => $national,
            'members' => 6,
            'href' => '/legislatures/'.$national.'/chamber',
            'jurisdiction' => ['name' => 'Homeland', 'slug' => 'homeland', 'adm_level' => 1],
        ]], $result['chambers']);

        // forUser is the members half.
        $this->assertSame($result['members'], app(RepresentativesResolver::class)->forUser($ann));

        // One users read, for the 11 matched members only.
        $this->assertCount(1, $queries);
        $this->assertCount(count($expected), $queries[0]);
    }

    public function test_a_large_district_reads_names_in_bounded_chunks(): void
    {
        $town = $this->place('Bigtown', 2);
        $bo = $this->person('Bo');
        $this->lives($bo, $town);
        $council = $this->row('legislatures', ['jurisdiction_id' => $town, 'status' => 'active']);
        $district = $this->district($council, $town);
        $count = RepresentativesResolver::NAME_CHUNK + 20;
        $ids = $this->members($council, $count, ['district_id' => $district]);

        $queries = $this->usersReads(function () use ($bo, &$rows) {
            $rows = app(RepresentativesResolver::class)->forUser($bo);
        });

        $this->assertCount($count, $rows);
        $this->assertCount(count($ids), array_unique(array_column($rows, 'member_id')));
        $this->assertGreaterThanOrEqual(2, count($queries));
        foreach ($queries as $bindings) {
            $this->assertLessThanOrEqual(RepresentativesResolver::NAME_CHUNK, count($bindings));
        }
    }

    public function test_a_large_chamber_with_no_units_is_a_count_not_a_roster(): void
    {
        $earth = $this->place('Earth', 0);
        $cy = $this->person('Cy');
        $this->lives($cy, $earth);
        $planet = $this->row('legislatures', ['jurisdiction_id' => $earth, 'status' => 'active']);
        $this->members($planet, RepresentativesResolver::DISTRICT_MAX + 1, []);

        $queries = $this->usersReads(function () use ($cy, &$result) {
            $result = app(RepresentativesResolver::class)->resolve($cy);
        });

        $this->assertSame([], $result['members']);
        $this->assertSame(RepresentativesResolver::DISTRICT_MAX + 1, $result['chambers'][0]['members']);
        $this->assertSame([], $queries, 'no names are read for an unresolved chamber');
    }

    // ── fixture helpers ──────────────────────────────────────────────────────

    /**
     * The bindings of every users read the callback makes.
     *
     * @return list<array<int, mixed>>
     */
    private function usersReads(callable $body): array
    {
        $reads = [];
        DB::listen(function ($query) use (&$reads) {
            if (preg_match('/from\s+"?users"?(\s|$)/i', $query->sql) === 1) {
                $reads[] = $query->bindings;
            }
        });
        $body();

        return $reads;
    }

    private function place(string $name, int $level, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'adm_level' => $level, 'parent_id' => $parent]);

        return $id;
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $id.'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function lives(User $u, string ...$places): void
    {
        foreach ($places as $place) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $place, 'is_active' => true, 'confirmed_at' => now()]);
        }
    }

    private function district(string $legislature, string $place): string
    {
        $id = $this->row('legislature_districts', ['legislature_id' => $legislature, 'district_number' => 1, 'seats' => 5]);
        DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $id, 'jurisdiction_id' => $place]);

        return $id;
    }

    /**
     * $count members of one legislature, each a new person. Returns the member ids.
     *
     * @return list<string>
     */
    private function members(string $legislature, int $count, array $values): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $user = $this->person('Member '.Str::random(6));
            $ids[] = $this->row('legislature_members', $values + [
                'legislature_id' => $legislature, 'user_id' => $user->id, 'seat_type' => 'a', 'seat_no' => $i, 'status' => 'seated',
            ]);
        }

        return $ids;
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now(), 'updated_at' => now()] + $values);

        return $id;
    }
}
