<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\PrivateNetwork\MeetingPoint;
use App\Services\Sites\SiteHosts;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * W-1037 - the question the TLS front of a public box asks before it gets a certificate for a
 * host name it has not served before (docker/caddy/Caddyfile, on_demand_tls).
 *
 * The answer is 200 only for a host name that a site serves on this box (a verified host name,
 * or a name under a verified whole-domain entry) or a verified own domain, or for the name of the
 * meeting point while this box is one (W-1112). Every other name gets
 * 404, so nobody can make the box ask a certificate authority for a name it does not serve.
 *
 * The TLS front calls this address inside the box network, with no forwarding header. A request
 * that came through a proxy or the tunnel carries one and gets 404: the answer is for the box only.
 */
class TlsAskController extends Controller
{
    public function ask(Request $request, SiteHosts $hosts, MeetingPoint $meeting): Response
    {
        $inside = $request->headers->get('X-Forwarded-For') === null && $request->headers->get('Cf-Connecting-Ip') === null;
        $domain = (string) $request->query('domain', '');
        $allowed = $inside && ($hosts->certificateAllowed($domain) || $meeting->certificateAllowed($domain));

        return response('', $allowed ? 200 : 404, ['Cache-Control' => 'no-store']);
    }
}
