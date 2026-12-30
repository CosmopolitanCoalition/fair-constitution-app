<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\FirstStart\BorrowedPlaces;
use App\Services\Node\RemoteRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A trusted box with no map data asks this one for a place (BorrowedPlaces). Reached only under federation.signed.
 * Nothing is written, and a point is not kept.
 */
class PlacesController extends Controller
{
    public function __invoke(Request $request, BorrowedPlaces $places, RemoteRead $remote): JsonResponse
    {
        $d = $request->validate([
            'nonce' => ['required', 'string', 'regex:/^[A-Za-z0-9]{16,64}$/'],
            'q' => ['sometimes', 'string', 'min:2', 'max:200', 'required_without_all:id,lat'],
            'id' => ['sometimes', 'uuid'],
            'lat' => ['sometimes', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['sometimes', 'numeric', 'between:-180,180', 'required_with:lat'],
        ]);
        $data = $places->serve($d);

        return $data === null
            ? response()->json(['state' => 'not_served'], 404)
            : response()->json($remote->seal(BorrowedPlaces::WHAT, null, $d['nonce'], $data));
    }
}
