<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Services\Rooms\MeetingState;
use App\Support\GuestCallSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Work row W-1119, lane 2: the state of the running parts of a meeting, for the control bar of a call.
 * Every rule is in App\Services\Rooms\MeetingState and the owners it names.
 *
 *   GET  /rooms/meeting?room=&jurisdiction_id=   each part: on or off, who turned it on, may this person change it
 *   POST /rooms/meeting                          { room, item, on, reason? } turns one part on or off
 *   GET  /guest-call/meeting                     the signs for a call guest, from the one seat of the session
 */
class MeetingStateController extends Controller
{
    public function __construct(private readonly MeetingState $meeting) {}

    public function show(Request $request): JsonResponse
    {
        $place = $this->place($request);
        abort_unless($this->meeting->mayRead($request->user(), $place), 403, __('You are not in this room.'));

        return response()->json($this->meeting->view($request->user(), $place));
    }

    public function turn(Request $request): JsonResponse
    {
        $d = $request->validate([
            'item' => ['required', Rule::in(MeetingState::KEYS)], 'on' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:'.\App\Services\Transcripts\MeetingTranscripts::REASON_MAX],
        ]);
        $place = $this->place($request);
        abort_unless($this->meeting->mayRead($request->user(), $place), 403, __('You are not in this room.'));
        try {
            $this->meeting->turn($request->user(), $place, $d['item'], (bool) $d['on'], $d['reason'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($this->meeting->view($request->user(), $place));
    }

    public function guest(Request $request): JsonResponse
    {
        $seat = GuestCallSession::seat($request);
        abort_if($seat === null || ! $seat->isLive(), 404, __('This call has ended.'));

        return response()->json($this->meeting->forGuest($seat));
    }

    /** @return array{room: string, jurisdiction_id: ?string, ref: ?array<string, mixed>} */
    private function place(Request $request): array
    {
        $d = $request->validate(['room' => ['required', 'string', 'max:255'], 'jurisdiction_id' => ['nullable', 'uuid']]);

        return $this->meeting->place($d['room'], $d['jurisdiction_id'] ?? null);
    }
}
