<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Mesh\CarriedFilings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane node-block-receipts (W-0695) - POST /api/federation/filing-answer. A linked node answers a
 * filing this node carried to it: accepted or refused. The pinned signature middleware has checked
 * the signature, the link, the block and the size. CarriedFilings checks that the answer comes
 * from the node the filing went to and names a reference this node gave. The same answer twice
 * changes nothing.
 */
class FilingAnswerController extends Controller
{
    public function receive(Request $request, CarriedFilings $filings): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        // Read the signed bytes, as the other peer routes do.
        $body = json_decode((string) $request->getContent(), true);
        if (! is_array($body)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $filings->receiveAnswer($peer, $body);

        return response()->json($answer, $status);
    }
}
