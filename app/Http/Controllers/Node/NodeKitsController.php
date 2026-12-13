<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\NodeKits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** W-0533 - the node operator switches a kit on or off. Everyone else is refused. */
class NodeKitsController extends Controller
{
    public function set(Request $request, NodeKits $kits): JsonResponse
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $data = $request->validate([
            'kit' => ['required', 'string', 'max:40'],
            'on' => ['required', 'boolean'],
        ]);

        try {
            $rows = $kits->set($data['kit'], (bool) $data['on'], (string) $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['kits' => $rows, 'node_kits' => $kits->shared()]);
    }
}
