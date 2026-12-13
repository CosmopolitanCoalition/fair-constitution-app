<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\CommunityReads;
use App\Services\Node\NodeCapability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0550 - the "What runs where" page. For each datastore and feature it says: this box runs
 * it, a node you are linked to runs it, or no node runs it. It also shows the person's
 * communities, read from the node that serves them.
 *
 * Every signed-in person reads the page and the lists. Every route here is a read.
 */
class CapabilityController extends Controller
{
    /** The page. It opens with the map this node already knows. No other node is asked here. */
    public function page(Request $request, NodeCapability $capability): Response
    {
        return Inertia::render('Personal/RunsWhere', [
            'map' => $capability->map($request->user()),
            'is_operator' => (bool) $request->user()->is_operator,
        ]);
    }

    /** The map again. A linked node this box has not heard from yet is asked once what it offers. */
    public function data(Request $request, NodeCapability $capability): JsonResponse
    {
        return response()->json($capability->map($request->user(), true));
    }

    /** The communities of the signed-in person, from this box or from the linked nodes. */
    public function communities(Request $request, CommunityReads $communities): JsonResponse
    {
        return response()->json($communities->forPerson($request->user()));
    }

    /** The public summary of one community, from this box or from one linked node. */
    public function community(Request $request, CommunityReads $communities, string $id): JsonResponse
    {
        $data = $request->validate(['node' => ['nullable', 'uuid']]);

        return response()->json($communities->summaryFor($request->user(), $id, $data['node'] ?? null));
    }
}
