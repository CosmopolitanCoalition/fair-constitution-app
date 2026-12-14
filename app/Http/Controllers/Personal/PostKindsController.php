<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Feed\PostKinds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane post-kinds (W-0751): the live view of the posts page. It lists the room broadcasts that are
 * live now in rooms the person may enter, and the person's own. The other views read /posts/feed.
 */
class PostKindsController extends Controller
{
    public function __construct(private readonly PostKinds $kinds) {}

    public function live(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->kinds->live($r->user())]);
    }
}
