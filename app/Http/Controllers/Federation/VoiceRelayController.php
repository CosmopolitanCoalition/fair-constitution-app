<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Satellite\VoiceRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane satellite-node (W-0726): a satellite node of the same person sends a spoken request, or
 * asks for the speech of an answer. Reached only under federation.signed. The service checks the
 * own-box link and the grant to call the person's assistant.
 */
class VoiceRelayController extends Controller
{
    /** The deepest body this route reads. */
    private const DEPTH = 6;

    public function __construct(private readonly VoiceRelay $relay) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true, self::DEPTH);
        if (! is_array($body)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $this->relay->receive($peer, $body);

        return response()->json($answer, $status);
    }
}
