<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Node\BoxResolver;
use App\Services\Node\ReachDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W-0500 - where to reach this node, and which boxes a person can use.
 *
 * The well-known document is public and signed. The page and its lists need a signed-in person.
 * Every signed-in person reads the page. Only the node operator names this box in the tree.
 */
class ReachController extends Controller
{
    /**
     * GET /.well-known/cga-reach - the signed document. A node with federation switched off
     * answers 404, the same as a node that has no such page.
     */
    public function wellKnown(ReachDocument $reach, InstanceIdentityService $identity): JsonResponse
    {
        try {
            $enabled = $identity->isEnabled();
            // The signed document is kept until one of its inputs changes.
            $envelope = $enabled ? $reach->cachedEnvelope() : null;
        } catch (\Throwable) {
            $envelope = null;
        }
        abort_if($envelope === null, 404);

        // Any page may read this public document, so a client can time how fast each box answers.
        return response()->json($envelope)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Cache-Control', 'public, max-age=300');
    }

    /** The "This boxes" page. */
    public function page(Request $request, ReachDocument $reach): Response
    {
        return Inertia::render('Personal/Boxes', [
            'this_box' => ['server_id' => $reach->serverId(), 'name' => $reach->treeName()],
            'can_name' => (bool) $request->user()->is_operator,
            'stores' => $reach->datastores(),
            'well_known_path' => ReachDocument::WELL_KNOWN_PATH,
        ]);
    }

    /** The boxes of the signed-in person, nearest first. The browser keeps this list. */
    public function list(Request $request, BoxResolver $resolver): JsonResponse
    {
        $data = $request->validate(['store' => ['nullable', 'string', 'regex:/^[a-z0-9_]{1,40}$/']]);

        return response()->json($resolver->forPerson($request->user(), $data['store'] ?? null));
    }

    /** The boxes for any address text, nearest first. */
    public function find(Request $request, BoxResolver $resolver): JsonResponse
    {
        $data = $request->validate([
            'address' => ['required', 'string', 'max:320'],
            'store' => ['nullable', 'string', 'regex:/^[a-z0-9_]{1,40}$/'],
        ]);

        try {
            return response()->json($resolver->resolve($data['address'], $data['store'] ?? null));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** The node operator sets the name of this box in the tree. Everyone else is refused. */
    public function name(Request $request, ReachDocument $reach): JsonResponse
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:255']]);

        try {
            $name = $reach->setTreeName($data['name'] ?? null, (string) $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['this_box' => ['server_id' => $reach->serverId(), 'name' => $name]]);
    }
}
