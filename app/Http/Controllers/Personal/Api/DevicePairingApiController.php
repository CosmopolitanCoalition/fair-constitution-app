<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Devices\DevicePairing;
use App\Services\Node\BoxAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The device side of pairing by a short code. A new device has no key yet, so these two calls need
 * none. The device asks for a code and shows it. It then polls with the secret it was given until a
 * signed-in person approves the code. The key is handed out once.
 */
class DevicePairingApiController extends Controller
{
    public function __construct(private readonly DevicePairing $pairing) {}

    public function start(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => 'required|string|max:80',
            'kind' => ['nullable', Rule::in(DevicePairing::KINDS)],
            // A screen can ask for the car layout. The person who approves has the last word.
            'layout' => ['nullable', Rule::in(DevicePairing::LAYOUTS)],
        ]);

        return response()->json($this->pairing->start($d['name'], $d['kind'] ?? 'other', $d['layout'] ?? null) + [
            // Lane address (W-0777): the approval page opens on a phone, so it starts with the box address.
            'approve_at' => BoxAddress::link('/settings/interfaces', $request),
            'approve_note' => BoxAddress::note($request),
        ], 201);
    }

    public function poll(Request $request): JsonResponse
    {
        $d = $request->validate(['poll_token' => 'required|string|size:48']);
        $answer = $this->pairing->collect($d['poll_token']);
        // The id of the key row is for the node's own use. The device needs the key only.
        unset($answer['key_id']);

        // 410 tells the device to stop: the code ran out, was refused, or the key was already collected.
        return response()->json($answer, $answer['status'] === 'gone' ? 410 : 200);
    }
}
