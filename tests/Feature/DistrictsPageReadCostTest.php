<?php

namespace Tests\Feature;

use App\Http\Controllers\LegislatureController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\Jurisdiction;
use App\Services\GeojsonDurableCache;
use App\Support\DistrictShapes;
use App\Support\DistrictsAtReader;
use App\Support\DistrictsPageContext;
use App\Support\DistrictsPageStore;
use App\Support\JurisdictionContext;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * PIN (lane districts-read, W-0670): the districts map page's read cost.
 *
 * 1. districts-at reads each fact once for the whole id set. Its rows equal the rows of the
 *    old statements (copied below as the reference) on a fixture tree, and its query count
 *    does not grow with the number of districts.
 * 2. Stored page data reads back identical, and every district change clears it.
 * 3. The page reads the place context with column lists and gets the same array.
 * 4. The shape route answers one bounded page at a time.
 *
 * Runs on the sqlite fixture connection only. It drops and rebuilds its tables.
 */
class DistrictsPageReadCostTest extends TestCase
{
    private string $leg;

    private string $mapA;

    private string $mapB;

    /** @var array<string,string> name => jurisdiction id */
    private array $j = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::connection()->getDriverName());

        foreach (['legislature_district_jurisdictions', 'district_subdivisions', 'legislature_districts',
            'legislature_district_maps', 'constitutional_settings', 'geojson_cache', 'jurisdictions',
            'district_page_store', 'district_page_generations', 'jurisdiction_shapes'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable()->index();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(1);
            $t->bigInteger('population')->default(0);
            $t->string('iso_code')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('legislature_districts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->uuid('map_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->smallInteger('seats');
            $t->smallInteger('bonus_seats')->default(0);
            $t->integer('district_number')->default(1);
            $t->bigInteger('actual_population')->nullable();
            $t->decimal('fractional_seats', 10, 4)->nullable();
            $t->boolean('floor_override')->default(false);
            $t->decimal('convex_hull_ratio', 6, 4)->nullable();
            $t->boolean('is_contiguous')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('legislature_district_jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('district_id')->index();
            $t->uuid('jurisdiction_id')->nullable()->index();
            $t->uuid('subdivision_id')->nullable();
        });
        Schema::create('legislature_district_maps', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestamps();
        });
        Schema::create('geojson_cache', function ($t) {
            $t->string('cache_key')->primary();
            $t->longText('payload');
            $t->uuid('legislature_id')->nullable();
            $t->string('scope_tag')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_05_170000_create_district_page_store_tables.php'))->up();
        // The index migration does nothing on sqlite; running it proves it is safe here.
        (require base_path('database/migrations/2027_01_05_170100_index_jurisdictions_for_district_pages.php'))->up();

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->leg  = (string) Str::uuid();
        $this->mapA = (string) Str::uuid();
        $this->mapB = (string) Str::uuid();
        foreach ([$this->mapA, $this->mapB] as $m) {
            DB::table('legislature_district_maps')->insert(['id' => $m, 'legislature_id' => $this->leg, 'name' => 'Map', 'created_at' => now(), 'updated_at' => now()]);
        }

        // The tree. S is the viewed scope. A and A2 are giant children. B is not a giant.
        $this->jur('root', null, 1000);
        $this->jur('S', 'root', 900, 'XS');
        $this->jur('A', 'S', 500, 'XS-AA');
        $this->jur('a1', 'A', 200);
        $this->jur('a2', 'A', 150);
        $this->jur('a1x', 'a1', 80);           // two levels below A
        $this->jur('a1y', 'a1', 70);
        $this->jur('a3gone', 'A', 10, null, true);
        $this->jur('under_gone', 'a3gone', 5);  // live, but its parent is deleted
        $this->jur('a1xx', 'a1x', 3);          // three levels below A: outside the rule
        $this->jur('A2', 'S', 300);
        $this->jur('b1', 'A2', 120);
        $this->jur('B', 'S', 100);
        $this->jur('c1', 'B', 60);
        $this->jur('Bgone', 'S', 1, null, true);
    }

    private function jur(string $name, ?string $parent, int $pop, ?string $iso = null, bool $deleted = false): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert([
            'id' => $id, 'parent_id' => $parent !== null ? $this->j[$parent] : null,
            'name' => 'Place '.$name, 'slug' => 'place-'.strtolower($name),
            'adm_level' => $parent === null ? 0 : 1 + (int) DB::table('jurisdictions')->where('id', $this->j[$parent])->value('adm_level'),
            'population' => $pop, 'iso_code' => $iso,
            'deleted_at' => $deleted ? now() : null,
        ]);

        return $this->j[$name] = $id;
    }

    /** @param list<string> $members */
    private function district(string $scope, int $seats, array $members, ?string $map = null, bool $deleted = false, ?string $leg = null, int $number = 1): string
    {
        $id = (string) Str::uuid();
        DB::table('legislature_districts')->insert([
            'id' => $id, 'legislature_id' => $leg ?? $this->leg, 'map_id' => $map ?? $this->mapA,
            'jurisdiction_id' => $this->j[$scope], 'seats' => $seats, 'district_number' => $number,
            'actual_population' => 100 * $seats, 'fractional_seats' => $seats - 0.25,
            'convex_hull_ratio' => 0.75, 'is_contiguous' => true,
            'deleted_at' => $deleted ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($members as $m) {
            DB::table('legislature_district_jurisdictions')->insert([
                'id' => (string) Str::uuid(), 'district_id' => $id, 'jurisdiction_id' => $this->j[$m],
            ]);
        }

        return $id;
    }

    private function seedPlaces(): void
    {
        $this->district('S', 7, ['A', 'B']);               // members are children of S
        $this->district('A', 5, ['a1', 'a2']);             // members one level below A: counted per member row
        $this->district('A', 6, ['a1x', 'a1y'], null, false, null, 2); // two levels below A
        $this->district('A', 9, ['a1xx'], null, false, null, 3);       // three levels: never counted
        $this->district('A', 9, ['under_gone'], null, false, null, 4); // path broken by a deleted parent
        $this->district('A2', 8, ['b1']);
        $this->district('A', 4, ['a2'], $this->mapB);       // another map: still counted for the giant rows
        $this->district('A', 9, ['a1'], null, true);        // a deleted district
        $this->district('A', 9, ['a1'], null, false, (string) Str::uuid()); // another legislature
        $this->district('B', 5, ['c1'], null, false, null, 5);
    }

    /** The old districts-at member statement, kept here as the reference. */
    private function oldMemberRows(?string $mapId, string $scopeId): array
    {
        return DB::table('legislature_districts AS ld')
            ->join('legislature_district_jurisdictions AS ldj', 'ldj.district_id', '=', 'ld.id')
            ->join('jurisdictions AS j', function ($join) {
                $join->on('j.id', '=', 'ldj.jurisdiction_id')->whereNull('j.deleted_at');
            })
            ->where('ld.legislature_id', $this->leg)
            ->whereNull('ld.deleted_at')
            ->when($mapId, fn ($q) => $q->where('ld.map_id', $mapId))
            ->where(function ($q) use ($scopeId) {
                $q->where('j.parent_id', $scopeId)
                  ->orWhereExists(function ($sub) use ($scopeId) {
                      $sub->from('jurisdictions AS parent')
                          ->whereColumn('parent.id', 'j.parent_id')
                          ->where('parent.parent_id', $scopeId)
                          ->whereNull('parent.deleted_at');
                  });
            })
            ->select(
                'ld.id', 'ld.seats', 'ld.district_number', 'ld.actual_population',
                'ld.fractional_seats', 'ld.floor_override',
                'ld.convex_hull_ratio', 'ld.is_contiguous',
                'j.id AS jid', 'j.name AS jname', 'j.iso_code AS jiso', 'j.adm_level AS jadm',
                'j.population AS jpop',
                DB::raw('(SELECT COUNT(*) FROM jurisdictions c WHERE c.parent_id = j.id AND c.deleted_at IS NULL) AS jchild_count'),
                DB::raw('(SELECT jsc.population FROM jurisdictions jsc WHERE jsc.id = ld.jurisdiction_id AND jsc.deleted_at IS NULL) AS scope_pop'),
                DB::raw('(SELECT COUNT(*) FROM jurisdictions jcc WHERE jcc.parent_id = ld.jurisdiction_id AND jcc.deleted_at IS NULL) AS scope_child_count')
            )
            ->get()
            ->all();
    }

    /** The old districts-at giant statement, kept here as the reference. */
    private function oldGiantRows(string $scopeId, array $giantIds, int $totalSeats, int $rootPop): array
    {
        $in = "'".implode("','", $giantIds)."'";

        return DB::select("
            SELECT
                j.id, j.name, j.iso_code, j.adm_level, j.population,
                NULL AS type_a_apportioned,
                (CAST(j.population AS numeric) * :total_seats / :root_pop) AS fractional_seats,
                (SELECT COUNT(*) FROM jurisdictions c
                 WHERE c.parent_id = j.id AND c.deleted_at IS NULL) AS child_count,
                EXISTS (
                    SELECT 1
                    FROM legislature_districts ld2
                    JOIN legislature_district_jurisdictions ldj2 ON ldj2.district_id = ld2.id
                    JOIN jurisdictions jm ON jm.id = ldj2.jurisdiction_id AND jm.deleted_at IS NULL
                    WHERE ld2.legislature_id = :leg_id
                      AND ld2.deleted_at IS NULL
                      AND (
                          jm.parent_id = j.id
                          OR EXISTS (
                              SELECT 1 FROM jurisdictions jp
                              WHERE jp.id = jm.parent_id
                                AND jp.parent_id = j.id
                                AND jp.deleted_at IS NULL
                          )
                      )
                ) AS has_districts,
                COALESCE((
                    SELECT SUM(ld3.seats)
                    FROM legislature_districts ld3
                    JOIN legislature_district_jurisdictions ldj3 ON ldj3.district_id = ld3.id
                    JOIN jurisdictions jm3 ON jm3.id = ldj3.jurisdiction_id AND jm3.deleted_at IS NULL
                    WHERE ld3.legislature_id = :leg_id2
                      AND ld3.deleted_at IS NULL
                      AND (
                          jm3.parent_id = j.id
                          OR EXISTS (
                              SELECT 1 FROM jurisdictions jp3
                              WHERE jp3.id = jm3.parent_id
                                AND jp3.parent_id = j.id
                                AND jp3.deleted_at IS NULL
                          )
                      )
                ), 0) AS child_assigned_seats
            FROM jurisdictions j
            WHERE j.parent_id = :scope_id
              AND j.deleted_at IS NULL
              AND j.id IN ({$in})
        ", ['total_seats' => $totalSeats, 'root_pop' => $rootPop, 'leg_id' => $this->leg, 'leg_id2' => $this->leg, 'scope_id' => $scopeId]);
    }

    /** Rows as comparable arrays: every value as a string (bools as 0/1), sorted. */
    private function norm(array $rows, array $keys): array
    {
        $out = [];
        foreach ($rows as $r) {
            $row = [];
            foreach ($keys as $k) {
                $v = $r->{$k} ?? null;
                $row[$k] = $v === null ? null : (is_bool($v) ? (string) (int) $v : (string) $v);
            }
            $out[] = $row;
        }
        usort($out, fn ($a, $b) => strcmp(implode('|', array_map('strval', $a)), implode('|', array_map('strval', $b))));

        return $out;
    }

    private const MEMBER_KEYS = ['id', 'seats', 'district_number', 'actual_population', 'fractional_seats', 'floor_override',
        'convex_hull_ratio', 'is_contiguous', 'jid', 'jname', 'jiso', 'jadm', 'jpop', 'jchild_count', 'scope_pop', 'scope_child_count'];

    private const GIANT_KEYS = ['id', 'name', 'iso_code', 'adm_level', 'population', 'type_a_apportioned', 'fractional_seats',
        'child_count', 'has_districts', 'child_assigned_seats'];

    public function test_districts_at_member_rows_equal_the_old_statement(): void
    {
        $this->seedPlaces();
        foreach ([$this->mapA, $this->mapB, null] as $map) {
            foreach (['S', 'A', 'B'] as $scope) {
                $old = $this->oldMemberRows($map, $this->j[$scope]);
                $new = DistrictsAtReader::memberRows($this->leg, $map, $this->j[$scope], 2);
                $this->assertSame($this->norm($old, self::MEMBER_KEYS), $this->norm($new, self::MEMBER_KEYS), "scope $scope");
            }
        }
        // A district scope that is deleted gives a NULL population, as the old subquery did.
        DB::table('jurisdictions')->where('id', $this->j['B'])->update(['deleted_at' => now()]);
        $this->assertSame(
            $this->norm($this->oldMemberRows($this->mapA, $this->j['S']), self::MEMBER_KEYS),
            $this->norm(DistrictsAtReader::memberRows($this->leg, $this->mapA, $this->j['S'], 2), self::MEMBER_KEYS)
        );
    }

    public function test_districts_at_giant_rows_equal_the_old_statement(): void
    {
        $this->seedPlaces();
        $giants = [$this->j['A'], $this->j['A2']];
        $old = $this->oldGiantRows($this->j['S'], $giants, 1999, 900);
        $new = DistrictsAtReader::giantRows($this->leg, $this->j['S'], $giants, 1999, 900, 2);
        $this->assertSame($this->norm($old, self::GIANT_KEYS), $this->norm($new, self::GIANT_KEYS));

        // The rule itself, read from the fixture: A holds 5+5 (two member rows one level
        // below) + 6+6 (two rows two levels below) + 4 (the other map) = 26.
        $byId = [];
        foreach ($new as $r) {
            $byId[(string) $r->id] = $r;
        }
        $this->assertSame(26, $byId[$this->j['A']]->child_assigned_seats);
        $this->assertTrue($byId[$this->j['A']]->has_districts);
        $this->assertSame(8, $byId[$this->j['A2']]->child_assigned_seats);

        // A listed id that is not a live child of the scope gives no row.
        $this->assertSame([], DistrictsAtReader::giantRows($this->leg, $this->j['S'], [$this->j['a1']], 1999, 900, 2));
        $this->assertSame([], DistrictsAtReader::giantRows($this->leg, $this->j['S'], [], 1999, 900, 2));
    }

    public function test_districts_at_query_count_is_bounded_and_does_not_grow_with_districts(): void
    {
        $this->seedPlaces();
        $giants = [$this->j['A'], $this->j['A2']];

        DB::flushQueryLog();
        DB::enableQueryLog();
        DistrictsAtReader::memberRows($this->leg, $this->mapA, $this->j['S'], 5000);
        DistrictsAtReader::giantRows($this->leg, $this->j['S'], $giants, 1999, 900, 5000);
        $small = count(DB::getQueryLog());

        // Thirty more districts at the same scopes.
        for ($i = 0; $i < 30; $i++) {
            $this->district('A', 5, ['a1', 'a2', 'a1x'], null, false, null, 100 + $i);
            $this->district('S', 6, ['A2'], null, false, null, 200 + $i);
        }
        DB::flushQueryLog();
        DistrictsAtReader::memberRows($this->leg, $this->mapA, $this->j['S'], 5000);
        DistrictsAtReader::giantRows($this->leg, $this->j['S'], $giants, 1999, 900, 5000);
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();

        // memberRows: rows, child counts, scope populations (3).
        // giantRows: rows, child counts, districts, members, parents, grandparents (6).
        $this->assertLessThanOrEqual(9, $small);
        $this->assertSame($small, $large, 'the query count does not grow with the number of districts');
    }

    private function legRow(array $over = []): object
    {
        return (object) array_merge([
            'id' => $this->leg, 'jurisdiction_id' => $this->j['root'], 'updated_at' => '2026-12-01 10:00:00',
            'type_a_seats' => 1999, 'type_b_seats' => 0,
        ], $over);
    }

    /** A payload shaped like the heavy page data: floats with a zero fraction, nulls, bools, nested lists. */
    private function payload(): array
    {
        return [
            'children'  => [['id' => $this->j['A'], 'name' => 'Ål Ünïcode', 'fractional_seats' => 5.0, 'is_giant' => true,
                'cascade_seats' => 5, 'district_id' => null, 'adm_level' => 2, 'child_count' => 3]],
            'districts' => [
                ['id' => 'd1', 'seats' => 7, 'color_index' => 3, 'fractional_seats' => 6.75, 'convex_hull_ratio' => null,
                    'is_contiguous' => false, 'members' => [['id' => 'm1', 'population' => 12, 'fractional_seats' => 1.0]]],
                ['id' => 'd2', 'seats' => 5, 'color_index' => 0, 'fractional_seats' => 5.0, 'members' => []],
            ],
            'flags'     => ['cap' => null, 'floor_exceptions' => [], 'undrawn_leaf_giants' => null],
            'stats'     => ['population_equality' => null, 'community_integrity' => ['pct' => 100.0]],
            'quota'     => 1234.0,
        ];
    }

    public function test_stored_page_data_reads_back_identical(): void
    {
        $stamp = DistrictsPageStore::stamp($this->legRow(), $this->mapA);
        $this->assertNotNull($stamp);

        $builds = 0;
        $build = function () use (&$builds) {
            $builds++;

            return $this->payload();
        };
        $first  = DistrictsPageStore::remember($this->leg, $this->mapA, $this->j['S'], 'page', $stamp, $build);
        $second = DistrictsPageStore::remember($this->leg, $this->mapA, $this->j['S'], 'page', $stamp, $build);

        $this->assertSame(1, $builds, 'the second read comes from the store');
        $this->assertSame($this->payload(), $first);
        $this->assertSame($first, $second, 'same values and same PHP types after the store');
        $this->assertSame(json_encode($first), json_encode($second), 'the page JSON is byte for byte the same');

        // Another scope, map or kind is a separate entry.
        $this->assertNull(DistrictsPageStore::get($this->leg, $this->mapB, $this->j['S'], 'page', $stamp));
        $this->assertNull(DistrictsPageStore::get($this->leg, $this->mapA, $this->j['A'], 'page', $stamp));
        $this->assertNull(DistrictsPageStore::get($this->leg, $this->mapA, $this->j['S'], 'at', $stamp));
    }

    public function test_the_stored_entry_clears_when_the_map_or_its_districts_change(): void
    {
        $store = fn (string $stamp) => DistrictsPageStore::put($this->leg, $this->mapA, $this->j['S'], 'page', $stamp, $this->payload());
        $read  = fn (string $stamp) => DistrictsPageStore::get($this->leg, $this->mapA, $this->j['S'], 'page', $stamp);
        $stampNow = fn (array $over = []) => DistrictsPageStore::stamp($this->legRow($over), $this->mapA);

        // A district draw or edit flushes the legislature (recomputeDistrict, the draw controller).
        $s = $stampNow();
        $store($s);
        $this->assertNotNull($read($s));
        GeojsonDurableCache::flushLegislature($this->leg);
        $this->assertSame(0, DB::table('district_page_store')->count(), 'the row is deleted');
        $this->assertNotSame($s, $stampNow(), 'the counter moved, so the old stamp no longer matches');

        // The per-scope flush (flushRevealedCache walks every ancestor) clears the legislature too.
        $s = $stampNow();
        $store($s);
        GeojsonDurableCache::flushScope($this->leg, $this->mapA, $this->j['A']);
        $this->assertNull($read($s));
        $this->assertNotSame($s, $stampNow());

        // A map import or restore clears every legislature and the stored shapes.
        $s = $stampNow();
        $store($s);
        DB::table('jurisdiction_shapes')->insert(['jurisdiction_id' => $this->j['A'], 'band' => 7, 'tolerance' => 0.01, 'geojson' => '{}']);
        GeojsonDurableCache::flush();
        $this->assertNull($read($s));
        $this->assertSame(0, DB::table('jurisdiction_shapes')->count());
        $this->assertNotSame($s, $stampNow());

        // A data computed while a draw lands is stored under the stamp taken BEFORE it, so it is never read.
        $before = $stampNow();
        GeojsonDurableCache::flushLegislature($this->leg);
        $store($before);
        $this->assertNull($read($stampNow()));

        // The map row, the seat total and the root's settings are part of the stamp.
        $s = $stampNow();
        DB::table('legislature_district_maps')->where('id', $this->mapA)->update(['updated_at' => now()->addMinute()]);
        $this->assertNotSame($s, $stampNow());
        $s = $stampNow();
        $this->assertNotSame($s, $stampNow(['type_a_seats' => 2000]));
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->j['root'], 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotSame($s, $stampNow());

        // A writer that changes districts without a flush (a seed command, a revert) still
        // moves the stamp: insert, re-seat and delete each change it.
        $s = $stampNow();
        $did = $this->district('A', 5, ['a1']);
        $this->assertNotSame($s, $stampNow(), 'a new district moves the stamp');
        $s = $stampNow();
        DB::table('legislature_districts')->where('id', $did)->update(['seats' => 6]);
        $this->assertNotSame($s, $stampNow(), 'a re-seated district moves the stamp');
        $s = $stampNow();
        DB::table('legislature_districts')->where('id', $did)->update(['deleted_at' => now()]);
        $this->assertNotSame($s, $stampNow(), 'a deleted district moves the stamp');

        // Past the age bound a matching row is computed again.
        $s = $stampNow();
        $store($s);
        DB::table('district_page_store')->update(['created_at' => now()->subHours(1000)]);
        config(['district_pages.max_age_hours' => 24]);
        $this->assertNull($read($s));
        config(['district_pages.max_age_hours' => 0]);
        $this->assertNotNull($read($s), 'the bound is a setting; 0 turns it off');
    }

    public function test_a_stored_page_read_takes_a_pinned_number_of_queries(): void
    {
        $leg = $this->legRow();
        $s = DistrictsPageStore::stamp($leg, $this->mapA);
        DistrictsPageStore::put($this->leg, $this->mapA, $this->j['S'], 'page', $s, $this->payload());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $stamp = DistrictsPageStore::stamp($leg, $this->mapA);
        DistrictsPageStore::remember($this->leg, $this->mapA, $this->j['S'], 'page', $stamp, fn () => $this->fail('no recompute on a stored read'));
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        // map stamp, settings stamp, counters, district print, the stored row.
        $this->assertLessThanOrEqual(5, $n);
    }

    public function test_the_page_context_matches_the_model_context_without_reading_full_rows(): void
    {
        $model = JurisdictionContext::for(Jurisdiction::query()->findOrFail($this->j['a1x']));
        $this->assertSame($model, DistrictsPageContext::forId($this->j['a1x']));
        $this->assertSame(
            JurisdictionContext::for(Jurisdiction::query()->findOrFail($this->j['root'])),
            DistrictsPageContext::forId($this->j['root'])
        );
        // A deleted ancestor ends the chain in both readers.
        $this->assertSame(
            JurisdictionContext::for(Jurisdiction::query()->findOrFail($this->j['under_gone'])),
            DistrictsPageContext::forId($this->j['under_gone'])
        );
        $this->assertNull(DistrictsPageContext::forId($this->j['Bgone']));
    }

    public function test_the_districts_page_reads_column_lists_and_the_store(): void
    {
        $m = new ReflectionMethod(LegislatureController::class, 'districts');
        $lines = file($m->getFileName());
        $body = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        $this->assertStringContainsString('DistrictsPageStore::remember(', $body);
        $this->assertStringContainsString('DistrictsPageContext::forId(', $body);
        $this->assertStringNotContainsString('Jurisdiction::find(', $body, 'no full model row (geometry) for the context');
        $this->assertStringContainsString('DistrictChildSeats::sums(', $body);
        $this->assertDoesNotMatchRegularExpression("/table\\('jurisdictions'\\)[^;]*->first\\(\\);/s", $body, 'every jurisdiction row read names its columns');

        $at = new ReflectionMethod(LegislatureController::class, 'districtsAt');
        $atBody = implode('', array_slice($lines, $at->getStartLine() - 1, $at->getEndLine() - $at->getStartLine() + 1));
        $this->assertStringContainsString('DistrictsAtReader::memberRows(', $atBody);
        $this->assertStringContainsString('DistrictsAtReader::giantRows(', $atBody);
        $this->assertStringNotContainsString('giantDescendantIdList(', $atBody, 'no walk of the whole giant tree');
    }

    public function test_the_shape_route_answers_in_bounded_pages(): void
    {
        $parent = $this->jur('P', null, 50);
        $kids = [];
        foreach (['k1', 'k2', 'k3', 'k4', 'k5'] as $i => $k) {
            $kids[$k] = $this->jur($k, 'P', 10 + $i);
            DB::table('jurisdiction_shapes')->insert([
                'jurisdiction_id' => $kids[$k], 'band' => 7, 'parent_id' => $parent, 'tolerance' => 0.01,
                'geojson' => '{"type":"Point","coordinates":['.$i.',0]}',
                'min_x' => $i, 'min_y' => 0, 'max_x' => $i, 'max_y' => 0, 'centroid_lat' => 0.0, 'centroid_lng' => (float) $i,
                'created_at' => now(),
            ]);
        }
        $this->jur('k1child', 'k1', 1);
        // A place with no stored shape and no way to make one here (no PostGIS) is left out.
        $this->jur('k6', 'P', 1);

        $p0 = $this->getJson("/api/district-shapes?parent={$parent}&zoom=5&page=0&size=2")->assertOk()->json();
        $this->assertSame(0, $p0['page']);
        $this->assertSame(1, $p0['next_page']);
        $this->assertSame(7, $p0['band']);
        $this->assertCount(2, $p0['features']);
        $first = $p0['features'][0];
        $this->assertSame($kids['k1'], $first['id']);
        $this->assertSame(['id', 'name', 'slug', 'adm_level', 'population', 'iso_code', 'child_count', 'centroid_lat', 'centroid_lng'], array_keys($first['properties']));
        $this->assertSame(1, $first['properties']['child_count']);

        $p1 = $this->getJson("/api/district-shapes?parent={$parent}&zoom=5&page=1&size=2")->assertOk()->json();
        $this->assertSame(2, $p1['next_page']);
        $p2 = $this->getJson("/api/district-shapes?parent={$parent}&zoom=5&page=2&size=2")->assertOk()->json();
        $this->assertCount(1, $p2['features'], 'k5 has a shape, k6 has none');
        $this->assertSame(3, $p2['next_page']);
        $p3 = $this->getJson("/api/district-shapes?parent={$parent}&zoom=5&page=3&size=2")->assertOk()->json();
        $this->assertSame([], $p3['features']);
        $this->assertNull($p3['next_page']);

        // A viewport keeps only the shapes inside it.
        $box = $this->getJson("/api/district-shapes?parent={$parent}&zoom=5&page=0&size=10&bbox=2.5,-1,10,1")->assertOk()->json();
        $this->assertSame([$kids['k4'], $kids['k5']], array_column($box['features'], 'id'));

        // The page size is capped by the setting: no answer holds a whole country.
        config(['district_pages.shape_page_size' => 2, 'district_pages.shape_page_max' => 3]);
        $big = $this->getJson("/api/district-shapes?parent={$parent}&zoom=5&page=0&size=100000")->assertOk()->json();
        $this->assertCount(3, $big['features']);
        $this->assertSame(1, $big['next_page']);

        // A parent is required.
        $this->getJson('/api/district-shapes?zoom=5')->assertStatus(422);
        $this->getJson('/api/district-shapes?parent=not-an-id')->assertStatus(422);
    }

    public function test_zoom_bands_and_tolerance_come_from_the_extent(): void
    {
        $this->assertSame(7, DistrictShapes::bandForZoom(0));
        $this->assertSame(7, DistrictShapes::bandForZoom(7));
        $this->assertSame(9, DistrictShapes::bandForZoom(8));
        $this->assertSame(15, DistrictShapes::bandForZoom(20));

        // Overview band: diagonal / 1000, held between 110 m and 5.5 km.
        $this->assertEqualsWithDelta(0.01, DistrictShapes::toleranceFor(7, 0, 0, 6, 8), 1e-12);
        $this->assertSame(0.05, DistrictShapes::toleranceFor(7, -180, -60, 180, 80));
        $this->assertSame(0.001, DistrictShapes::toleranceFor(7, 0, 0, 0.1, 0.1));
        // A close band never goes coarser than one pixel at its own zoom.
        [, $cap] = DistrictShapes::toleranceRange(13);
        $this->assertLessThanOrEqual(360.0 / (256.0 * (2 ** 13)), $cap);
        $this->assertSame($cap, DistrictShapes::toleranceFor(13, 0, 0, 50, 50));
    }
}
