<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\NodeMail\Hosted\HostedInboxHost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0508 - one message about hosted inboxes from a linked box. Reached only under
 * federation.signed (pinned). The sender is the box the signature names. The body is read as the
 * raw signed bytes.
 */
class HostedInboxController extends Controller
{
    public function __construct(private readonly HostedInboxHost $host) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->host->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
