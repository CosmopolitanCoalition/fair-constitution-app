<?php

namespace App\Http\Controllers\Broadcast;

use App\Http\Controllers\Controller;
use App\Services\Broadcast\Cohosts;
use App\Services\Matrix\MatrixPostingGateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Work row W-0545, between two boxes. A person asks the host of a room on another box, or takes the
 * question back. The host of a room of this box allows or refuses a person of another box, and ends
 * that person's broadcast.
 */
class CohostsController extends Controller
{
    public function __construct(private readonly Cohosts $cohosts) {}

    /** The page where a person asks for a room on another box, and opens the room after the yes of its host. */
    public function page(Request $r, MatrixPostingGateService $gate, ?string $id = null): \Inertia\Response
    {
        return Inertia::render('Personal/AwayRooms', ['requests' => $this->cohosts->requests($r->user()), 'currentId' => $id,
            'myMxid' => $gate->matrixUserId($r->user()), 'myUserId' => (string) $r->user()->getKey()]);
    }

    /** The person's own questions and their answers. */
    public function mine(Request $r): JsonResponse
    {
        return response()->json(['requests' => $this->cohosts->requests($r->user())]);
    }

    /** A pass for the call of the room on the other box, for a person its host allowed. */
    public function pass(Request $r, string $id): JsonResponse
    {
        $out = $this->cohosts->pass($r->user(), $id);

        return isset($out['error'])
            ? response()->json(['error' => $out['error'] === 'refused' ? 'room_not_accessible' : 'voice_unavailable'], $out['error'] === 'refused' ? 403 : 503)
            : response()->json($out);
    }

    public function ask(Request $r): JsonResponse
    {
        // The room id, or the address of the page of the room on its box.
        $d = $r->validate(['room' => ['required', 'string', 'max:500']]);
        $out = $this->cohosts->ask($r->user(), $d['room']);

        return isset($out['error']) ? response()->json(['message' => $out['error']], 422) : response()->json($out);
    }

    public function withdraw(Request $r, string $id): JsonResponse
    {
        abort_unless($this->cohosts->withdraw($r->user(), $id), 404);

        return response()->json(['ok' => true]);
    }

    public function allow(Request $r, string $id): JsonResponse
    {
        abort_unless($this->cohosts->decide($r->user(), $id, true), 404);

        return response()->json(['ok' => true]);
    }

    public function refuse(Request $r, string $id): JsonResponse
    {
        abort_unless($this->cohosts->decide($r->user(), $id, false), 404);

        return response()->json(['ok' => true]);
    }

    public function end(Request $r, string $id): JsonResponse
    {
        abort_unless($this->cohosts->end($r->user(), $id), 404);

        return response()->json(['ok' => true]);
    }
}
