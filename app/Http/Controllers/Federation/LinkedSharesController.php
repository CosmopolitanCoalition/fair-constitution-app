<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Mesh\LinkedShareServe;
use App\Services\Mesh\LinkedShareWire;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane linked-shares (W-0617): a linked node asks what this node shares under one join link, or
 * asks for the bytes of one shared file. Reached only under federation.signed (pinned), and only
 * with GET. Nothing is written. The asking node is the node the signature names. Each answer is
 * checked at this moment against the link, the consent ledger and the audience rule of each item
 * (GrantedRead), signed by this node, and sealed for the asking node.
 */
class LinkedSharesController extends Controller
{
    public function __construct(private readonly LinkedShareServe $serve) {}

    public function read(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $link = $request->query('link');
        $nonce = $request->query('nonce');
        if (! LinkedShareServe::isId($link) || ! LinkedShareWire::nonceOk($nonce)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $this->serve->answer($peer, strtolower((string) $link), (string) $nonce);

        return response()->json($answer, $status);
    }

    public function file(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $link = $request->query('link');
        $id = $request->query('id');
        $nonce = $request->query('nonce');
        if (! LinkedShareServe::isId($link) || ! LinkedShareServe::isId($id) || ! LinkedShareWire::nonceOk($nonce)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $this->serve->answerFile($peer, strtolower((string) $link), strtolower((string) $id), (string) $nonce);

        return response()->json($answer, $status);
    }
}
