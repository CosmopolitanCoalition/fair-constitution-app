<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Broadcast\Repeaters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Work row W-0544: another box gives or takes back the permission to send streams through it, or a
 * permitted box starts, keeps or stops one stream here. Reached only under federation.signed. The
 * service checks the permission of the box the signature names.
 */
class RepeaterController extends Controller
{
    /** The deepest body this route reads. */
    private const DEPTH = 4;

    public function __construct(private readonly Repeaters $repeaters) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true, self::DEPTH);
        if (! is_array($body)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $this->repeaters->receive($peer, $body);

        return response()->json($answer, $status);
    }
}
