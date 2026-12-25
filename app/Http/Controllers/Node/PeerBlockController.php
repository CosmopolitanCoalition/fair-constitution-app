<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Auth\TwoFactor;
use App\Services\Mesh\MeshHealth;
use App\Services\Mesh\PeerBlocks;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Lane node-block-receipts (W-0691) - Block and Unblock on the row of a linked node on the mesh
 * health page. Only the node operator presses them, and only after giving the password again and,
 * when it is on, a code of the second factor. Unblock opens the approval an operator gives to a
 * new key for a known node; the block ends when that approval is given on the links page.
 */
class PeerBlockController extends Controller
{
    public function __construct(private readonly MeshHealth $health, private readonly PeerBlocks $blocks) {}

    public function block(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['reason' => 'required|string|max:300', 'password' => 'required|string|max:200', 'code' => 'nullable|string|max:20']);
        $server = $this->confirmed($r, $id, $d);
        $why = $this->blocks->block($r->user(), $server, $d['reason']);
        abort_if($why !== null, 422, (string) $why);

        return response()->json(['done' => 'blocked'] + $this->health->view(true, $r->user()));
    }

    public function unblock(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['password' => 'required|string|max:200', 'code' => 'nullable|string|max:20']);
        $server = $this->confirmed($r, $id, $d);
        $why = $this->blocks->askUnblock($r->user(), $server);
        abort_if($why !== null, 422, (string) $why);

        return response()->json(['done' => 'unblock_asked'] + $this->health->view(true, $r->user()));
    }

    /** The operator check, the password and the second factor again. Returns the server id of the node. */
    private function confirmed(Request $r, string $id, array $d): string
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this box can do this.'));
        abort_unless(Hash::check((string) $d['password'], (string) $r->user()->password), 422, __('Password is not correct.'));
        app(TwoFactor::class)->demand((string) $r->user()->id, $d['code'] ?? null);
        $server = $this->health->serverOf($id);
        abort_if($server === null, 404, __('This box was not found.'));

        return $server;
    }
}
