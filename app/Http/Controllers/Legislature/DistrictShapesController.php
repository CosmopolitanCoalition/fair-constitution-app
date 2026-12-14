<?php

namespace App\Http\Controllers\Legislature;

use App\Http\Controllers\Controller;
use App\Support\DistrictShapes;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /api/district-shapes?parent=<id>&zoom=<z>&page=<n>[&size=<n>][&bbox=w,s,e,n]
 *
 * One page of a parent's child shapes for the districts map page (lane districts-read,
 * W-0670). Public, like the children layer it replaces on that page: shapes are read-only
 * map data. The answer carries next_page; the page asks again until next_page is null, so
 * no single answer holds a whole country.
 */
class DistrictShapesController extends Controller
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function page(Request $request): Response
    {
        // A repeated parameter (?parent[]=…) arrives as an array: refuse it, never cast it.
        $parent = $request->query('parent', '');
        if (! is_string($parent) || ! preg_match(self::UUID, $parent)) {
            return response(json_encode(['error' => __('A parent place is required.')]), 422, ['Content-Type' => 'application/json']);
        }

        $default = max(1, (int) config('district_pages.shape_page_size', 200));
        $max     = max($default, (int) config('district_pages.shape_page_max', 500));
        $size    = min($max, max(1, self::intParam($request, 'size', $default)));
        $page    = min(1000000, max(0, self::intParam($request, 'page', 0)));
        $zoom    = max(0, min(22, self::intParam($request, 'zoom', 6)));

        $bbox = null;
        $raw = $request->query('bbox', '');
        if (is_string($raw) && $raw !== '') {
            $parts = array_map('trim', explode(',', $raw));
            if (count($parts) === 4 && count(array_filter($parts, 'is_numeric')) === 4) {
                $bbox = array_map('floatval', $parts);
            }
        }

        $result = DistrictShapes::page($parent, $zoom, $page, $size, $bbox);
        if ($result['failed']) {
            // Places would be missing from this page: answer an error so the map falls back to
            // the one-answer children layer instead of drawing a partial map.
            return response(json_encode(['error' => __('The place shapes could not be prepared. Try again.')]), 503, [
                'Content-Type'  => 'application/json',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response($result['json'], 200, [
            'Content-Type'  => 'application/json',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /** A whole-number query value, or the default when it is missing or not a single value. */
    private static function intParam(Request $request, string $key, int $default): int
    {
        $value = $request->query($key);

        return is_string($value) && is_numeric($value) ? (int) $value : $default;
    }
}
