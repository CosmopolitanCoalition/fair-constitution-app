<?php

namespace Tests\Feature;

use App\Http\Controllers\LegislatureController;
use App\Support\DistrictChildSeats;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * PIN: the district mapper's per-giant-child seat sums start from the districts
 * of one legislature and one map and climb UP. They never walk a subtree down.
 *
 * Measured on the live box: GET /legislatures/bra-1-brazil/districts held the
 * old "WITH RECURSIVE giant_children ... desc_tree ... child_committed"
 * statement for more than 280 seconds. That statement walked every giant
 * child's whole subtree first and joined the districts last.
 *
 * The rule this fixture pins is the old statement's rule: a member counts for
 * giant child G when it lies 0 to 4 levels below G on a live path; a drawn
 * subdivision counts at its parent jurisdiction; each district counts once per
 * giant child; the map filter and the deleted_at filters hold.
 */
class DistrictChildSeatsTest extends TestCase
{
    private string $scope;

    private string $leg;

    private string $mapA;

    private string $mapB;

    /** @var array<string, string> name => jurisdiction id */
    private array $j = [];

    protected function setUp(): void
    {
        parent::setUp();
        // This fixture drops and rebuilds four tables. It runs on the phpunit
        // sqlite connection only. On any other connection it stops here, so a
        // real jurisdictions table is never dropped.
        self::assertSame('sqlite', DB::connection()->getDriverName());
        foreach (['legislature_district_jurisdictions', 'district_subdivisions', 'legislature_districts', 'jurisdictions'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable()->index();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('legislature_districts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->uuid('map_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();   // the scope the district was drawn at
            $t->smallInteger('seats');
            $t->smallInteger('bonus_seats')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('legislature_district_jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('district_id')->index();
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('subdivision_id')->nullable();
        });
        Schema::create('district_subdivisions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_jurisdiction_id');
            $t->timestamp('deleted_at')->nullable();
        });

        $this->leg  = (string) Str::uuid();
        $this->mapA = (string) Str::uuid();
        $this->mapB = (string) Str::uuid();

        // The tree. G is the giant child under test. Its chain runs five deep.
        $this->scope = $this->jur('scope', null);
        $this->jur('G', 'scope');
        $this->jur('g1', 'G');
        $this->jur('g2', 'g1');
        $this->jur('g3', 'g2');
        $this->jur('g4', 'g3');
        $this->jur('g5', 'g4');          // depth 5: outside the rule
        $this->jur('g1b', 'G');          // a second branch, depth 1
        $this->jur('gone', 'G', true);   // a deleted node at depth 1
        $this->jur('under_gone', 'gone'); // live, but its path to G is broken
        $this->jur('G2', 'scope');       // a second giant child
        $this->jur('h1', 'G2');
        $this->jur('N', 'scope');        // a child that is not a giant
        $this->jur('n1', 'N');
    }

    private function jur(string $name, ?string $parent, bool $deleted = false): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert([
            'id' => $id,
            'parent_id' => $parent !== null ? $this->j[$parent] : null,
            'deleted_at' => $deleted ? now() : null,
        ]);

        return $this->j[$name] = $id;
    }

    /** @param list<string> $members jurisdiction names */
    private function district(int $seats, int $bonus, array $members, ?string $map = null, bool $deleted = false, ?string $leg = null): string
    {
        $id = (string) Str::uuid();
        DB::table('legislature_districts')->insert([
            'id' => $id, 'legislature_id' => $leg ?? $this->leg, 'map_id' => $map ?? $this->mapA,
            'seats' => $seats, 'bonus_seats' => $bonus, 'deleted_at' => $deleted ? now() : null,
        ]);
        foreach ($members as $name) {
            DB::table('legislature_district_jurisdictions')->insert([
                'id' => (string) Str::uuid(), 'district_id' => $id, 'jurisdiction_id' => $this->j[$name],
            ]);
        }

        return $id;
    }

    private function drawn(string $districtId, string $parentName, bool $deleted = false): void
    {
        $sid = (string) Str::uuid();
        DB::table('district_subdivisions')->insert([
            'id' => $sid, 'parent_jurisdiction_id' => $this->j[$parentName], 'deleted_at' => $deleted ? now() : null,
        ]);
        DB::table('legislature_district_jurisdictions')->insert([
            'id' => (string) Str::uuid(), 'district_id' => $districtId, 'subdivision_id' => $sid,
        ]);
    }

    private function seedTree(): void
    {
        // Counted for G on map A: 5 + 6 + 7 + 2 + 8 + 5 = 33 seats, 0 + 1 + 0 + 1 + 0 + 0 = 2 bonus.
        $this->district(5, 0, ['G']);              // depth 0
        $this->district(6, 1, ['g2']);             // depth 2
        $this->district(7, 0, ['g4']);             // depth 4, the last level that counts
        $this->drawn($this->district(2, 1, []), 'g1'); // a drawn subdivision at depth 1
        $this->district(8, 0, ['g1b', 'g3']);      // two members inside G: counted once
        $this->district(5, 0, ['g1', 'h1']);       // spans G and G2: counted once for each

        // Not counted for G on map A.
        $this->district(9, 0, ['g5']);                              // depth 5
        $this->district(9, 0, ['under_gone']);                      // path broken by a deleted node
        $this->district(9, 0, ['gone']);                            // the member itself is deleted
        $this->district(9, 0, ['g1'], null, true);                  // a soft-deleted district
        $this->drawn($this->district(9, 0, []), 'g1', true);        // a soft-deleted subdivision
        $this->district(9, 0, ['g1'], null, false, (string) Str::uuid()); // another legislature
        $this->district(9, 0, ['n1']);                              // inside a non-giant child
        $this->district(4, 3, ['g1'], $this->mapB);                 // the other map
    }

    public function test_sums_follow_the_depth_map_and_deleted_rules(): void
    {
        $this->seedTree();
        $giants = [$this->j['G'], $this->j['G2']];

        // Chunk 2 forces every query to run in several bounded pieces.
        $a = DistrictChildSeats::sums($this->scope, $giants, $this->leg, $this->mapA, 2);
        $this->assertSame(['seats' => 33, 'bonus' => 2], $a[$this->j['G']]);
        $this->assertSame(['seats' => 5, 'bonus' => 0], $a[$this->j['G2']]);
        $this->assertArrayNotHasKey($this->j['N'], $a, 'a non-giant child gets no sum');
        $this->assertCount(2, $a);

        // Nor does the scope a district was drawn at: it only says which lists are read first.
        foreach ([['scope'], ['G', 'g1'], ['G', 'gone', 'g3', 'g4', 'N']] as $scopes) {
            foreach (DB::table('legislature_districts')->pluck('id') as $n => $id) {
                DB::table('legislature_districts')->where('id', $id)->update(['jurisdiction_id' => $this->j[$scopes[$n % count($scopes)]]]);
            }
            $this->assertEquals($a, DistrictChildSeats::sums($this->scope, $giants, $this->leg, $this->mapA, 2));
        }

        // The chunk size never changes the answer.
        $this->assertEquals($a, DistrictChildSeats::sums($this->scope, $giants, $this->leg, $this->mapA, 5000));

        // The other map holds one district inside G.
        $b = DistrictChildSeats::sums($this->scope, $giants, $this->leg, $this->mapB, 2);
        $this->assertSame([$this->j['G'] => ['seats' => 4, 'bonus' => 3]], $b);

        // No map filter: both maps count.
        $all = DistrictChildSeats::sums($this->scope, $giants, $this->leg, null, 2);
        $this->assertSame(['seats' => 37, 'bonus' => 5], $all[$this->j['G']]);
        $this->assertSame(['seats' => 5, 'bonus' => 0], $all[$this->j['G2']]);
    }

    public function test_only_listed_giant_children_of_the_scope_receive_sums(): void
    {
        $this->seedTree();

        $this->assertSame([], DistrictChildSeats::sums($this->scope, [], $this->leg, $this->mapA, 2));

        // N is listed as a giant here, so the district inside it now counts.
        $n = DistrictChildSeats::sums($this->scope, [$this->j['N']], $this->leg, $this->mapA, 2);
        $this->assertSame([$this->j['N'] => ['seats' => 9, 'bonus' => 0]], $n);

        // g1 is not a direct child of the scope. It never receives a sum.
        $this->assertSame([], DistrictChildSeats::sums($this->scope, [$this->j['g1']], $this->leg, $this->mapA, 2));

        // A deleted giant child receives nothing.
        DB::table('jurisdictions')->where('id', $this->j['G'])->update(['deleted_at' => now()]);
        $gone = DistrictChildSeats::sums($this->scope, [$this->j['G'], $this->j['G2']], $this->leg, $this->mapA, 2);
        $this->assertSame([$this->j['G2'] => ['seats' => 5, 'bonus' => 0]], $gone);
    }

    /** W-0670: the parts of one page share one reader, so a district's members are read once. */
    public function test_one_reader_reads_the_members_once_and_gives_the_same_answers(): void
    {
        $giants = [$this->j['G'], $this->j['G2']];
        foreach ([$this->mapA, $this->mapB, null] as $map) {
            $alone = DistrictChildSeats::sums($this->scope, $giants, $this->leg, $map, 2);
            $want = DB::table('district_subdivisions as ds')
                ->join('legislature_district_jurisdictions as ldj', 'ldj.subdivision_id', '=', 'ds.id')
                ->join('legislature_districts as ld', 'ld.id', '=', 'ldj.district_id')
                ->whereNull('ds.deleted_at')->whereNull('ld.deleted_at')->where('ld.legislature_id', $this->leg)
                ->when($map !== null, fn ($q) => $q->where('ld.map_id', $map))
                ->groupBy('ds.parent_jurisdiction_id')
                ->selectRaw('ds.parent_jurisdiction_id AS cid, SUM(ld.seats) AS s')
                ->pluck('s', 'cid')->map(fn ($s) => (int) $s)->all();

            $reader = new \App\Support\DistrictMemberReader(5000);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $drawn = $reader->drawnSeats($this->leg, $map);
            $shared = DistrictChildSeats::sums($this->scope, $giants, $this->leg, $map, 5000, $reader);
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            $this->assertEquals($alone, $shared);
            $this->assertEquals($want, $drawn, 'the drawn seats are those of the grouped statement they replaced');
            foreach (['legislature_districts', 'legislature_district_jurisdictions', 'district_subdivisions'] as $t) {
                $this->assertLessThanOrEqual(1, count(array_filter($log, fn ($q) => str_contains($q, "from \"{$t}\""))), "{$t} is read once");
            }
        }
    }

    public function test_the_page_no_longer_walks_subtrees_down(): void
    {
        $m = new ReflectionMethod(LegislatureController::class, 'districts');
        $lines = file($m->getFileName());
        $body = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        $this->assertStringNotContainsString('desc_tree', $body, 'no downward subtree walk remains');
        $this->assertStringNotContainsString('child_committed', $body);
        $this->assertStringContainsString('DistrictChildSeats::sums(', $body, 'the sums come from the upward climb');
    }
}
