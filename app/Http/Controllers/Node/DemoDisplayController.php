<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Support\DemoDisplayMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0828 - the node operator turns the display-only community demo on or off.
 * Everyone else is refused. Turning it on is refused while a real government stands.
 * The switch writes no audit row and no civic record.
 */
class DemoDisplayController extends Controller
{
    public function set(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $data = $request->validate(['on' => ['required', 'boolean']]);

        $result = DemoDisplayMode::set((bool) $data['on'], (string) $request->user()->id);
        if (! $result['ok']) {
            return response()->json(['message' => $result['error'], 'demoDisplay' => DemoDisplayMode::shared('/node')], 422);
        }

        return response()->json(['demoDisplay' => DemoDisplayMode::shared('/node')]);
    }
}
