<?php

namespace Tests\Feature;

use App\Support\ConcurrentIndex;
use App\Support\DistrictMemberReader;
use App\Support\DistrictShapes;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

/**
 * PIN (lane map-speed, W-0670): the districts map page on a cold slow disk. Read side only.
 *
 * 1. The members of the districts are read from the two partial member indexes. The rows equal
 *    the rows of the statement they replaced (kept below as the reference) on a fixture.
 * 2. The stored shapes of a page are read by parent first. The answer is byte for byte the
 *    answer of the read by key, also for a shape stored under another parent.
 * 3. An index build that was stopped part way is dropped and built again; a usable index is
 *    left alone. The index migration does nothing on another database.
 * 4. The measuring script changes nothing and its prints follow the page data.
 *
 * 5. The two flag statements of the page read the districts of the one legislature once and the
 *    members from the partial indexes, with the rows of the statements they replaced.
 *
 * Runs on the sqlite fixture connection only. It drops and rebuilds its tables.
 */
class DistrictsPageColdReadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::connection()->getDriverName());

        foreach (['legislature_district_jurisdictions', 'jurisdictions', 'district_page_store',
            'district_page_generations', 'jurisdiction_shapes'] as $t) {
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
        Schema::create('legislature_district_jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('district_id')->index();
            $t->uuid('jurisdiction_id')->nullable()->index();
            $t->uuid('subdivision_id')->nullable();
        });
        (require base_path('database/migrations/2027_01_05_170000_create_district_page_store_tables.php'))->up();

        require_once base_path('scripts/ops/measure_districts_page.php');
    }

    // ── 1. Members ────────────────────────────────────────────────────────────

    /** @return list<string> "district|place|piece", sorted */
    private function memberKeys(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[] = $r->district_id.'|'.($r->jurisdiction_id ?? '-').'|'.($r->subdivision_id ?? '-');
        }
        sort($out);

        return $out;
    }

    public function test_the_member_rows_equal_the_rows_of_the_statement_they_replaced(): void
    {
        $districts = [];
        for ($d = 0; $d < 7; $d++) {
            $districts[] = $id = (string) Str::uuid();
            for ($m = 0; $m < $d; $m++) {
                // Districts 0 to 4 hold places, 5 and 6 hold drawn pieces. District 0 is empty.
                DB::table('legislature_district_jurisdictions')->insert([
                    'id' => (string) Str::uuid(), 'district_id' => $id,
                    'jurisdiction_id' => $d < 5 ? (string) Str::uuid() : null,
                    'subdivision_id'  => $d < 5 ? null : (string) Str::uuid(),
                ]);
            }
        }
        $other = (string) Str::uuid();   // a district that is not asked for
        DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $other, 'jurisdiction_id' => (string) Str::uuid()]);

        // The reference: the one statement the reader ran before.
        $old = DB::table('legislature_district_jurisdictions')->whereIn('district_id', $districts)
            ->get(['district_id', 'jurisdiction_id', 'subdivision_id']);
        $this->assertCount(21, $old);

        foreach ([5000, 3, 1] as $chunk) {
            $reader = new DistrictMemberReader($chunk);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $new = iterator_to_array($reader->members($districts), false);
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            $this->assertSame($this->memberKeys($old), $this->memberKeys($new), "chunk {$chunk}");
            foreach ($new as $row) {
                $this->assertSame(['district_id', 'jurisdiction_id', 'subdivision_id'], array_keys((array) $row));
            }
            $this->assertCount((int) ceil(7 / $chunk), $log, 'one statement per chunk of districts');
            foreach ($log as $sql) {
                // Each branch names the columns of one partial index and its condition.
                $this->assertStringContainsString('"jurisdiction_id" is not null', $sql);
                $this->assertStringContainsString('"subdivision_id" is not null', $sql);
                $this->assertStringContainsString('union all', $sql);
                $this->assertStringNotContainsString('*  from "legislature_district_jurisdictions"', $sql);
                $this->assertStringNotContainsString('"id"', $sql, 'the row id is in no member index');
            }

            // A second ask reads nothing.
            DB::enableQueryLog();
            DB::flushQueryLog();
            $again = iterator_to_array($reader->members($districts), false);
            $this->assertSame([], DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame($this->memberKeys($new), $this->memberKeys($again));
        }
    }

    public function test_a_member_statement_stays_inside_the_limit_of_bound_values(): void
    {
        // The statement names each district twice. The largest chunk is half of 60,000.
        $ids = [];
        for ($i = 0; $i < 30001; $i++) {
            $ids[] = sprintf('00000000-0000-4000-8000-%012d', $i);
        }
        DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $ids[30000], 'subdivision_id' => (string) Str::uuid()]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = iterator_to_array((new DistrictMemberReader(1000000))->members($ids), false);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $rows);
        $this->assertCount(2, $log);
        foreach ($log as $q) {
            $this->assertLessThanOrEqual(60000, count($q['bindings']));
        }
    }

    // ── 2. Shapes ─────────────────────────────────────────────────────────────

    private function place(string $name, ?string $parent): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'parent_id' => $parent, 'name' => $name, 'slug' => Str::slug($name), 'population' => 10]);

        return $id;
    }

    private function shape(string $id, ?string $storedParent, int $n, int $band = 7): void
    {
        DB::table('jurisdiction_shapes')->insert([
            'jurisdiction_id' => $id, 'band' => $band, 'parent_id' => $storedParent, 'tolerance' => 0.01,
            'geojson' => '{"type":"Point","coordinates":['.$n.',1]}',
            'min_x' => $n, 'min_y' => 1, 'max_x' => $n, 'max_y' => 1, 'centroid_lat' => 1.0, 'centroid_lng' => (float) $n,
            'created_at' => now(),
        ]);
    }

    /** @return list<string> the statements that read the shape table */
    private function shapeReads(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return array_values(array_filter($log, fn ($q) => str_contains($q, 'from "jurisdiction_shapes"')));
    }

    public function test_the_shapes_of_a_page_are_read_by_parent_with_the_same_answer(): void
    {
        $parent = $this->place('Parent', null);
        $elsewhere = $this->place('Elsewhere', null);
        $kids = [];
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'] as $n => $name) {
            $kids[] = $this->place($name, $parent);
            $this->shape($kids[$n], $parent, $n);
            $this->shape($kids[$n], $parent, 100 + $n, 9);   // another band: never mixed in
        }
        $this->place('Foxtrot', $parent);                     // no stored shape
        $stranger = $this->place('Golf', $elsewhere);
        $this->shape($stranger, $elsewhere, 50);              // another parent's shape: never mixed in

        // The read by parent.
        $byParent = [];
        $reads0 = $this->shapeReads(function () use (&$byParent, $parent) {
            $byParent[0] = DistrictShapes::page($parent, 5, 0, 3);
        });
        $reads1 = $this->shapeReads(function () use (&$byParent, $parent) {
            $byParent[1] = DistrictShapes::page($parent, 5, 1, 3);
        });
        $this->assertSame(3, $byParent[0]['count']);
        $this->assertSame(2, $byParent[1]['count'], 'Foxtrot has no shape and is left out');
        $this->assertStringNotContainsString('[100,1]', $byParent[0]['json'].$byParent[1]['json']);
        $this->assertStringNotContainsString('[50,1]', $byParent[0]['json'].$byParent[1]['json']);
        // Page 0 finds every shape by parent: one read of the shape table.
        $this->assertCount(1, $reads0);
        $this->assertStringContainsString('"parent_id" = ?', $reads0[0]);
        // Page 1 misses Foxtrot by parent and then asks for it by key, as the page did before.
        $this->assertStringContainsString('"parent_id" = ?', $reads1[0]);
        $this->assertStringNotContainsString('"parent_id" = ?', $reads1[1]);

        // The reference: the same rows stored with no parent, so every shape comes from the read
        // by key, which is the read this page made before.
        DB::table('jurisdiction_shapes')->update(['parent_id' => null]);
        $byKey = [DistrictShapes::page($parent, 5, 0, 3), DistrictShapes::page($parent, 5, 1, 3)];
        $this->assertSame($byKey[0]['json'], $byParent[0]['json']);
        $this->assertSame($byKey[1]['json'], $byParent[1]['json']);
        $this->assertSame($byKey, $byParent);

        // A shape stored under another parent (a place that moved) is still given.
        DB::table('jurisdiction_shapes')->where('band', 7)->update(['parent_id' => $parent]);
        DB::table('jurisdiction_shapes')->where('jurisdiction_id', $kids[1])->update(['parent_id' => $elsewhere]);
        $moved = [DistrictShapes::page($parent, 5, 0, 3), DistrictShapes::page($parent, 5, 1, 3)];
        $this->assertSame($byKey, $moved);

        // The viewport filter gives the same answer on both reads.
        $box = [2.5, 0.0, 10.0, 2.0];
        $boxMoved = DistrictShapes::page($parent, 5, 0, 10, $box);
        DB::table('jurisdiction_shapes')->update(['parent_id' => null]);
        $this->assertSame(DistrictShapes::page($parent, 5, 0, 10, $box), $boxMoved);
        $this->assertSame(2, $boxMoved['count']);
    }

    public function test_a_page_with_every_shape_stored_reads_the_shape_table_once(): void
    {
        $parent = $this->place('Parent', null);
        foreach (['Alpha', 'Bravo', 'Charlie'] as $n => $name) {
            $this->shape($this->place($name, $parent), $parent, $n);
        }
        $reads = $this->shapeReads(fn () => DistrictShapes::page($parent, 5, 0, 200));
        $this->assertCount(1, $reads);
        $this->assertStringContainsString('"parent_id" = ?', $reads[0]);
    }

    // ── 3. Index builds that can resume ───────────────────────────────────────

    /** @return array{0: Connection, 1: \ArrayObject<int,string>} */
    private function fakePostgres(?bool $usable): array
    {
        $ran = new \ArrayObject();
        $db = Mockery::mock(Connection::class);
        $db->shouldReceive('getDriverName')->andReturn('pgsql');
        $db->shouldReceive('selectOne')->andReturn($usable === null ? null : (object) ['usable' => $usable]);
        $db->shouldReceive('statement')->andReturnUsing(function (string $sql) use ($ran) {
            $ran[] = preg_replace('/\s+/', ' ', $sql);

            return true;
        });

        return [$db, $ran];
    }

    public function test_an_index_build_resumes_after_a_stop(): void
    {
        $definition = 'things (a) INCLUDE (b) WHERE gone IS NULL';

        [$db, $ran] = $this->fakePostgres(null);
        $this->assertSame(ConcurrentIndex::BUILT, ConcurrentIndex::ensure('things_a_idx', $definition, $db));
        $this->assertSame(['CREATE INDEX CONCURRENTLY IF NOT EXISTS things_a_idx ON '.$definition], $ran->getArrayCopy());

        // Left behind invalid by a stopped build: dropped, then built again.
        [$db, $ran] = $this->fakePostgres(false);
        $this->assertSame(ConcurrentIndex::REBUILT, ConcurrentIndex::ensure('things_a_idx', $definition, $db));
        $this->assertSame([
            'DROP INDEX CONCURRENTLY IF EXISTS things_a_idx',
            'CREATE INDEX CONCURRENTLY IF NOT EXISTS things_a_idx ON '.$definition,
        ], $ran->getArrayCopy());

        // Usable: no statement at all, so a second run of the migration costs nothing.
        [$db, $ran] = $this->fakePostgres(true);
        $this->assertSame(ConcurrentIndex::KEPT, ConcurrentIndex::ensure('things_a_idx', $definition, $db));
        $this->assertSame([], $ran->getArrayCopy());

        [$db, $ran] = $this->fakePostgres(true);
        ConcurrentIndex::drop('things_a_idx', $db);
        $this->assertSame(['DROP INDEX CONCURRENTLY IF EXISTS things_a_idx'], $ran->getArrayCopy());
    }

    public function test_an_index_name_is_checked_and_other_databases_are_left_alone(): void
    {
        // sqlite: nothing runs, nothing fails.
        $this->assertSame(ConcurrentIndex::SKIPPED, ConcurrentIndex::ensure('things_a_idx', 'things (a)'));
        ConcurrentIndex::drop('things_a_idx');

        foreach (['things; DROP TABLE x', 'Things', 'a b', ''] as $bad) {
            try {
                ConcurrentIndex::ensure($bad, 'things (a)');
                $this->fail("the name '{$bad}' was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_index_migration_builds_without_a_long_lock_and_can_run_again(): void
    {
        $file = base_path('database/migrations/2027_02_02_100000_districts_page_cold_read_indexes.php');
        $migration = require $file;
        $this->assertFalse($migration->withinTransaction, 'CREATE INDEX CONCURRENTLY cannot run inside a transaction');
        $migration->up();     // sqlite: no statement
        $migration->up();
        $migration->down();

        $source = (string) file_get_contents($file);
        $this->assertStringNotContainsString('DB::statement', $source, 'every build goes through ConcurrentIndex');
        $this->assertStringNotContainsString('UPDATE ', $source);
        $this->assertStringContainsString('legislature_districts (legislature_id, map_id)', $source);
        $this->assertStringContainsString('WHERE deleted_at IS NULL', $source);

        // The index holds every column the page print and the per-map count read.
        $stamp = (string) file_get_contents(app_path('Support/DistrictsPageStore.php'));
        $this->assertStringContainsString("COUNT(*) AS n, COALESCE(SUM(seats), 0) AS s, COALESCE(SUM(actual_population), 0) AS p, MAX(updated_at) AS u, MAX(created_at) AS c", $stamp);
        foreach (['id', 'jurisdiction_id', 'district_number', 'seats', 'bonus_seats', 'fractional_seats', 'floor_override', 'status', 'actual_population', 'convex_hull_ratio', 'is_contiguous', 'created_at', 'updated_at'] as $column) {
            $this->assertMatchesRegularExpression('/INCLUDE \([^)]*\b'.$column.'\b[^)]*\)/', $source);
        }
    }

    // ── 4. The measuring script ───────────────────────────────────────────────

    public function test_the_measuring_script_reads_its_options(): void
    {
        $o = measure_parse_args([]);
        $this->assertSame('served', $o['mode']);
        $this->assertSame(['India', 'Brazil'], $o['places']);
        $this->assertTrue($o['shapes']);
        $this->assertNull($o['disk_ms']);

        $o = measure_parse_args(['--mode=compute', '--place=Peru', '--place=Chad', '--no-shapes', '--disk-ms=9', '--dump=/tmp/x.json', '--json', '--page=/legislatures/earth/districts?scope=peru']);
        $this->assertSame('compute', $o['mode']);
        $this->assertSame(['Peru', 'Chad'], $o['places']);
        $this->assertFalse($o['shapes']);
        $this->assertSame(9.0, $o['disk_ms']);
        $this->assertSame('/tmp/x.json', $o['dump']);
        $this->assertTrue($o['json']);
        $this->assertSame(['/legislatures/earth/districts?scope=peru'], $o['pages']);

        foreach (['--mode=write', '--page=legislatures/x', '--what'] as $bad) {
            try {
                measure_parse_args([$bad]);
                $this->fail("{$bad} was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_print_follows_the_page_data_and_nothing_else(): void
    {
        $props = [
            'children' => [['id' => 'a', 'fractional_seats' => 5.0]], 'districts' => [], 'quota' => 100.0,
            'flags' => ['cap' => null], 'stats' => [], 'scope' => ['id' => 's'], 'legislature' => ['id' => 'l'],
            'can_draw' => false, 'errors' => [], 'auth' => ['user' => null],
        ];
        $a = measure_prop_hashes($props);
        $this->assertSame($a, measure_prop_hashes(['can_draw' => true, 'auth' => ['user' => 'x'], 'errors' => ['e']] + $props), 'who reads the page is not page data');

        $changed = $props;
        $changed['children'][0]['fractional_seats'] = 5.0001;
        $b = measure_prop_hashes($changed);
        $this->assertNotSame($a['all'], $b['all']);
        $this->assertNotSame($a['parts']['children'], $b['parts']['children']);
        $this->assertSame($a['parts']['flags'], $b['parts']['flags'], 'the part that changed is named');

        $this->assertSame(
            'select * from "t" where "id" in (?, ...) and "n" = ? and "s" = ?',
            measure_normalise_sql("select *\n  from \"t\" -- note\n where \"id\" in (?, ?, ?) and \"n\" = 12 and \"s\" = 'x y'")
        );
        $top = measure_top_statements([
            ['sql' => 'select 1 from a where id = 1', 'ms' => 2.0],
            ['sql' => 'select 1 from a where id = 2', 'ms' => 3.0],
            ['sql' => 'select 1 from b', 'ms' => 4.0],
        ]);
        $this->assertSame(['sql' => 'select ? from a where id = ?', 'count' => 2, 'ms' => 5.0], $top[0]);
    }

    public function test_a_measurement_leaves_the_database_and_the_cache_as_they_were(): void
    {
        $leg = (string) Str::uuid();
        $otherLeg = (string) Str::uuid();
        $scope = (string) Str::uuid();
        foreach ([$leg, $otherLeg] as $l) {
            DB::table('district_page_store')->insert(['legislature_id' => $l, 'map_key' => 'none', 'scope_id' => $scope, 'kind' => 'page', 'stamp' => 'st', 'payload' => '{"kept":true}', 'created_at' => now()]);
        }
        $before = DB::table('district_page_store')->orderBy('id')->get()->toJson();

        // Served: the stored row is there for the page. What the page writes is taken back.
        $seen = null;
        $run = measure_in_rollback(function () use (&$seen, $leg, $scope) {
            $seen = DB::table('district_page_store')->where('legislature_id', $leg)->count();
            DB::table('district_page_store')->where('legislature_id', $leg)->update(['payload' => '{"written":true}']);
            DB::table('jurisdictions')->insert(['id' => $scope, 'name' => 'Written']);

            return 'answer';
        }, 'served', $leg);
        $this->assertSame(1, $seen);
        $this->assertSame('answer', $run['result']);
        $this->assertSame(3, $run['statements']);
        $this->assertSame($before, DB::table('district_page_store')->orderBy('id')->get()->toJson());
        $this->assertSame(0, DB::table('jurisdictions')->count());
        $this->assertSame(0, DB::transactionLevel());

        // Compute: the stored rows of this legislature are put aside for the page, and are back after.
        $run = measure_in_rollback(function () use (&$seen, $leg, $otherLeg) {
            $seen = [DB::table('district_page_store')->where('legislature_id', $leg)->count(),
                DB::table('district_page_store')->where('legislature_id', $otherLeg)->count()];
        }, 'compute', $leg);
        $this->assertSame([0, 1], $seen);
        $this->assertSame(2, $run['statements'], 'the statement that puts the stored rows aside is not counted');
        $this->assertSame($before, DB::table('district_page_store')->orderBy('id')->get()->toJson());

        // A page that fails is rolled back too.
        try {
            measure_in_rollback(function () use ($scope) {
                DB::table('jurisdictions')->insert(['id' => $scope, 'name' => 'Written']);
                throw new \RuntimeException('page failed');
            });
            $this->fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('page failed', $e->getMessage());
        }
        $this->assertSame(0, DB::table('jurisdictions')->count());
        $this->assertSame(0, DB::transactionLevel());

        // The cache is read and never written.
        $real = new \Illuminate\Cache\ArrayStore();
        $real->put('there', 'value', 60);
        $store = measure_read_only_store($real);
        $repository = new \Illuminate\Cache\Repository($store);
        $this->assertSame('value', $repository->get('there'));
        $this->assertSame('computed', $repository->remember('missing', 60, fn () => 'computed'));
        $repository->put('there', 'changed', 60);
        $repository->forever('new', 1);
        $repository->forget('there');
        $repository->increment('count');
        $repository->tags(['a'])->put('tagged', 1, 60);
        $repository->tags(['a'])->flush();
        $store->flush();
        $this->assertSame('value', $real->get('there'));
        $this->assertNull($real->get('missing'));
        $this->assertNull($real->get('new'));
        $this->assertNull($real->get('count'));
        $this->assertTrue($repository->lock('x', 5)->get());

        // The script names no key and writes to no table by itself.
        $source = (string) file_get_contents(base_path('scripts/ops/measure_districts_page.php'));
        $this->assertSame(1, preg_match_all('/->delete\(\)/', $source), 'one delete, inside the transaction that is rolled back');
        $this->assertStringNotContainsStringIgnoringCase('insert', $source);
        $this->assertStringNotContainsString('->update(', $source);
        $this->assertStringNotContainsString('DB_PASSWORD', $source);
    }

    public function test_the_page_data_is_found_in_both_kinds_of_answer(): void
    {
        $json = new \Illuminate\Http\JsonResponse(['component' => 'X', 'props' => ['quota' => 3]]);
        $this->assertSame(['quota' => 3], measure_page_props($json));
        $this->assertNull(measure_page_props(new \Illuminate\Http\Response('plain')));
        $this->assertNull(measure_page_props(new \Illuminate\Http\RedirectResponse('/elsewhere')));

        // The full page a browser gets first: the page data rides in the root view.
        $html = \Inertia\Inertia::render('Legislature/Districts', ['quota' => 3, 'children' => [['id' => 'a']]])
            ->toResponse(\Illuminate\Http\Request::create('/legislatures/x/districts', 'GET'));
        $props = measure_page_props($html);
        $this->assertSame(3, $props['quota'] ?? null);
        $this->assertSame([['id' => 'a']], $props['children'] ?? null);
    }

    public function test_one_address_is_measured_through_the_application_and_nothing_is_written(): void
    {
        Schema::dropIfExists('legislatures');
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        $root = $this->place('Earth', null);
        $india = $this->place('India', $root);
        $this->place('Chad', $root);
        DB::table('jurisdictions')->where('id', $this->place('Gone', $root))->update(['deleted_at' => now()]);
        $leg = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $leg, 'jurisdiction_id' => $root, 'created_at' => now()]);
        DB::table('legislatures')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $india, 'created_at' => now()]);

        $this->assertSame([
            ['label' => 'Earth', 'uri' => '/legislatures/earth/districts'],
            ['label' => 'India inside the map of Earth', 'uri' => '/legislatures/earth/districts?scope=india'],
            ['label' => 'India, its own legislature', 'uri' => '/legislatures/india/districts'],
            ['label' => 'Chad inside the map of Earth', 'uri' => '/legislatures/earth/districts?scope=chad'],
            ['label' => 'Gone (no such place below Earth)', 'uri' => ''],
        ], measure_default_pages(['india', 'Chad', 'Gone']));
        $this->assertSame($leg, measure_legislature_of('/legislatures/earth/districts?scope=india'));
        $this->assertSame($leg, measure_legislature_of("/legislatures/{$leg}/districts"));
        $this->assertNull(measure_legislature_of('/legislatures/nowhere/districts'));
        $this->assertNull(measure_legislature_of('/api/district-shapes?parent=x'));

        DB::table('district_page_store')->insert(['legislature_id' => $leg, 'map_key' => 'none', 'scope_id' => $root, 'kind' => 'page', 'stamp' => 'st', 'payload' => '{}', 'created_at' => now()]);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $options = measure_parse_args(['--mode=compute']);

        $skipped = measure_one($kernel, 'Gone', '', $options);
        $this->assertNull($skipped['status']);

        // No such legislature: the application answers 404 and the measurement reports it.
        $missing = measure_one($kernel, 'Nowhere', '/legislatures/nowhere/districts', $options);
        $this->assertSame(404, $missing['status']);
        $this->assertGreaterThanOrEqual(1, $missing['statements']);
        $this->assertLessThanOrEqual($missing['wall_ms'], $missing['page_ms'], 'the page answer is part of the whole time');
        $this->assertArrayNotHasKey('hash', $missing);
        $this->assertArrayNotHasKey('blocks_read', $missing, 'only Postgres counts blocks');
        $this->assertSame(1, DB::table('district_page_store')->count(), 'the stored page data is back');
        $this->assertSame(0, DB::transactionLevel());

        // The report names what could not be measured and what the application answered.
        $measured = ['label' => 'Earth', 'uri' => '/legislatures/earth/districts', 'status' => 200, 'page_ms' => 1900.0, 'wall_ms' => 2500.0,
            'db_ms' => 1500.0, 'statements' => 40, 'top' => [['sql' => 'select ?', 'count' => 2, 'ms' => 3.5]],
            'blocks_read' => 300, 'blocks_from_memory' => 9000, 'read_ms' => 0.0, 'cold_disk_estimate_ms' => 2700.0,
            'children' => 250, 'districts' => 60, 'hash' => ['all' => 'abc123', 'parts' => []],
            'shapes' => ['requests' => 2, 'features' => 250, 'bytes' => 2048]];
        $text = measure_format(['mode' => 'compute', 'pages' => [$skipped, $missing, $measured], 'total_ms' => 12000.0,
            'state' => ['tables' => [['name' => 'jurisdictions', 'pages' => 1000, 'visible_pct' => 99.5]],
                'indexes' => [['name' => 'jurisdictions_live_parent_page_idx', 'usable' => false]]]]);
        $this->assertStringContainsString('Mode: compute. Nothing was changed.', $text);
        $this->assertStringContainsString('not measured', $text);
        $this->assertStringContainsString('answer           404', $text);
        $this->assertStringContainsString('time             2.50 s  (page and shapes together; database 1.50 s, 40 statements)', $text);
        $this->assertStringContainsString('page answer      1.90 s', $text);
        $this->assertStringContainsString('blocks read      300 from outside Postgres memory', $text);
        $this->assertStringContainsString('about 2.7 s', $text);
        $this->assertStringContainsString('print            abc123', $text);
        $this->assertStringContainsString('250 children, 60 districts', $text);
        $this->assertStringContainsString('visible 99.5 %', $text);
        $this->assertStringContainsString('NOT USABLE', $text);
        $this->assertStringContainsString('Total time: 12.0 s.', $text);
    }

    // ── 5. The flag statements ────────────────────────────────────────────────

    /** One statement of the page, as the controller sends it, in words sqlite also knows. */
    private function pageStatement(string $variable, bool $oneMap): string
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(app_path('Http/Controllers/LegislatureController.php')));
        $this->assertSame(1, preg_match('/\$'.$variable.' = DB::select\("(.*?)\n        ", array_merge\(/s', $source, $m));

        return $this->sqliteWords($m[1], $oneMap);
    }

    private function sqliteWords(string $sql, bool $oneMap): string
    {
        $sql = (string) preg_replace('/\{\$\w+MapClause\}/', $oneMap ? 'AND ld.map_id = ?' : '', $sql);

        return str_replace(['::int', '\$', 'BOOL_OR('], ['', '$', 'MAX('], (string) preg_replace('/^\s*--.*$/m', '', $sql));
    }

    /** The statement for incomplete scopes before W-0670 changed its reads. */
    private const OLD_INCOMPLETE = "
        WITH RECURSIVE candidate_scopes AS (
            SELECT DISTINCT ld.jurisdiction_id AS scope_id FROM legislature_districts ld
             WHERE ld.legislature_id = ? AND ld.deleted_at IS NULL {\$incompMapClause}
            UNION SELECT ? AS scope_id
        ), ancestor_walk(orig_scope_id, current_id, depth) AS (
            SELECT cs.scope_id, cs.scope_id, 0 FROM candidate_scopes cs
            UNION ALL
            SELECT aw.orig_scope_id, j.parent_id, aw.depth + 1 FROM ancestor_walk aw
              JOIN jurisdictions j ON j.id = aw.current_id AND j.deleted_at IS NULL
             WHERE aw.depth < 3 AND j.parent_id IS NOT NULL
        ), interesting_scopes AS (
            SELECT DISTINCT orig_scope_id AS scope_id FROM ancestor_walk WHERE current_id = ?
        ), district_members AS (
            SELECT DISTINCT ldj.jurisdiction_id FROM legislature_district_jurisdictions ldj
              JOIN legislature_districts ld ON ld.id = ldj.district_id
               AND ld.legislature_id = ? AND ld.deleted_at IS NULL {\$incompMapClause}
        ), shapeless AS (
            SELECT ng.id FROM interesting_scopes s JOIN jurisdictions ng ON ng.parent_id = s.scope_id
             WHERE ng.geom IS NULL AND ng.deleted_at IS NULL
        ), scopes_with_districts_only AS (
            SELECT DISTINCT ld.jurisdiction_id FROM legislature_districts ld
             WHERE ld.legislature_id = ? AND ld.deleted_at IS NULL {\$incompMapClause}
        )
        SELECT j.id AS scope_id, j.name AS scope_name, COUNT(child.id) AS unassigned_count
          FROM interesting_scopes is_
          JOIN jurisdictions j ON j.id = is_.scope_id AND j.deleted_at IS NULL
          JOIN jurisdictions child ON child.parent_id = j.id AND child.deleted_at IS NULL
         WHERE (j.id = ? OR j.id IN (SELECT jurisdiction_id FROM scopes_with_districts_only))
           AND j.id NOT IN (SELECT jurisdiction_id FROM district_members)
           AND child.id NOT IN (SELECT jurisdiction_id FROM district_members)
           AND child.id NOT IN (SELECT jurisdiction_id FROM scopes_with_districts_only)
           AND child.id NOT IN (SELECT id FROM shapeless)
         GROUP BY j.id, j.name HAVING COUNT(child.id) > 0 ORDER BY j.id";

    /** The statement for deep overages before W-0670 changed its reads. */
    private const OLD_DEEP = "
        WITH RECURSIVE scopes_with_districts AS (
            SELECT DISTINCT ld.jurisdiction_id AS scope_id FROM legislature_districts ld
             WHERE ld.legislature_id = ? AND ld.deleted_at IS NULL {\$deepMapClause}
        ), ancestor_walk(orig_scope_id, current_id, depth) AS (
            SELECT swd.scope_id, swd.scope_id, 0 FROM scopes_with_districts swd
            UNION ALL
            SELECT aw.orig_scope_id, j.parent_id, aw.depth + 1 FROM ancestor_walk aw
              JOIN jurisdictions j ON j.id = aw.current_id AND j.deleted_at IS NULL
             WHERE aw.depth < 3 AND j.parent_id IS NOT NULL
        ), interesting_scopes AS (
            SELECT DISTINCT orig_scope_id AS scope_id FROM ancestor_walk WHERE current_id = ?
        )
        SELECT j.id AS scope_id, j.name AS scope_name, COUNT(ld.id) AS num_districts,
               SUM(ld.seats - COALESCE(ld.bonus_seats, 0)) AS seat_sum, SUM(COALESCE(ld.bonus_seats, 0)) AS bonus_sum,
               MAX(ld.seats) AS max_seats, MIN(ld.seats) AS min_seats, MAX(ld.floor_override) AS has_floor
          FROM interesting_scopes is_
          JOIN jurisdictions j ON j.id = is_.scope_id AND j.deleted_at IS NULL
          JOIN legislature_districts ld ON ld.jurisdiction_id = j.id
           AND ld.legislature_id = ? AND ld.deleted_at IS NULL {\$deepMapClause}
         GROUP BY j.id, j.name ORDER BY j.id";

    public function test_the_flag_statements_give_the_rows_of_the_statements_they_replaced(): void
    {
        Schema::table('jurisdictions', fn ($t) => $t->string('geom')->nullable());
        Schema::dropIfExists('legislature_districts');
        Schema::create('legislature_districts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('map_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->integer('seats');
            $t->integer('bonus_seats')->nullable();
            $t->boolean('floor_override')->default(false);
            $t->timestamp('deleted_at')->nullable();
        });
        [$leg, $otherLeg, $map, $oldMap] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $district = function (string $scope, int $seats, array $members, array $with = []) use ($leg, $map): string {
            $id = (string) Str::uuid();
            DB::table('legislature_districts')->insert($with + ['id' => $id, 'legislature_id' => $leg, 'map_id' => $map,
                'jurisdiction_id' => $scope, 'seats' => $seats, 'bonus_seats' => 0]);
            foreach ($members as $m) {
                DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $id, 'jurisdiction_id' => $m]);
            }

            return $id;
        };
        // Root > Big (a giant with its own districts) > B0..B3; Root > R0..R3 and Bare (no shape).
        $root = $this->place('Root', null);
        $big = $this->place('Big', $root);
        $r = array_map(fn ($n) => $this->place("R{$n}", $root), range(0, 3));
        $b = array_map(fn ($n) => $this->place("B{$n}", $big), range(0, 3));
        DB::table('jurisdictions')->update(['geom' => 'shape']);
        $this->place('Bare', $root);
        DB::table('jurisdictions')->where('id', $this->place('Gone', $big))->update(['deleted_at' => now(), 'geom' => 'shape']);
        $district($root, 7, [$r[0], $r[1]]);
        $district($root, 2, [$r[2]], ['bonus_seats' => 1, 'floor_override' => true]);
        $district($big, 6, [$b[0]]);
        $district($big, 5, [$b[1]], ['map_id' => $oldMap]);
        $district($big, 9, [$b[2]], ['deleted_at' => now()]);
        $district($big, 8, [$b[2], $r[3]], ['legislature_id' => $otherLeg]);

        $compare = function () use ($leg, $map, $root, $big): array {
            $all = [];
            foreach ([true, false] as $oneMap) {
                $own = $oneMap ? [$leg, $map] : [$leg];
                foreach ([$root, $big] as $scope) {
                    $old = DB::select($this->sqliteWords(self::OLD_INCOMPLETE, $oneMap), [...$own, $root, $scope, ...$own, ...$own, $root]);
                    $new = DB::select($this->pageStatement('incompleteRows', $oneMap), [...$own, $root, $scope, $root]);
                    $this->assertEquals($old, $new);
                    $deepOld = DB::select($this->sqliteWords(self::OLD_DEEP, $oneMap), [...$own, $scope, ...$own]);
                    $deepNew = DB::select($this->pageStatement('deepScopeRows', $oneMap), [...$own, $scope]);
                    $this->assertEquals($deepOld, $deepNew);
                    $this->assertNotSame([], $deepNew);
                    $all[] = array_column($new, 'unassigned_count', 'scope_name');
                }
            }

            return $all;
        };

        // One map: R3 is left over at the root, B1 to B3 in Big. Every map: B1 has a district.
        $this->assertEquals([['Root' => 1, 'Big' => 3], ['Big' => 3], ['Root' => 1, 'Big' => 2], ['Big' => 2]], array_map(function ($rows) {
            krsort($rows);

            return $rows;
        }, $compare()));

        // A drawn piece in the map: both statements then answer with no row, as before.
        $piece = $district($big, 5, []);
        DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $piece, 'subdivision_id' => (string) Str::uuid()]);
        $this->assertSame([[], [], [], []], $compare());

        // The reads: the districts once, and each member branch with the condition of its index.
        foreach (['incompleteRows', 'deepScopeRows'] as $variable) {
            $this->assertSame(1, substr_count($this->pageStatement($variable, true), 'FROM legislature_districts ld'));
        }
        $sql = $this->pageStatement('incompleteRows', true);
        $this->assertStringContainsString('ldj.jurisdiction_id IS NOT NULL', $sql);
        $this->assertStringContainsString('ldj.subdivision_id IS NOT NULL', $sql);
    }
}
