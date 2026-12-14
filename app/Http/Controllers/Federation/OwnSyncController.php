<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\OwnSync\OwnSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane home-shares (W-0723): another node of the same person sends the calendar or task items it
 * changed, and gets back the items this node changed. Reached only under federation.signed
 * (pinned). The service checks the person link and the sync grant for the exact store. A refusal
 * answers 403 or 422, which the signature check records for the mesh health page.
 */
class OwnSyncController extends Controller
{
    /** The deepest body this route reads. A deeper body is not valid. */
    private const DEPTH = 8;

    public function __construct(private readonly OwnSync $sync) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true, self::DEPTH);
        if (! is_array($body)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $this->sync->receive($peer, $body);

        return response()->json($answer, $status);
    }
}
