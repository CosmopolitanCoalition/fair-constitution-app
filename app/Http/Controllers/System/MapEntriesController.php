<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Services\Atlas\MapLayer;
use App\Services\Atlas\MapView;
use App\Services\Atlas\MapViewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * W-1116: the people, organizations and nodes in one view of the Atlas map. Anybody reads it, signed
 * in or not, and each reader gets only what its owners opened to them (MapLayer). The answer is made
 * for one reader, so no cache on the way keeps it.
 */
class MapEntriesController extends Controller
{
    public function index(Request $r, MapLayer $layer): JsonResponse
    {
        $d = $r->validate(['south' => 'required|numeric', 'west' => 'required|numeric', 'north' => 'required|numeric', 'east' => 'required|numeric']);
        $view = MapView::of($d['south'], $d['west'], $d['north'], $d['east']);
        if ($view === null) {
            return response()->json(['message' => __('That is not a part of the map.')], 422);
        }
        $viewer = Auth::id() === null ? MapViewer::stranger() : MapViewer::person((string) Auth::id());

        return response()->json($layer->read($viewer, $view))->header('Cache-Control', 'private, no-store');
    }
}
