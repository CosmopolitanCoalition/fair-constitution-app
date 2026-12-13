<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Replication\ReplicationHolder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0505 - a trusted box delivers one replication message: a sealed part to hold, a proof
 * question, a request to read a part back, a request to delete parts, or a revoke. Reached only
 * under federation.signed. The sender is the box the signature names.
 */
class ReplicationController extends Controller
{
    public function __construct(private readonly ReplicationHolder $holder) {}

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
