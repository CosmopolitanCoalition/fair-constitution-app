<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Federation\Copy\MeshCopyStore;
use App\Services\Mesh\MeshResync;
use App\Services\Mesh\MeshSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Work rows W-0996 and W-0998 - a trusted node delivers one message of the mesh rulings of
 * 2026-12-19, night: a chunk of the copy of its community rows, a message about a mesh setting,
 * or the first step of a resync. Reached only under federation.signed (pinned). The sender is
 * the node the signature names.
 */
class MeshWireController extends Controller
{
    public function copy(Request $request, MeshCopyStore $store): JsonResponse
    {
        return $this->answer($store->receive($this->peer($request), $this->body($request)));
    }

    public function setting(Request $request, MeshSettings $settings): JsonResponse
    {
        return $this->answer($settings->receive($this->peer($request), $this->body($request)));
    }

    public function resync(Request $request, MeshResync $resync): JsonResponse
    {
        return $this->answer($resync->receive($this->peer($request), $this->body($request)));
    }

    private function peer(Request $request): FederationPeer
    {
        return $request->attributes->get('peer');
    }

    private function body(Request $request): array
    {
        $body = json_decode((string) $request->getContent(), true);

        return is_array($body) ? $body : [];
    }

    /** @param array{0: int, 1: array<string, mixed>} $answer */
    private function answer(array $answer): JsonResponse
    {
        return response()->json($answer[1], $answer[0]);
    }
}
