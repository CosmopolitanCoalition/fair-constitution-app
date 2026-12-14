<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\Node\CommunityReads;
use App\Services\Node\MapSources;
use App\Services\Node\NodeCapability;
use App\Services\Node\RemoteRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * W-0550 - a trusted node reads one public thing from this node: the list of the communities
 * this node hosts, or the public summary of one of them. Reached only under federation.signed
 * (pinned), and only with GET. Nothing is written.
 *
 * This node answers only for a datastore it serves (NodeCapability). The answer holds public
 * facts, and this node signs it so the asking node can check where it came from.
 */
class NodeReadController extends Controller
{
    public function read(Request $request, NodeCapability $capability, CommunityReads $communities, RemoteRead $remote): JsonResponse
    {
        // A query value can arrive as a list (what[]=x). Only a text is read, so a list is refused below.
        $what = $request->query('what');
        $what = is_string($what) ? $what : '';
        $nonce = $request->query('nonce');
        $nonce = is_string($nonce) ? $nonce : '';
        $id = $request->query('id');
        $id = is_string($id) && $id !== '' ? $id : null;

        if (! isset(RemoteRead::KINDS[$what])
            || preg_match('/^[A-Za-z0-9]{16,64}$/', $nonce) !== 1
            || ($id !== null && ! Str::isUuid($id))) {
            return response()->json(['state' => 'invalid'], 422);
        }
        if (! $capability->servedHere(RemoteRead::KINDS[$what])) {
            return response()->json(['state' => 'not_served'], 404);
        }

        // map-sources lane (W-0610): the map data answer comes from MapSources. Every other kind is a community read.
        $data = $what === 'map_data' ? app(MapSources::class)->serve() : $communities->serve($what, $id);
        if ($data === null) {
            return response()->json(['state' => 'not_found'], 404);
        }

        return response()->json($remote->seal($what, $id, $nonce, $data));
    }
}
