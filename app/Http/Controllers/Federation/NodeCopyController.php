<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\NodeCare\NodeCopyHolder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane node-watch-copies (W-0668) - a trusted node delivers one copy message: the start of a copy,
 * a sealed chunk, the end of a copy, a request to read a chunk back, or a delete. Reached only under
 * federation.signed. The sender is the node the signature names.
 */
class NodeCopyController extends Controller
{
    public function __construct(private readonly NodeCopyHolder $holder) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->holder->receive(
            (string) $peer->server_id,
            mb_substr((string) ($peer->name ?: $peer->url ?: $peer->server_id), 0, 160),
            is_array($body) ? $body : [],
        );

        return response()->json($answer, $status);
    }
}
