<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\HomeRooms\RoomScreens;
use App\Services\HomeRooms\RoomTurns;
use App\Services\HomeRooms\WakeArbiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The room voice loop and the rooms of a household (room-behaviour lane, W-0562, W-0563).
 *
 *   POST /api/v1/rooms/wake                  the microphone heard the wake word, at this sound level
 *   POST /api/v1/rooms/wake/{report}/decide  does this microphone take the turn
 *   POST /api/v1/rooms/turns/{turn}/answer   the answer, for the screens of the room that took the turn
 *   POST /api/v1/rooms/turns/{turn}/end      the turn ended; the room's sound returns
 *
 * Each call needs the microphone's own voice key. The key's owner is the only person a call acts for.
 * No call carries audio. The answer text is kept in the cache for two minutes for the room's screens.
 */
class RoomVoiceApiController extends Controller
{
    public function wake(Request $request, WakeArbiter $arbiter): JsonResponse
    {
        $d = $request->validate(['level' => 'required|numeric|min:-60|max:120']);

        return response()->json($arbiter->report((string) $request->user()->id, (string) $request->attributes->get('api_key_id', ''), (float) $d['level']));
    }

    public function decide(Request $request, WakeArbiter $arbiter, string $report): JsonResponse
    {
        $out = $arbiter->decide((string) $request->user()->id, $report);
        abort_if($out === null, 404, __('That wake report is not known.'));

        return response()->json($out);
    }

    public function answer(Request $request, RoomScreens $screens, string $turn): JsonResponse
    {
        $d = $request->validate(['reply' => 'nullable|string|max:2000']);
        $row = $this->turn($request, $turn);
        abort_if($row === null || $row->status !== 'open', 404, __('That turn is not open.'));
        $room = DB::table('home_rooms')->where('id', $row->room_id)->value('name');
        $screens->put((string) $row->room_id, 'speaking', $room !== null ? (string) $room : null, null, $d['reply'] ?? null, (string) $row->user_id);

        return response()->json(['ok' => true, 'room' => $room]);
    }

    public function end(Request $request, RoomTurns $turns, RoomScreens $screens, string $turn): JsonResponse
    {
        $d = $request->validate(['status' => 'nullable|in:done,failed']);
        $row = $this->turn($request, $turn);
        abort_if($row === null, 404, __('That turn is not known.'));
        $closed = $turns->end((string) $row->id, $d['status'] ?? 'done');
        // The answer stays on the screen for its two minutes. A room with no answer goes back to idle.
        if (($screens->raw((string) $row->room_id)['state'] ?? null) === 'listening') {
            $screens->clear((string) $row->room_id);
        }

        return response()->json(['ok' => true, 'closed' => $closed]);
    }

    /** A turn of the person who owns the key, or null. */
    private function turn(Request $request, string $turnId): ?object
    {
        return DB::table('home_room_turns')->where('id', $turnId)->where('user_id', (string) $request->user()->id)->first();
    }
}
