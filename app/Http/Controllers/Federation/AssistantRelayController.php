<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Assistant\SubkeyRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane subkeys (W-0530) - a trusted node sends one message about a shared model key: a model call
 * under a share, a notice that a share is live or ended, or the release of a share. Reached only
 * under federation.signed (pinned). The sender is the node the signature names. SubkeyRelay makes
 * every other check. No text of a call is stored.
 */
class AssistantRelayController extends Controller
{
    public function __construct(private readonly SubkeyRelay $relay) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->relay->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
