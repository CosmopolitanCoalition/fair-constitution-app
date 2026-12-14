<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\ProfileCard\ContactExchange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane profile-card (W-0679) - a trusted node delivers one contact exchange message: a request,
 * an approval with sealed handles, a new set of handles, a decline or an end. Reached only under
 * federation.signed (pinned). The sender is the node the signature names.
 */
class ContactExchangeController extends Controller
{
    public function __construct(private readonly ContactExchange $exchange) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true, 16);
        [$status, $answer] = $this->exchange->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
