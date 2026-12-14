<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Household\HouseholdAcross;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0618 - a trusted node delivers one household message: a proposal for a member of this node,
 * that member's answer, or the result of a proposal. Reached only under federation.signed
 * (pinned). The sender is the node the signature names. The signature and the signed bytes are
 * passed on so an answer is kept with the proof of the node it came from.
 */
class HouseholdVoteController extends Controller
{
    public function __construct(private readonly HouseholdAcross $across) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $raw = (string) $request->getContent();
        $body = json_decode($raw, true);
        $signed = [
            'signature' => (string) $request->header('X-Federation-Signature'),
            'timestamp' => (string) $request->header('X-Federation-Timestamp'),
            'raw' => mb_substr($raw, 0, 4000),
        ];
        [$status, $answer] = $this->across->receive($peer, is_array($body) ? $body : [], $signed);

        return response()->json($answer, $status);
    }
}
