<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Setup flow wave V1: the state of each setup step for the Finish setting up card (W-0774).
 *   GET  /api/setup/steps               the stages and the state of each step
 *   POST /api/setup/steps/{step}/state  mark a step skipped or parked
 * Stub of the foundation. The progress lane replaces it.
 */
class SetupStepsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['built' => false, 'stages' => []]);
    }

    public function mark(Request $request, string $step): JsonResponse
    {
        abort(404);
    }
}
