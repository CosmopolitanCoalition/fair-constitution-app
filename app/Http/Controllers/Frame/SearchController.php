<?php

namespace App\Http\Controllers\Frame;

use App\Http\Controllers\Controller;
use App\Services\Search\FrameSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Work row W-0930: the search of the frame. The page /search shows the pages and the items that
 * fit the words in its address (?q=). The search field of the frame reads the same answer as data.
 * A spoken "search for ..." opens this page with the words (ScreenActs::words).
 */
class SearchController extends Controller
{
    public function page(Request $request, FrameSearch $search)
    {
        return Inertia::render('Frame/Search', ['results' => $search->find($request, $request->query('q')), 'min' => FrameSearch::MIN, 'max' => FrameSearch::MAX]);
    }

    public function data(Request $request, FrameSearch $search): JsonResponse
    {
        return response()->json($search->find($request, $request->query('q')));
    }
}
