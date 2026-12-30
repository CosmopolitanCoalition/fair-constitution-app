<?php

namespace Tests\Unit;

use App\Services\FirstStart\BorrowedPlaces;
use PHPUnit\Framework\TestCase;

/** A place that a small box takes from a linked box: only a whole chain with known fields is kept. */
class BorrowedPlacesTest extends TestCase
{
    private const EARTH = '11111111-1111-4111-8111-111111111111';

    private const LAND = '22222222-2222-4222-8222-222222222222';

    private function row(string $id, int $level, ?string $parent, array $more = []): array
    {
        return $more + ['id' => $id, 'name' => "Place $level", 'slug' => "place-$level", 'adm_level' => $level, 'parent_id' => $parent, 'iso_code' => null, 'timezone' => 'UTC', 'population' => 5, 'population_year' => 2020];
    }

    public function test_a_whole_chain_is_kept_with_known_fields_only(): void
    {
        $got = BorrowedPlaces::clean(['chain' => [$this->row(self::EARTH, 0, null), $this->row(self::LAND, 1, self::EARTH, ['geom' => 'x', 'is_active' => false, 'name' => '<b>Land</b>', 'population' => '7'])]]);
        $this->assertSame([], $got['matches']);
        $this->assertCount(2, $got['chain']);
        $this->assertSame('Land', $got['chain'][1]['name']);
        $this->assertNull($got['chain'][1]['population']);
        $this->assertSame(['id', 'adm_level', 'parent_id', 'name', 'slug', 'iso_code', 'timezone', 'population', 'population_year'], array_keys($got['chain'][1]));
    }

    public function test_a_broken_chain_is_dropped_whole(): void
    {
        $land = $this->row(self::LAND, 1, self::EARTH);
        $this->assertSame([], BorrowedPlaces::clean(['chain' => [$land]])['chain'], 'the planet is missing');
        $this->assertSame([], BorrowedPlaces::clean(['chain' => [$this->row(self::EARTH, 0, null), ['id' => 'no'] + $land]])['chain'], 'one row is not valid');
        $this->assertSame([], BorrowedPlaces::clean(['chain' => 'x', 'matches' => [['id' => self::LAND]]])['matches']);
    }

    public function test_the_matches_have_their_level_word(): void
    {
        $got = BorrowedPlaces::clean(['matches' => [['id' => self::LAND, 'name' => 'Marrowford', 'adm_level' => 4, 'level' => 'x', 'within' => 'Lareth']]]);
        $this->assertSame([['id' => self::LAND, 'name' => 'Marrowford', 'adm_level' => 4, 'level' => 'city', 'within' => 'Lareth']], $got['matches']);
    }
}
