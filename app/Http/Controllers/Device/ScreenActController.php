<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Services\Devices\ScreenActs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Send to screen (W-0591): a screen asks for its next act.
 *
 * The answer is for the browser session that asks and for nobody else. An act is given once.
 * A paired screen is marked as online by the same call. The assistant drawer calls this after a
 * reply of the "show a page" tool. A room display reads the same act on the poll of its overlay.
 */
class ScreenActController extends Controller
{
    public function take(Request $request, ScreenActs $acts): JsonResponse
    {
        // A node before its database update has no act table. The screen then has nothing to do.
        return response()->json(['act' => rescue(fn () => $acts->next($request), null, false)]);
    }
}
