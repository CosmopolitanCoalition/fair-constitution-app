<?php

namespace App\Services\Devices;

use App\Services\HomeRooms\RoomScreens;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The name of a paired screen, for the header of the shell.
 *
 * A small box with no node of its own can show the pages of a node as a paired screen. Without
 * its own name in the header, the screen looks the same as the node. This class gives the name
 * the device got at pairing and its room. The shell then says, for example, "Discovery, a screen
 * of Voyager".
 *
 * Only a display session that a device key opened is a paired screen (KioskEntryController and
 * DeviceDisplay::enter keep the key id in the session as display.device and kiosk_key). The key
 * must still belong to a paired device. Every other session gets null.
 */
class PairedScreen
{
    /**
     * @return array{device: string, room: ?string}|null
     */
    public function shared(Request $request): ?array
    {
        if (! DisplaySession::isKiosk($request)) {
            return null;
        }
        $keyId = (string) ($request->session()->get('display.device') ?: $request->session()->get('kiosk_key', ''));
        if (preg_match('/^[A-Za-z0-9\-]{1,60}$/', $keyId) !== 1) {
            return null;
        }
        // One read by the index on api_key_id. A table that is not there yet means no paired screen.
        $row = rescue(fn () => DB::table('device_pairings')->where('api_key_id', $keyId)->where('status', 'paired')->first(), null, false);
        if ($row === null) {
            return null;
        }
        $name = trim((string) $row->name);
        if ($name === '') {
            return null;
        }
        // The room in the household's rooms comes first, then the plain room name set at pairing.
        $home = rescue(fn () => app(RoomScreens::class)->roomOf($request), null, false);
        $room = trim((string) ($home->name ?? ($row->room ?? '')));

        return ['device' => $name, 'room' => $room !== '' ? $room : null];
    }
}
