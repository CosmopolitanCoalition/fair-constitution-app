<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Voice\SpeechAccuracy;
use Illuminate\Http\JsonResponse;

/** W-0551 - the newest speech accuracy measurement, for the system page. Read only, for any signed-in person. */
class VoiceAccuracyController extends Controller
{
    public function latest(SpeechAccuracy $accuracy): JsonResponse
    {
        return response()->json(['accuracy' => rescue(fn () => $accuracy->latest(), null, false)]);
    }
}
