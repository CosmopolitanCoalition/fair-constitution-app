<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Services\Rooms\MeetingState;
use App\Services\Rooms\StreamsIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Work row W-1119, lane 5: the streams of other tools in a call. Every rule is in App\Services\Rooms\StreamsIn.
 *
 *   POST /rooms/streams                { room, name? } makes a send address. The one answer that holds a stream key
 *   POST /rooms/streams/{id}/{act}     act: admit, mute, unmute or end
 *
 * The list of the streams is a part of the state of the meeting (GET /rooms/meeting, key "streams").
 */
class StreamsInController extends Controller
{
    public function __construct(private readonly MeetingState $meeting, private readonly StreamsIn $streams) {}

    public function offer(Request $request): JsonResponse
    {
        $d = $request->validate(['room' => ['required', 'string', 'max:255'], 'name' => ['nullable', 'string', 'max:'.StreamsIn::NAME_MAX]]);
        $place = $this->meeting->place($d['room']);
        abort_unless($this->meeting->mayRead($request->user(), $place), 403, __('You are not in this room.'));
        if ($place['ref'] === null) {
            return response()->json(['error' => __('This room has no host who lets a stream in.')], 422);
        }
        try {
            $made = $this->streams->offer($request->user(), $place['ref'], (string) ($d['name'] ?? ''));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($made + ['server' => StreamsIn::sendTo(), 'port' => (int) config('room_broadcast.rtmp_port', 1935), 'meeting' => $this->meeting->view($request->user(), $place)])
            ->header('Cache-Control', 'no-store');
    }

    public function act(Request $request, string $id, string $act): JsonResponse
    {
        try {
            match ($act) {
                'admit' => $this->streams->admit($request->user(), $id),
                'mute', 'unmute' => $this->streams->mute($request->user(), $id, $act === 'mute'),
                'end' => $this->streams->end($request->user(), $id),
            };
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }
}
