<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\Reach\PeerPortCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane S2 (wn-reach-check) - a linked node asks this node to try its ports 80 and 443 from outside.
 * Reached only under federation.signed (pinned). This node tries only the address the request came
 * from, only those two ports, and only the open check path. It sends no other data.
 */
class ReachProbeController extends Controller
{
    public function receive(Request $request): JsonResponse
    {
        return response()->json(PeerPortCheck::answerFor((string) $request->ip()));
    }
}
