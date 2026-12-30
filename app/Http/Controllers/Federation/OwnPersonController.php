<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\Node\RemoteRead;
use App\Services\Satellite\OwnPerson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A new box of the home asks who its person is (OwnPerson). Reached only under federation.signed. Only a box whose
 * link the owner marked as their own gets an answer. Nothing is written.
 */
class OwnPersonController extends Controller
{
    public function __invoke(Request $request, OwnPerson $own, RemoteRead $remote): JsonResponse
    {
        $d = $request->validate(['nonce' => ['required', 'string', 'regex:/^[A-Za-z0-9]{16,64}$/']]);
        $peer = $request->attributes->get('peer');
        $data = $peer === null ? null : $own->serve((string) $peer->server_id);

        return $data === null
            ? response()->json(['state' => 'not_served'], 404)
            : response()->json($remote->seal(OwnPerson::WHAT, null, $d['nonce'], $data));
    }
}
