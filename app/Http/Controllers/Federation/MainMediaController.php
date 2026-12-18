<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Satellite\MainMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane main-media: a helper box of the same person lists a folder of the person's media library,
 * or asks for a short-lived address of one file. Reached only under federation.signed. The service
 * checks the own-box link and the grant to read the media library.
 */
class MainMediaController extends Controller
{
    /** The deepest body this route reads. */
    private const DEPTH = 4;

    public function __construct(private readonly MainMedia $media) {}

    public function receive(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true, self::DEPTH);
        if (! is_array($body)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $answer] = $this->media->receive($peer, $body);

        return response()->json($answer, $status);
    }
}
