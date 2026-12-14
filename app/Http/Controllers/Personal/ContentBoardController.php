<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Board\ContentBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane content-board (W-0639). The content board: the projects of one owner in columns by stage.
 * Anyone signed in opens the page. A person sees their own board and the boards of the
 * organizations they belong to. The board only reads; the project page makes the changes.
 */
class ContentBoardController extends Controller
{
    public function __construct(private readonly ContentBoard $board) {}

    public function page(Request $r)
    {
        $owner = $this->owner($r);
        $board = $this->board->board($r->user(), $owner) ?? $this->board->board($r->user(), 'me');

        return Inertia::render('Personal/ContentBoard', ['board' => $board, 'owners' => $this->board->owners($r->user())]);
    }

    public function data(Request $r): JsonResponse
    {
        $board = $this->board->board($r->user(), $this->owner($r));
        abort_if($board === null, 404);

        return response()->json(['board' => $board])->header('Cache-Control', 'no-store');
    }

    /** The owner the request names: "me" or the id of an organization. */
    private function owner(Request $r): string
    {
        // An owner that is not a short string is treated as an unknown board, never a redirect.
        $owner = $r->query('owner');

        if ($owner === null || $owner === '') {
            return 'me';
        }

        return is_string($owner) && strlen($owner) <= 40 ? $owner : 'unknown';
    }
}
