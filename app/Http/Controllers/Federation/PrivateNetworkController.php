<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\PrivateNetwork\PrivateNetwork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1112 - a linked box sends one message about the private network. Reached only under federation.signed
 * (pinned). The sender is the box the signature names. The body is read as the raw signed bytes.
 */
class PrivateNetworkController extends Controller
{
    public function receive(Request $request, PrivateNetwork $network): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $network->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status, ['Cache-Control' => 'no-store']);
    }
}
