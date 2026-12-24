<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\Federation\NodeRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0824 - a linked box that holds a signed right to one name asks this box, which keeps the DNS key,
 * to change the records of that name. Reached only under federation.signed (pinned). NodeRecords checks the right.
 */
class DnsRecordsController extends Controller
{
    public function receive(Request $request, NodeRecords $records): JsonResponse
    {
        // Raw bytes: the signed text must not be changed by the input filters.
        $body = json_decode((string) $request->getContent(), true);
        [$status, $answer] = is_array($body) ? $records->serve($body) : [422, ['error' => 'malformed']];

        return response()->json($answer, $status);
    }
}
