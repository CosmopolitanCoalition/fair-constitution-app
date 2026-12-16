<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\BaselineFetch;
use App\Services\Node\MapSourceCopy;
use App\Services\Node\MapSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0610 - the map data section of the "What runs where" page. It shows where the map data of
 * this box comes from, in order: this box, a linked node, the official public sources.
 *
 * Every signed-in person reads the state. Only the node operator asks for a copy or stops one.
 * Nothing here starts a map-data run by itself.
 */
class MapSourcesController extends Controller
{
    /** The state of the three sources and the latest copies. No other node is asked here. */
    public function data(Request $request, MapSources $sources): JsonResponse
    {
        return response()->json($sources->state($request->user()));
    }

    /** The linked nodes, each asked once whether it holds the map data. */
    public function linked(Request $request, MapSources $sources): JsonResponse
    {
        return response()->json(['nodes' => $sources->linked($request->user())]);
    }

    /** The operator asks for a copy of the map from one linked node. */
    public function copy(Request $request, MapSourceCopy $copy): JsonResponse
    {
        $data = $request->validate(['server_id' => ['required', 'uuid']]);
        $result = $copy->request($request->user(), $data['server_id']);

        return response()->json($result, $this->status($result));
    }

    /** The operator stops a running copy. */
    public function stop(Request $request, MapSourceCopy $copy, string $id): JsonResponse
    {
        $result = $copy->stop($request->user(), $id);

        return response()->json($result, $this->status($result));
    }

    /**
     * W-0794: the operator starts a fetch of the map baseline files from one linked node. When
     * the node names another node that holds the files, the fetch comes from that node if this
     * box is linked to it. Otherwise the answer says to link to that node first.
     */
    public function baselineStart(Request $request, BaselineFetch $fetch): JsonResponse
    {
        // No node is needed when the files are here already: the load starts again from them.
        $data = $request->validate(['server_id' => ['nullable', 'uuid']]);
        $result = $fetch->start($request->user(), (string) ($data['server_id'] ?? ''));

        return response()->json($result, $this->status($result));
    }

    /** W-0794: the operator stops the fetch or the load. An escape hatch: it works in every state. */
    public function baselineStop(Request $request, BaselineFetch $fetch): JsonResponse
    {
        $result = $fetch->stop($request->user());

        return response()->json($result, $this->status($result));
    }

    /** @param array{ok: bool, reason: string|null} $result */
    private function status(array $result): int
    {
        if ($result['ok']) {
            return 200;
        }

        return match ($result['reason']) {
            'not_operator' => 403,
            'not_found' => 404,
            'not_ready' => 503,
            'busy', 'already_here', 'not_running', 'link_first' => 409,
            'silent', 'list_failed' => 502,
            default => 422,
        };
    }
}
