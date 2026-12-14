<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Economy\Mesh\SharedLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane shared-economy (W-0704): a linked node sends one transfer message (POST), or reads the
 * entries this node shares with it and the balance of this node's account in one of them (GET).
 * Reached only under federation.signed (pinned). The sender is the node the signature names.
 * The service checks the link, the consent grant, and the account rules of this node.
 */
class SharedLedgerController extends Controller
{
    public function __construct(private readonly SharedLedger $ledger) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true, 8);
        [$status, $answer] = $this->ledger->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }

    public function read(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        [$status, $answer] = $this->ledger->read($peer, $request->query());

        return response()->json($answer, $status);
    }
}
