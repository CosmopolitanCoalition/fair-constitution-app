<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Broadcast\Cohosts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Work row W-0545, between two boxes: a person of another box asks to broadcast a room of this box,
 * starts, keeps or ends that broadcast, or the box of the room sends the decision of the host.
 * Reached only under federation.signed. The service reads only the requests of the box the signature names.
 */
class CohostController extends Controller
{
    /** The deepest body this route reads. */
    private const DEPTH = 4;

    public function __construct(private readonly Cohosts $cohosts) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true, self::DEPTH);
        if (! is_array($body)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $this->cohosts->receive($peer, $body);

        return response()->json($answer, $status);
    }
}
