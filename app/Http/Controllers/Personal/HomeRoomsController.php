<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\HomeRooms\HomeRooms;
use App\Services\HomeRooms\RoomScreens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The rooms of a household (room-behaviour lane, W-0560): the data of the rooms section, the changes, and the room
 * state a screen in a room shows. Every member reads. The head and the adults change.
 */
class HomeRoomsController extends Controller
{
    public function __construct(private readonly HomeRooms $rooms) {}

    /** The rooms section of the household page reads this. */
    public function show(Request $r): JsonResponse
    {
        return response()->json($this->rooms->view((string) $r->user()->id));
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate(['household_id' => 'required|uuid', 'name' => 'required|string|max:60', 'floor' => 'nullable|integer|min:-5|max:200']);

        return $this->answer($r, $this->rooms->create((string) $r->user()->id, $d['household_id'], $d['name'], isset($d['floor']) ? (int) $d['floor'] : null));
    }

    public function update(Request $r, string $room): JsonResponse
    {
        $d = $r->validate([
            'name' => 'sometimes|string|max:60', 'floor' => 'sometimes|nullable|integer|min:-5|max:200',
            'quiet_from' => 'sometimes|nullable|string|max:5', 'quiet_to' => 'sometimes|nullable|string|max:5',
            'timezone' => 'sometimes|string|max:64', 'no_listening' => 'sometimes|boolean', 'no_camera' => 'sometimes|boolean',
            'duck_level' => 'sometimes|integer|min:0|max:100',
        ]);

        return $this->answer($r, $this->rooms->update((string) $r->user()->id, $room, $d));
    }

    public function destroy(Request $r, string $room): JsonResponse
    {
        return $this->answer($r, $this->rooms->delete((string) $r->user()->id, $room));
    }

    public function addDevice(Request $r, string $room): JsonResponse
    {
        $d = $r->validate(['kind' => 'required|string|in:'.implode(',', HomeRooms::KINDS), 'ref' => 'required|string|max:160']);

        return $this->answer($r, $this->rooms->addDevice((string) $r->user()->id, $room, $d['kind'], $d['ref']));
    }

    public function removeDevice(Request $r, string $room, string $device): JsonResponse
    {
        return $this->answer($r, $this->rooms->removeDevice((string) $r->user()->id, $room, $device));
    }

    /** What a screen in a room shows: its room, the room's rules and the assistant state. */
    public function screen(Request $r, RoomScreens $screens): JsonResponse
    {
        return response()->json($screens->forScreen($r));
    }

    /** The new state of the page, or the sentence that says why the change was refused. */
    private function answer(Request $r, ?string $refused): JsonResponse
    {
        $view = $this->rooms->view((string) $r->user()->id);

        return $refused === null ? response()->json($view) : response()->json(['message' => $refused, 'state' => $view], 422);
    }
}
