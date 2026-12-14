<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\Links\NodeConnect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0614 - another node delivers one connect message: a request, a confirmation or a refusal.
 * Reached under federation.signed:tofu, so the signature is checked against the public key in
 * the body. The service then checks that key against the one stored with the request.
 */
class NodeConnectController extends Controller
{
    public function __construct(private readonly NodeConnect $connect) {}

    public function receive(Request $request): JsonResponse
    {
        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = $this->connect->receive((string) $request->header('X-Federation-Server-Id'), is_array($body) ? $body : []);

        return response()->json($answer, $status);
    }
}
