<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Services\Devices\DeviceIdentity;
use App\Services\Devices\ScreenActs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane pair-surfaces (W-0532). The calls a paired device makes with its own key. ProveDeviceLevel
 * runs first on each call: the key is live, the device is still paired, and its level is high
 * enough. The request then acts as the person who paired the device.
 */
class DeviceSelfController extends Controller
{
    public function __construct(private readonly DeviceIdentity $identity) {}

    /** What the device is: its name, kind, room, level and the kind of its owner. Any level. */
    public function whoami(Request $r): JsonResponse
    {
        return response()->json($this->identity->facts($r->attributes->get('device')));
    }

    /**
     * What the device may show of its owner. Level S2 or more. A device names no other owner: a
     * household it does not belong to is refused.
     */
    public function home(Request $r): JsonResponse
    {
        $asked = is_string($r->query('household_id')) ? (string) $r->query('household_id') : null;
        $home = $this->identity->home($r->attributes->get('device'), $asked);
        abort_if($home === null, 403, __('This device belongs to another owner.'));

        return response()->json($home);
    }

    /**
     * A device sends one page to one screen of its person or household, by the id of the screen.
     * The screen's own level decides whether a private page may open on it.
     */
    public function show(Request $r, ScreenActs $acts): JsonResponse
    {
        $d = $r->validate(['page' => 'required|string|max:80', 'screen' => 'required|uuid']);
        $out = $acts->showOnDevice((string) $r->user()->id, $d['screen'], $d['page'], $r);
        $refused = $out['data']['refused'] ?? null;

        return response()->json(['text' => $out['text'], 'refused' => $refused] + ($refused === null ? [] : ['message' => $out['text']]), $refused === null ? 200 : 422);
    }
}
