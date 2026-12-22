<?php

namespace App\Http\Controllers\Broadcast;

use App\Http\Controllers\Controller;
use App\Services\Broadcast\Repeaters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Work row W-0544: the repeater part of the page /broadcasts/send. A person chooses the box their
 * streams go through. The owner of this box lets another box send through it, and takes that back.
 */
class RepeatersController extends Controller
{
    public function __construct(private readonly Repeaters $repeaters) {}

    public function choose(Request $r): JsonResponse
    {
        $d = $r->validate(['repeater' => ['nullable', 'uuid']]);

        return $this->answer($r, $this->repeaters->choose((string) $r->user()->id, $d['repeater'] ?? null));
    }

    public function permit(Request $r): JsonResponse
    {
        $d = $r->validate(['box' => ['required', 'uuid'], 'places' => ['required', 'integer', 'between:1,'.Repeaters::MAX_PLACES], 'streams' => ['required', 'integer', 'between:1,'.Repeaters::MAX_STREAMS]]);

        return $this->answer($r, $this->repeaters->permit($r->user(), $d['box'], (int) $d['places'], (int) $d['streams']));
    }

    public function withdraw(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->repeaters->withdraw($r->user(), $id));
    }

    private function answer(Request $r, ?string $problem): JsonResponse
    {
        return $problem !== null ? response()->json(['message' => $problem], 422) : response()->json(['repeaters' => $this->repeaters->view($r->user())]);
    }
}
