<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\NodeMail\MailPath;
use App\Services\NodeMail\MailPortTest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0501 - the two mail messages of a linked box: "try my mail port" and "carry my mail". Reached only
 * under federation.signed (pinned). The sender is the box the signature names, never a value in the body.
 */
class MailPathController extends Controller
{
    /** Tries port 25 at the address the request came from, and no other. */
    public function probe(Request $request, MailPortTest $test): JsonResponse
    {
        return response()->json($test->answerFor((string) $request->ip()));
    }

    public function receive(Request $request, MailPath $paths): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');
        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $paths->receive($peer, is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
