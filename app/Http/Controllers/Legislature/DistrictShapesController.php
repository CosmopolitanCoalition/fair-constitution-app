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
        $parent = (string) $request->query('parent', '');
        if (! preg_match(self::UUID, $parent)) {
            return response(json_encode(['error' => __('A parent place is required.')]), 422, ['Content-Type' => 'application/json']);
        }

        $default = max(1, (int) config('district_pages.shape_page_size', 200));
        $max     = max($default, (int) config('district_pages.shape_page_max', 500));
        $size    = min($max, max(1, (int) $request->query('size', $default)));
        $page    = max(0, (int) $request->query('page', 0));
        $zoom    = max(0, min(22, (int) $request->query('zoom', 6)));

        $bbox = null;
        $raw = (string) $request->query('bbox', '');
        if ($raw !== '') {
            $parts = array_map('trim', explode(',', $raw));
            if (count($parts) === 4 && count(array_filter($parts, 'is_numeric')) === 4) {
                $bbox = array_map('floatval', $parts);
            }
        }

        $result = DistrictShapes::page($parent, $zoom, $page, $size, $bbox);

        return response($result['json'], 200, [
            'Content-Type'  => 'application/json',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
