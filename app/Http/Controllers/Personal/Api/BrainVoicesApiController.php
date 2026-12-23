<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Brain\BrainRoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane brain-voices (W-0732) - a voice display reports the voices installed on it.
 * The key's owner then chooses a voice for each brain of their assistant from these names.
 * Only voice names are sent. Nothing else about the display is kept.
 */
class BrainVoicesApiController extends Controller
{
    public function voices(Request $request, BrainRoster $roster): JsonResponse
    {
        $d = $request->validate(['voices' => 'present|array|max:200', 'voices.*' => 'string|max:120']);
        if (! $roster->ready()) {
            return response()->json(['ok' => false, 'message' => __('This box needs its database update first.')], 503);
        }
        $uid = (string) $request->user()->id;
        $kept = $roster->report($uid, (string) $request->attributes->get('api_key_id', ''), $d['voices']);

        return response()->json(['ok' => true, 'voices' => $kept]);
    }
}
