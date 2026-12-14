<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\NodeCare\NodeWatches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane node-watch-copies (W-0742) - a trusted node delivers one watch message (an ask, a decision,
 * an end, a quiet time), or checks that this node is up. Reached only under federation.signed. The
 * sender is the node the signature names.
 */
class NodeWatchController extends Controller
{
    public function __construct(private readonly NodeWatches $watches) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->watches->receive(
            (string) $peer->server_id,
            mb_substr((string) ($peer->name ?: $peer->url ?: $peer->server_id), 0, 160),
            is_array($body) ? $body : [],
        );

        return response()->json($answer, $status);
    }

    /** The light check. It reads one row and writes the time of the check. */
    public function check(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $wire = $request->query('wire');
        [$status, $answer] = $this->watches->answerCheck((string) $peer->server_id, is_string($wire) ? $wire : '');

        return response()->json($answer, $status);
    }
}
