<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Workouts\SpokenWorkout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Work row W-0629 - the room voice loop asks whether the owner of its voice key has a live workout.
 * While one runs the loop hears "done", "next" and "pause" without the wake word and sends them
 * as words without the wake word. With no live workout the loop sends nothing. The answer is one
 * yes or no. Reading changes nothing and names no exercise.
 */
class WorkoutVoiceApiController extends Controller
{
    public function show(Request $request, SpokenWorkout $spoken): JsonResponse
    {
        $live = (bool) rescue(fn () => $spoken->live((string) $request->user()->id), false, false);

        return response()->json(['live' => $live])->header('Cache-Control', 'no-store');
    }
}
