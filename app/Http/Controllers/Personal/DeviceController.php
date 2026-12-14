<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\RoomDevices;
use Illuminate\Http\Request;

/**
 * Speaker volume, microphone mute and camera on/off for the box that has the local display.
 * It needs a TV kiosk session of the person the box is set up for.
 */
class DeviceController extends Controller
{
    public function __construct(private readonly RoomDevices $room) {}

    private function gate(Request $r): void
    {
        abort_unless($r->hasSession() && $r->session()->get('kiosk') && $this->room->allowed((string) $r->user()->id), 403, 'Only the local display can use these controls.');
    }

    public function state(Request $r)
    {
        $this->gate($r);
        $s = $this->room->state();
        abort_if($s === null, 502, 'The room device service did not answer.');

        return $s;
    }

    public function act(Request $r)
    {
        $this->gate($r);
        $d = $r->validate(['action' => 'required|in:volume,speaker_mute,mic_mute,camera', 'value' => 'required']);
        // room-behaviour lane (W-0560): a screen in a room the household set to no camera does not turn the camera on.
        abort_if($d['action'] === 'camera' && filter_var($d['value'], FILTER_VALIDATE_BOOLEAN) && ! app(\App\Services\HomeRooms\RoomScreens::class)->cameraAllowed($r), 422, 'The household set this room to no camera.');
        $s = $this->room->act($d['action'], $d['action'] === 'volume' ? (int) $d['value'] : filter_var($d['value'], FILTER_VALIDATE_BOOLEAN));
        abort_if($s === null, 502, 'The room device service did not answer.');

        return $s;
    }
}
