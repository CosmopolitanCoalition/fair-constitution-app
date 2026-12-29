<?php

namespace Tests\Unit;

use App\Services\FirstStart\PlaceChain;
use PHPUnit\Framework\TestCase;

/**
 * First start, "Your places": the breadcrumb rule (App\Services\FirstStart\PlaceChain::clean).
 * One entry per level, no two names in a row the same, levels the data lacks skipped, smallest
 * place first. DB-free.
 */
class FirstStartPlaceChainTest extends TestCase
{
    private static function row(string $id, string $name, int $adm): object
    {
        return (object) ['id' => $id, 'name' => $name, 'slug' => strtolower($name), 'adm_level' => $adm];
    }

    public function test_the_chain_runs_from_the_smallest_place_to_the_planet(): void
    {
        $chain = PlaceChain::clean([
            self::row('p', 'Earth', 0),
            self::row('c', 'Velmora', 1),
            self::row('r', 'Lareth', 2),
            self::row('k', 'Ashcombe County', 3),
            self::row('t', 'Marrowford', 4),
            self::row('n', 'Willow Bend', 6),
        ]);

        $this->assertSame(['Willow Bend', 'Marrowford', 'Ashcombe County', 'Lareth', 'Velmora', 'Earth'], array_column($chain, 'name'));
        $this->assertSame(['neighbourhood', 'city', 'county', 'region', 'country', 'planet'], array_column($chain, 'level'));
    }

    public function test_a_repeated_name_in_a_row_shows_once_as_the_smaller_place(): void
    {
        $chain = PlaceChain::clean([
            self::row('p', 'Earth', 0),
            self::row('de', 'Germany', 1),
            self::row('be-state', 'Berlin', 2),
            self::row('be-city', ' berlin ', 4),
            self::row('mitte', 'Mitte', 5),
        ]);

        $this->assertSame(['Mitte', 'berlin', 'Germany', 'Earth'], array_column($chain, 'name'));
        $this->assertSame('be-city', $chain[1]['id']);
    }

    public function test_the_same_name_apart_is_kept(): void
    {
        $chain = PlaceChain::clean([
            self::row('p', 'Earth', 0),
            self::row('lu', 'Luxembourg', 1),
            self::row('d', 'Diekirch', 2),
            self::row('lc', 'Luxembourg', 4),
        ]);

        $this->assertSame(['Luxembourg', 'Diekirch', 'Luxembourg', 'Earth'], array_column($chain, 'name'));
    }

    public function test_missing_levels_are_skipped_and_never_filled(): void
    {
        $chain = PlaceChain::clean([
            self::row('p', 'Earth', 0),
            self::row('c', 'Velmora', 1),
            self::row('t', 'Marrowford', 4),
        ]);

        $this->assertSame([4, 1, 0], array_column($chain, 'adm_level'));
        $this->assertCount(3, $chain);
    }

    public function test_one_entry_per_level_and_empty_rows_are_dropped(): void
    {
        $chain = PlaceChain::clean([
            self::row('p', 'Earth', 0),
            self::row('c', 'Velmora', 1),
            self::row('x', '   ', 2),
            ['id' => '', 'name' => 'No id', 'adm_level' => 3],
            ['id' => 'nolevel', 'name' => 'No level', 'adm_level' => null],
            self::row('t-old', 'Old Marrowford', 4),
            self::row('t', 'Marrowford', 4),
        ]);

        // The later row of a level is the one nearer the point (ancestorChain gives the planet first).
        $this->assertSame(['t', 'c', 'p'], array_column($chain, 'id'));
    }

    public function test_the_parts_of_a_typed_address(): void
    {
        $this->assertSame([['springfield' => true], ['velmora' => true]], PlaceChain::nameParts('Springfield, Velmora'));
        $this->assertSame(
            [['123 main st' => true], ['sometown ca' => true, 'sometown' => true]],
            PlaceChain::nameParts('123 Main St, Sometown CA 90210'),
        );
        $this->assertSame([['12 high st' => true], ['ca' => false]], PlaceChain::nameParts('12 High St, 90210, CA, ,'));
        $this->assertSame([], PlaceChain::nameParts(' , '));
    }

    public function test_an_empty_chain_stays_empty(): void
    {
        $this->assertSame([], PlaceChain::clean([]));
    }
}
