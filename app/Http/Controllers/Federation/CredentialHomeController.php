<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Credentials\Homes\CredentialHomeReceiver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane credential-homes (W-0681) - a trusted node delivers one message about the homes of a
 * person's credentials. Reached only under federation.signed (pinned). The sender is the node the
 * signature names.
 */
class CredentialHomeController extends Controller
{
    public function __construct(private readonly CredentialHomeReceiver $receiver) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->receiver->receive($peer, is_array($body) ? $body : [], $request->path());

        return response()->json($answer, $status);
    }
}
