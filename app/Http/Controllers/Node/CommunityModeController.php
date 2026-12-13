<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Support\CommunityMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * W-0494 - the node operator chooses how the Community kit runs: the simulation or a real community.
 * Everyone else is refused. The choice changes what civic pages show. It deletes nothing.
 */
class CommunityModeController extends Controller
{
    public function set(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $data = $request->validate([
            'mode' => ['required', 'string', 'in:'.CommunityMode::SIMULATION.','.CommunityMode::REAL],
        ]);

        try {
            $state = CommunityMode::set($data['mode'], (string) $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['community' => $state]);
    }
}
