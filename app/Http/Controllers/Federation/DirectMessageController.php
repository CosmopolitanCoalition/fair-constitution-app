<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessageCourier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0546 - a trusted node delivers one message for a person of this node. Reached only under
 * federation.signed (pinned). The sender is the node the signature names. The message is kept
 * only when the person stands on a link with that node that allows messages.
 *
 * Lane messages-across: the same path takes a read mark ("read") and a report ("report") from
 * that node. MessageCourier checks that each one is about a conversation with that node.
 */
class DirectMessageController extends Controller
{
    public function __construct(private readonly DirectMessages $messages, private readonly MessageCourier $courier) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $server = (string) $peer->server_id;
        [$status, $answer] = match ($body['type'] ?? '') {
            'read' => $this->courier->receiveRead($server, $body),
            'report' => $this->courier->receiveReport($server, $body),
            // W-0546: the Matrix name of a person, and the encrypted room made for them.
            'matrix_id', 'matrix_room' => $this->messages->receiveMatrix($server, $body),
            default => $this->messages->receive($server, $body),
        };

        return response()->json($answer, $status);
    }
}
