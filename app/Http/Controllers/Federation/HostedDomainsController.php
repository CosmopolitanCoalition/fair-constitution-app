<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Credentials\DomainHosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0498 - a linked box asks which own domains this box granted to it. The answer holds the
 * verified domains with an active grant to the asking box, and the CNAME record of each. It
 * holds no key and no certificate: the asking box makes its own key and gets its own
 * certificate. Reached only by a linked box (federation.signed).
 */
class HostedDomainsController extends Controller
{
    public function list(Request $request, DomainHosting $hosting): JsonResponse
    {
        /** @var FederationPeer $from */
        $from = $request->attributes->get('peer');

        return response()->json(['domains' => $hosting->hostedFor((string) $from->server_id)]);
    }
}
