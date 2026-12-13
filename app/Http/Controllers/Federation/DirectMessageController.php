<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Messages\DirectMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0546 - a trusted node delivers one message for a person of this node. Reached only under
 * federation.signed (pinned). The sender is the node the signature names. The message is kept
 * only when the person stands on a link with that node that allows messages.
 */
class DirectMessageController extends Controller
{
    public function __construct(private readonly DirectMessages $messages) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->messages->receive((string) $peer->server_id, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
