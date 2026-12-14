<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Services\Devices\AssistantChannels;
use App\Services\Devices\DeviceIdentity;
use App\Services\Devices\ScreenActs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lane pair-surfaces (W-0510, W-0532). The paired devices on the Interfaces page of Settings:
 * rename a device, move it to a room, set its level or owner, revoke it, send a page to one
 * screen, and the list of channels that reach the assistant.
 *
 * A person changes their own devices. A head of a household changes the household's devices.
 * An officer of an organization changes the organization's devices.
 */
class DeviceManageController extends Controller
{
    public function __construct(private readonly DeviceIdentity $identity) {}

    /** The devices the person sees, the owners they can pick, and the channels. */
    public function list(Request $r, AssistantChannels $channels): JsonResponse
    {
        return response()->json($this->state($r, $channels));
    }

    /** Renames a device, moves it to a room, or changes its level or owner. */
    public function update(Request $r, string $id, AssistantChannels $channels): JsonResponse
    {
        $d = $r->validate([
            'name' => 'sometimes|string|max:80',
            'room' => 'sometimes|nullable|string|max:'.DeviceIdentity::ROOM_MAX,
            'level' => ['sometimes', Rule::in(DeviceIdentity::LEVELS)],
            'owner_type' => ['sometimes', Rule::in(DeviceIdentity::OWNERS)],
            'owner_id' => 'sometimes|nullable|uuid',
        ]);
        $error = $this->identity->update($r->user(), $id, $d);
        abort_if($error === 'not-found', 404);
        abort_if($error !== null, 422, (string) $error);

        return response()->json($this->state($r, $channels));
    }

    /** Removes a device. Its key stops working at once, so the device is refused at its next call. */
    public function revoke(Request $r, string $id, AssistantChannels $channels): JsonResponse
    {
        abort_unless($this->identity->revoke($r->user(), $id), 404);

        return response()->json($this->state($r, $channels));
    }

    /** Sends one page to one chosen screen. No other screen gets it. */
    public function show(Request $r, string $id, ScreenActs $acts): JsonResponse
    {
        $d = $r->validate(['page' => 'required|string|max:80']);
        $out = $acts->showOnDevice((string) $r->user()->id, $id, $d['page'], $r);
        $refused = $out['data']['refused'] ?? null;

        return response()->json(['text' => $out['text'], 'refused' => $refused, 'device' => $id] + ($refused === null ? [] : ['message' => $out['text']]), $refused === null ? 200 : 422);
    }

    /** @return array<string, mixed> */
    private function state(Request $r, AssistantChannels $channels): array
    {
        $uid = (string) $r->user()->id;

        return [
            'devices' => $this->identity->devices($r->user()),
            'owners' => $this->identity->owners($uid),
            'levels' => DeviceIdentity::LEVELS,
            'channels' => $channels->rows($uid),
        ];
    }
}
