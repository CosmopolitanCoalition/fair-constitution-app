<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Admin\Code\CodeOffers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1111 - a trusted node delivers one code offer message: the offer of a change that joined there,
 * or the answer to an offer of this node. Reached only under federation.signed (pinned). The sender
 * is the node the signature names. The message is data: it changes no code and starts no program.
 */
class CodeOfferController extends Controller
{
    public function __construct(private readonly CodeOffers $offers) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->offers->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
