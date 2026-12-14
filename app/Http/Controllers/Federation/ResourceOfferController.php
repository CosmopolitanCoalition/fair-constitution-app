<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Node\ResourceOfferWire;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0506 - a trusted node delivers one resource offer message: an offer, the answer to an
 * offer, a withdrawal or an end. Reached only under federation.signed (pinned). The sender is
 * the node the signature names.
 */
class ResourceOfferController extends Controller
{
    public function __construct(private readonly ResourceOfferWire $wire) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->wire->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
