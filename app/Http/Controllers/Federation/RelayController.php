<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Node\RelayPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0499 - a trusted box delivers one relay message: it asks for a relay over an approved link,
 * or it says that a relay ended. Reached only under federation.signed (pinned). The sender is
 * the box the signature names. The body is read as the raw signed bytes.
 */
class RelayController extends Controller
{
    public function __construct(private readonly RelayPlan $relays) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->relays->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
