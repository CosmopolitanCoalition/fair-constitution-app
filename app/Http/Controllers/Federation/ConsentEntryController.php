<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Consent\ConsentLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0503 - a trusted node delivers one signed entry of the consent ledger: a grant, a change, a
 * withdrawal or a release. Reached only under federation.signed (pinned). The sender is the node
 * the signature names. The ledger then checks the signature of the entry itself.
 */
class ConsentEntryController extends Controller
{
    public function __construct(private readonly ConsentLedger $ledger) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->ledger->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
