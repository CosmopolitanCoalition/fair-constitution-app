<?php

namespace Tests\Feature;

use App\Services\Districting\DistrictPageSeats;
use App\Services\DistrictingService;
use App\Support\DistrictChildRows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PIN (W-0670): the districts map page asks the seat cascade from indexes, and every answer is the
 * engine's answer.
 *
 * 1. On random trees (three levels, giants, places with no shape, removed places, two live maps, a
 *    retired map, a removed map, districts with no map) DistrictPageSeats and DistrictingService
 *    give the same giant children and the same seat budget for every place.
 * 2. The page reader never asks a place row for its shape, and its number of queries does not grow
 *    with the number of children.
 * 3. DistrictChildRows gives the rows of the statement it replaced: one per live child in id order,
 *    the district with the lowest id, the live child count, the share to four places.
 *
 * Runs on the sqlite fixture connection only. It drops and rebuilds its tables.
 */
class DistrictPageSeatsTest extends TestCase
{
    private string $leg;

    private string $root;

    /** @var list<string> */
    private array $all = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::connection()->getDriverName());
        foreach (['legislature_district_jurisdictions', 'legislature_districts', 'legislature_district_maps',
            'legislatures', 'constitutional_settings', 'jurisdictions'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable()->index();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(1);
            $t->bigInteger('population')->nullable();
            $t->string('iso_code')->nullable();
            $t->text('geom')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->integer('type_a_seats');
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('legislature_district_maps', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('status');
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
            $t->boolean('floor_override')->default(false);
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('legislature_district_jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('district_id')->index();
            $t->uuid('jurisdiction_id')->nullable()->index();
            $t->uuid('subdivision_id')->nullable();
        });
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestamps();
        });
    }

    private function place(?string $parent, int $pop, int $level, bool $shape = true, bool $gone = false): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'parent_id' => $parent, 'name' => 'P', 'slug' => $id, 'adm_level' => $level,
            'population' => $pop, 'geom' => $shape ? 'x' : null, 'deleted_at' => $gone ? now() : null]);

        return $this->all[] = $id;
    }

    /** One random world. The seed makes a failure repeatable. */
    private function world(int $seed): void
    {
        mt_srand($seed);
        foreach (['jurisdictions', 'legislatures', 'legislature_district_maps', 'legislature_districts', 'legislature_district_jurisdictions'] as $t) {
            DB::table($t)->delete();
        }
        $this->all = [];
        $this->root = $this->place(null, 1_000_000, 0);
        $this->leg = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $this->leg, 'jurisdiction_id' => $this->root, 'type_a_seats' => mt_rand(20, 120)]);

        $maps = [null];
        foreach ([['active', false], ['draft', false], ['archived', false], ['draft', true]] as [$status, $gone]) {
            $maps[] = $id = (string) Str::uuid();
            DB::table('legislature_district_maps')->insert(['id' => $id, 'legislature_id' => $this->leg, 'status' => $status, 'deleted_at' => $gone ? now() : null]);
        }

        $levels = [[$this->root]];
        for ($l = 1; $l <= 3; $l++) {
            $levels[$l] = [];
            foreach (array_slice($levels[$l - 1], 0, 4) as $parent) {
                for ($i = 0, $n = mt_rand(0, 9); $i < $n; $i++) {
                    $big = mt_rand(0, 3) === 0;
                    $levels[$l][] = $this->place($parent, $big ? mt_rand(200_000, 900_000) : mt_rand(0, 40_000), $l, mt_rand(0, 7) !== 0, mt_rand(0, 9) === 0);
                }
            }
        }
        // Districts with members of any level, in any map. A place can be in several. The seats of
        // two districts differ, so the engine's "most seats" has one answer.
        $seats = 1;
        for ($d = 0; $d < 25; $d++) {
            $did = (string) Str::uuid();
            DB::table('legislature_districts')->insert(['id' => $did, 'legislature_id' => mt_rand(0, 9) === 0 ? (string) Str::uuid() : $this->leg,
                'map_id' => $maps[mt_rand(0, 4)], 'jurisdiction_id' => $this->root, 'seats' => ++$seats, 'bonus_seats' => mt_rand(0, 1),
                'floor_override' => (bool) mt_rand(0, 1), 'deleted_at' => mt_rand(0, 7) === 0 ? now() : null]);
            for ($m = 0; $m < 4; $m++) {
                DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $did, 'jurisdiction_id' => $this->all[array_rand($this->all)]]);
            }
            DB::table('legislature_district_jurisdictions')->insert(['id' => (string) Str::uuid(), 'district_id' => $did, 'jurisdiction_id' => null, 'subdivision_id' => (string) Str::uuid()]);
        }
    }

    public function test_every_answer_of_the_page_reader_is_the_engines_answer(): void
    {
        $giants = 0;
        $drawn = 0;
        for ($seed = 1; $seed <= 25; $seed++) {
            $this->world($seed);
            $map = DB::table('legislature_district_maps')->where('status', 'active')->value('id');
            $engine = new DistrictingService();
            $page = new DistrictPageSeats();
            foreach ($this->all as $id) {
                $want = $engine->giantChildrenForScope($id, $this->leg);
                self::assertSame($want, $page->giantChildrenForScope($id, $this->leg), "giants, seed {$seed}");
                $giants += count($want);
            }
            foreach ($this->all as $id) {
                $want = $engine->computeSeatBudget($id, $this->leg);
                self::assertSame($want, $page->computeSeatBudget($id, $this->leg), "budget, seed {$seed}");
                self::assertSame($engine->computeSeatBudget($id, $this->leg, $map), $page->computeSeatBudget($id, $this->leg, $map), "budget of one map, seed {$seed}");
                $drawn += $want !== null ? 1 : 0;
            }
            // A budget asked first, before any list was read, is the same too.
            $fresh = new DistrictPageSeats();
            $last = end($this->all);
            self::assertSame((new DistrictingService())->computeSeatBudget($last, $this->leg), $fresh->computeSeatBudget($last, $this->leg));
        }
        self::assertGreaterThan(50, $giants, 'the worlds hold giants');
        self::assertGreaterThan(200, $drawn, 'the worlds hold budgets');
    }

    public function test_the_page_reader_asks_no_place_for_its_shape_and_its_reads_do_not_grow(): void
    {
        $count = function (int $children): array {
            DB::table('jurisdictions')->delete();
            DB::table('legislatures')->delete();
            $this->all = [];
            $this->root = $this->place(null, 1_000_000, 0);
            $this->leg = (string) Str::uuid();
            DB::table('legislatures')->insert(['id' => $this->leg, 'jurisdiction_id' => $this->root, 'type_a_seats' => 40]);
            $kids = [];
            for ($i = 0; $i < $children; $i++) {
                $kids[] = $this->place($this->root, 1000 + $i, 1);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page = new DistrictPageSeats();
            $page->giantChildrenForScope($this->root, $this->leg);
            foreach ($kids as $k) {
                self::assertNotNull($page->computeSeatBudget($k, $this->leg));
            }
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $log;
        };
        $few = $count(5);
        $many = $count(60);
        self::assertSame([], array_values(array_filter($many, fn ($q) => str_contains($q, 'has_geom'))), 'no place row is asked for its shape');
        // The settings of the root are read per ask by ConstitutionalDefaults, so only the reads of places and districts count.
        $reads = fn (array $log): int => count(array_filter($log, fn ($q) => preg_match('/from "(jurisdictions|legislature_districts|legislature_district_jurisdictions)"/', $q)));
        self::assertSame($reads($few), $reads($many), 'the reads do not grow with the children');
        self::assertLessThanOrEqual(5, $reads($many));
    }

    public function test_the_child_rows_are_the_rows_of_the_statement_they_replaced(): void
    {
        $seated = 0;
        for ($seed = 40; $seed < 55; $seed++) {
            $this->world($seed);
            $maps = [null, DB::table('legislature_district_maps')->where('status', 'active')->value('id')];
            foreach ($maps as $map) {
                foreach (array_slice($this->all, 0, 6) as $scope) {
                    $want = [];
                    foreach (DB::table('jurisdictions')->where('parent_id', $scope)->whereNull('deleted_at')->orderBy('id')->get() as $j) {
                        $d = DB::table('legislature_districts as ld')
                            ->join('legislature_district_jurisdictions as ldj', 'ldj.district_id', '=', 'ld.id')
                            ->where('ldj.jurisdiction_id', $j->id)->where('ld.legislature_id', $this->leg)->whereNull('ld.deleted_at')
                            ->when($map !== null, fn ($q) => $q->where('ld.map_id', $map))
                            ->orderBy('ld.id')->first(['ld.id', 'ld.seats', 'ld.floor_override']);
                        $seated += $d !== null ? 1 : 0;
                        $want[] = [$j->id, $j->name, $j->slug, $j->adm_level, $j->population, round($j->population / 12345.5, 4), $d?->id, $d?->seats, $d?->floor_override,
                            DB::table('jurisdictions')->where('parent_id', $j->id)->whereNull('deleted_at')->count(), 0, 0, null];
                    }
                    foreach ([1, 7, null] as $chunk) {
                        $got = array_map(fn ($c) => [$c->id, $c->name, $c->slug, $c->adm_level, $c->population, round((float) $c->fractional_seats, 4), $c->district_id, $c->district_seats,
                            $c->floor_override, $c->child_count, $c->child_assigned_seats, $c->child_bonus_seats, $c->type_a_apportioned],
                            DistrictChildRows::read($scope, $this->leg, $map, 12345.5, $chunk));
                        self::assertEquals($want, $got, "seed {$seed}");
                    }
                }
            }
        }
        self::assertGreaterThan(20, $seated, 'the worlds hold seated children');
    }
}
