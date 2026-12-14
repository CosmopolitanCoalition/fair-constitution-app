<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Node\AddressNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0613 - a trusted node posts its signed reach document after its outside address changed.
 * Reached only under federation.signed (pinned). The sender is the node the request signature
 * names. The document carries its own signature, which is checked with the same pinned key.
 */
class ReachNoticeController extends Controller
{
    public function __construct(private readonly AddressNotice $notice) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->notice->receive($peer, $body);

        return response()->json($answer, $status);
    }
}
