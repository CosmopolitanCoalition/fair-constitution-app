<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Modes\ModeBook;
use App\Services\Assistant\Modes\RoomModes;
use App\Services\Display\DisplayKey;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane voice-join - the default mode of a room, on the modes settings page.
 *
 * Every member reads the rooms of their households and the default mode of each. The head or an
 * adult of the household sets a room's default. A screen that set a default of its own can follow
 * its room again. A guest or a locked display changes nothing.
 */
class RoomModesController extends Controller
{
    public function __construct(private readonly RoomModes $rooms, private readonly ModeBook $book) {}

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    /** Sets or clears the default mode of one room. */
    public function setRoom(Request $r, string $room): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['mode' => 'nullable|string|max:40']);
        $problem = $this->rooms->setForRoom((string) $r->user()->id, $room, $d['mode'] ?? null);
        if ($problem !== null) {
            return response()->json(['message' => $problem], RoomModes::ready() ? 422 : 409);
        }

        return response()->json($this->state($r));
    }

    /** This screen drops its own default mode and follows its room. */
    public function followRoom(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $display = DisplayKey::forMode($r, (string) $r->user()->id);
        if ($display === null) {
            return response()->json(['message' => __('A mode belongs to a room screen. Choose it on the screen.')], 422);
        }
        $this->rooms->followRoom($display);

        return response()->json($this->state($r));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $uid = (string) $r->user()->id;
        $display = DisplaySession::isKiosk($r) ? DisplayKey::forMode($r, $uid) : null;

        return [
            'rooms' => $this->rooms->rooms($uid),
            'modes' => array_values(array_map(fn ($m) => ['key' => $m['key'], 'name' => $m['name']],
                array_filter($this->book->forPerson($uid), fn ($m) => ! $m['dictation']))),
            'screen' => $display === null ? null : [
                'room' => $this->rooms->roomOf($display),
                'own_default' => $this->rooms->hasOwnDefault($display),
            ],
            'guest' => DisplaySession::mode($r) !== null,
        ];
    }
}
