<?php

namespace Tests\Unit;

use App\Services\ActivationService;
use App\Services\Demo\Display\DemoDisplay;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W-0828 display-only demo, the in-memory generator. Pure: no query, deterministic per seed.
 */
final class DemoDisplayTest extends TestCase
{
    private function place(string $id = 'p-1', ?int $population = 84_399_813, array $languages = ['de']): array
    {
        return ['id' => $id, 'name' => 'Testland', 'population' => $population, 'official_languages' => $languages];
    }

    /** @return list<string> */
    private function names(array $out): array
    {
        $names = array_column($out['legislature']['members'], 'name');
        $names[] = $out['executive']['head']['name'];
        foreach ($out['executive']['ministers'] as $m) {
            $names[] = $m['name'];
        }
        foreach ($out['court']['judges'] as $j) {
            $names[] = $j['name'];
        }

        return $names;
    }

    public function test_same_seed_gives_identical_output(): void
    {
        $this->assertSame(DemoDisplay::forPlace($this->place(), 'node-a'), DemoDisplay::forPlace($this->place(), 'node-a'));
    }

    public function test_a_different_place_gives_different_names(): void
    {
        $a = $this->names(DemoDisplay::forPlace($this->place('p-1'), 'node-a'));
        $b = $this->names(DemoDisplay::forPlace($this->place('p-2'), 'node-a'));
        $this->assertNotSame($a, $b);
    }

    public function test_no_name_repeats_in_one_result(): void
    {
        foreach ([['de'], ['en', 'fr'], ['xx']] as $langs) {
            $names = $this->names(DemoDisplay::forPlace($this->place('p-9', 8_000_000_000, $langs)));
            $this->assertSame(count($names), count(array_unique($names)));
        }
    }

    public function test_seats_follow_the_cube_root(): void
    {
        foreach ([1 => 1, 100 => 5, 84_399_813 => 439, 8_000_000_000 => 2000] as $pop => $seats) {
            $out = DemoDisplay::forPlace($this->place('p', $pop));
            $this->assertSame($seats, $out['legislature']['seats'], "population $pop");
            $this->assertSame(ActivationService::cubeRootSeats($pop), $out['legislature']['seats']);
        }
    }

    public function test_a_chamber_below_five_seats_is_one_district_with_a_note(): void
    {
        $out = DemoDisplay::forPlace($this->place('p', 3));
        $this->assertSame(3, $out['legislature']['seats']);
        $this->assertSame([['n' => 1, 'seats' => 3]], $out['legislature']['districts']);
        $this->assertContains(DemoDisplay::NOTE_CHAMBER_BELOW_BAND, $out['notes']);
    }

    public function test_the_district_rule_holds_for_every_seat_count_from_5_to_2100(): void
    {
        // Every value from 5 up meets both rules. No value is an exception.
        for ($s = 5; $s <= 2100; $s++) {
            $sizes = DemoDisplay::districtSizes($s);
            $this->assertSame($s, array_sum($sizes), "sum for $s");
            $this->assertGreaterThanOrEqual(DemoDisplay::SEAT_MIN, min($sizes), "min for $s");
            $this->assertLessThanOrEqual(DemoDisplay::SEAT_MAX, max($sizes), "max for $s");
            $this->assertLessThanOrEqual(1, max($sizes) - min($sizes), "even for $s");
            $this->assertCount($s <= 9 ? 1 : (int) ceil($s / 9), $sizes, "count for $s");
        }
    }

    public function test_caps_hold_at_eight_billion(): void
    {
        $out = DemoDisplay::forPlace($this->place('earth', 8_000_000_000, ['en']));
        $leg = $out['legislature'];
        $this->assertSame(2000, $leg['seats']);
        $this->assertCount(DemoDisplay::LIST_CAP, $leg['districts']);
        $this->assertSame(223, $leg['district_count']);
        $this->assertCount(DemoDisplay::LIST_CAP, $leg['members']);
        $this->assertSame(2000 - DemoDisplay::LIST_CAP, $leg['more']);
        $this->assertSame(8_000_000_000, $out['people']['residents']);
    }

    public function test_the_shape_counts(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $seed) {
            $out = DemoDisplay::forPlace($this->place('p-'.$seed, 50_000), $seed);
            $this->assertSame(['place', 'people', 'legislature', 'executive', 'court', 'organizations', 'activity', 'notes'], array_keys($out));
            $this->assertSame(DemoDisplay::HEAD_ROLE_KEY, $out['executive']['head']['role_key']);
            $this->assertThat(count($out['executive']['ministers']), $this->logicalAnd($this->greaterThanOrEqual(4), $this->lessThanOrEqual(6)));
            $judges = count($out['court']['judges']);
            $this->assertContains($judges, [5, 7, 9]);
            $this->assertThat(count($out['organizations']), $this->logicalAnd($this->greaterThanOrEqual(3), $this->lessThanOrEqual(5)));
            $this->assertThat(count($out['activity']), $this->logicalAnd($this->greaterThanOrEqual(6), $this->lessThanOrEqual(8)));
            $days = array_column($out['activity'], 'days_ago');
            $this->assertSame(0, $days[0]);
            for ($i = 1; $i < count($days); $i++) {
                $this->assertGreaterThan($days[$i - 1], $days[$i]);
            }
        }
    }

    public function test_null_and_zero_population_give_five_seats_and_the_note(): void
    {
        foreach ([null, 0] as $pop) {
            $out = DemoDisplay::forPlace($this->place('p', $pop));
            $this->assertSame(5, $out['legislature']['seats']);
            $this->assertSame(1, $out['legislature']['district_count']);
            $this->assertNull($out['people']['residents']);
            $this->assertContains(DemoDisplay::NOTE_POPULATION_NOT_MEASURED, $out['notes']);
        }
        $this->assertNull(DemoDisplay::forPlace($this->place('p', null))['place']['population']);
    }

    public function test_every_text_that_is_not_a_name_is_a_key(): void
    {
        $out = DemoDisplay::forPlace($this->place('p', 1_000_000, ['en', 'es']), 'k');
        $keys = array_merge(
            [$out['executive']['head']['role_key']],
            array_column($out['executive']['ministers'], 'role_key'),
            array_column($out['organizations'], 'type_key'),
            array_column($out['organizations'], 'name_key'),
            array_column($out['activity'], 'kind_key'),
            $out['notes'],
        );
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^demo_[a-z0-9_]+$/', $key);
            $this->assertStringNotContainsString(' ', $key);
        }
        foreach ($out['activity'] as $a) {
            foreach ($a['params'] as $v) {
                $this->assertTrue(is_int($v) || is_string($v));
            }
        }
    }

    public function test_no_database_query_runs(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        DemoDisplay::forPlace($this->place('p', 8_000_000_000), 'n');
        DemoDisplay::forPlace($this->place('q', null), 'n');
        $this->assertSame(0, $queries);
    }
}
