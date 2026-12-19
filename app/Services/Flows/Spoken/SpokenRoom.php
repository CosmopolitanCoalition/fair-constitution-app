<?php

namespace App\Services\Flows\Spoken;

use App\Services\Devices\ScreenActs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane F29-W4: the room of the box a person speaks to, and the screen in that room.
 *
 * A guided flow by voice can reach a step that needs a screen. The screen that opens it is the
 * screen in the room where the person speaks: a satellite in the kitchen opens the kitchen
 * screen, never a screen in another room.
 *
 * The room of a voice key is the room its device is linked to in the household's rooms (a
 * microphone of that room), else the room name stored on the device when it was paired. No room
 * name is made up. A device paired for screen and voice is its own screen.
 *
 *   of()    ['room' => true, 'screen' => <device id>|null] for a device in a room;
 *           ['room' => false, 'screen' => null] for a key with no device or no room (the main
 *           box's own loop): the run then opens on the person's display, as before.
 *   open()  files the address for that one screen (ScreenActs), with its checks: the screen is
 *           one of the person's, online, and the person is signed in on it.
 */
class SpokenRoom
{
    /** @return array{room: bool, screen: ?string} */
    public function of(string $userId, string $keyId): array
    {
        $none = ['room' => false, 'screen' => null];
        if ($keyId === '' || ! Schema::hasTable('device_pairings')) {
            return $none;
        }
        $device = DB::table('device_pairings')->where('api_key_id', $keyId)->where('user_id', $userId)->where('status', 'paired')->first();
        if ($device === null) {
            return $none;
        }
        if (in_array((string) ($device->allowed ?? ''), ['display', 'both'], true)) {
            return ['room' => true, 'screen' => (string) $device->id];
        }
        // The room in the household's rooms.
        if (Schema::hasTable('home_room_devices')) {
            $roomId = DB::table('home_room_devices')->where('device_id', $device->id)->where('kind', 'microphone')->value('room_id');
            if ($roomId !== null) {
                $screen = DB::table('home_room_devices')->where('room_id', $roomId)->where('kind', 'screen')->orderBy('created_at')->value('device_id');
                $paired = $screen !== null && DB::table('device_pairings')->where('id', $screen)->where('status', 'paired')->exists();

                return ['room' => true, 'screen' => $paired ? (string) $screen : null];
            }
        }
        // The room name stored on the device at pairing.
        $name = Schema::hasColumn('device_pairings', 'room') ? trim((string) ($device->room ?? '')) : '';
        if ($name === '') {
            return $none;
        }
        $screen = DB::table('device_pairings')->where('user_id', $userId)->where('status', 'paired')->whereIn('allowed', ['display', 'both'])
            ->whereRaw('lower(room) = ?', [mb_strtolower($name)])->orderBy('created_at')->value('id');

        return ['room' => true, 'screen' => $screen !== null ? (string) $screen : null];
    }

    /** True when the screen will open the address. */
    public function open(string $userId, string $screenId, string $href): bool
    {
        return app(ScreenActs::class)->openAddress($userId, $screenId, $href);
    }
}
