<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Board\ContentBoardFeed;
use App\Services\Media\Decks\Decks;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane post-org-join (W-0646 follow-up). Removes a whole deck of a content project with its slides.
 * The page asks the person first and sends "confirm": true. Without it nothing changes.
 */
class DeckRemoveController extends Controller
{
    public function __construct(private readonly Decks $decks) {}

    public function __invoke(Request $r, string $id, string $deck): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['confirm' => ['nullable', 'boolean']]);
        $problem = $this->decks->remove($r->user(), $id, $deck, (bool) ($d['confirm'] ?? false));
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }
        // The open content boards of the people who see the project load again.
        app(ContentBoardFeed::class)->touched($id);

        return response()->json(['removed' => true, 'decks' => $this->decks->listing($r->user(), $id)]);
    }
}
