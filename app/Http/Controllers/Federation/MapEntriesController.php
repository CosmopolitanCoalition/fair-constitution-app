<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Atlas\MapExchange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1116 - a trusted node sends the map entries its owners opened to linked nodes, and says which
 * ones are gone. Reached only under federation.signed (pinned). The sender is the node the signature
 * names, so a node writes and removes its own entries only.
 */
class MapEntriesController extends Controller
{
    public function __construct(private readonly MapExchange $exchange) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true, 16);
        [$status, $answer] = $this->exchange->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
