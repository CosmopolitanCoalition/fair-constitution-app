<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Links\JoinLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0528 - a trusted node delivers one join-link message: a join request, the decision on a
 * request, a withdrawal, or the end of a link. Reached only under federation.signed (pinned).
 * The sender is the node the signature names. The body is read as the raw signed bytes.
 */
class JoinLinkController extends Controller
{
    public function __construct(private readonly JoinLinks $links) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->links->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
