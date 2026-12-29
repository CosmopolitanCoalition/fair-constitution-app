<?php

namespace Tests\Unit;

use App\Http\Controllers\LegislatureController;
use PHPUnit\Framework\TestCase;

/**
 * The revealed district layer is kept and served as text lines. A layer of the whole planet is
 * about 19 MB. As PHP objects it needed more memory than one web request may use on a computer
 * with 8 GB (128 MB), and the map of Earth answered with an error.
 *
 * Proves:
 *   · the lines become one valid FeatureCollection with every feature in order
 *   · each district feature gets the color of its district, 0 when the map has none
 *   · an outline feature is passed through unchanged
 *   · the memory of the step stays near twice the size of the layer
 */
class RevealedLayerTextTest extends TestCase
{
    private function districtLine(string $districtId, string $featureId, string $name): string
    {
        return $districtId."\t".'{"type":"Feature","id":"'.$featureId.'","geometry":{"type":"Point","coordinates":[1.5,-2.25]},"properties":{"district_id":"'.$districtId.'","member_name":'.json_encode($name, JSON_UNESCAPED_UNICODE).',"type":"sub_district","color_index":';
    }

    private function outlineLine(string $id): string
    {
        return "\t".'{"type":"Feature","id":"outline_'.$id.'","geometry":{"type":"Point","coordinates":[0,0]},"properties":{"type":"parent_outline","jurisdiction_id":"'.$id.'","depth":1}}';
    }

    public function test_the_lines_become_one_feature_collection_with_the_colors_of_the_districts(): void
    {
        $lines = implode("\n", [
            $this->districtLine('d1', 'j1', "Line\nbreak and\ttab"),
            $this->districtLine('d2', 'j2', 'Żółć'),
            $this->districtLine('d1', 'j3', 'Third'),
            $this->outlineLine('g1'),
        ]);

        $fc = json_decode(LegislatureController::revealedCollection($lines, ['d1' => 4, 'd2' => 6]), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('FeatureCollection', $fc['type']);
        $this->assertSame(['j1', 'j2', 'j3', 'outline_g1'], array_column($fc['features'], 'id'));
        $this->assertSame([4, 6, 4], array_map(fn (array $f): int => $f['properties']['color_index'], array_slice($fc['features'], 0, 3)));
        $this->assertSame("Line\nbreak and\ttab", $fc['features'][0]['properties']['member_name']);
        $this->assertSame('Żółć', $fc['features'][1]['properties']['member_name']);
        $this->assertSame([1.5, -2.25], $fc['features'][0]['geometry']['coordinates']);
        $this->assertArrayNotHasKey('color_index', $fc['features'][3]['properties']);
        $this->assertSame('parent_outline', $fc['features'][3]['properties']['type']);
    }

    public function test_a_district_with_no_color_yet_gets_zero_and_no_lines_give_an_empty_collection(): void
    {
        $fc = json_decode(LegislatureController::revealedCollection($this->districtLine('d9', 'j9', 'Nine'), []), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $fc['features'][0]['properties']['color_index']);

        $this->assertSame('{"type":"FeatureCollection","features":[]}', LegislatureController::revealedCollection('', ['d1' => 1]));
    }

    public function test_the_memory_of_the_step_stays_near_twice_the_size_of_the_layer(): void
    {
        $one = $this->districtLine('d1', 'j1', str_repeat('n', 900));
        $lines = implode("\n", array_fill(0, 8000, $one)); // about 8 MB
        $size = strlen($lines);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $out = LegislatureController::revealedCollection($lines, ['d1' => 3]);
        $grown = memory_get_peak_usage() - $before;

        $this->assertGreaterThan($size, strlen($out));
        $this->assertLessThan(2.5 * $size, $grown, 'the step used '.round($grown / $size, 2).' times the size of the layer');
    }
}
