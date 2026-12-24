<?php

namespace App\Http\Controllers\Broadcast;

use App\Http\Controllers\Controller;
use App\Services\Broadcast\Cohosts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Work row W-0545, between two boxes. A person asks the host of a room on another box, or takes the
 * question back. The host of a room of this box allows or refuses a person of another box, and ends
 * that person's broadcast.
 */
class CohostsController extends Controller
{
    public function __construct(private readonly Cohosts $cohosts) {}

    public function ask(Request $r): JsonResponse
    {
        $d = $r->validate(['room' => ['required', 'string', 'max:255']]);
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
