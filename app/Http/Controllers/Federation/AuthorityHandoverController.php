<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Federation\Handover\HandoverWire;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0690 - a trusted node delivers one handover message: a request for a place, a refusal, the
 * transfer of a place with its sealed election keys, or an undo. Reached only under
 * federation.signed (pinned). The sender is the node the signature names.
 */
class AuthorityHandoverController extends Controller
{
    public function __construct(private readonly HandoverWire $wire) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->wire->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
