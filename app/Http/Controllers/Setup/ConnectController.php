<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\Devices\Discovery\DeviceDiscovery;
use App\Support\DisplaySession;
use App\Support\RegistrationGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow wave V2, lane connect (W-0781): the device look of S7.2 and the registration mode.
 *
 * discover()      the owner (an operator on their own session) asks the box to look at the home
 *                 network once. Nothing is saved. A later person, a house guest and a shared
 *                 display cannot ask: they add devices by address (design S7.2, S9.2 P7).
 * device()        a card for a typed address and kind. Always works, with no network look.
 * registration()  the owner on their own session stores open, invite or closed, or 'file' to let
 *                 the settings file decide again. Refusals of RegistrationGate are unchanged.
 */
class ConnectController extends Controller
{
    public function discover(Request $request, DeviceDiscovery $discovery): JsonResponse
    {
        abort_if(DisplaySession::isKiosk($request), 403, __('A shared screen cannot look at the network.'));
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box can look at the home network. Add a device by its address.'));

        return response()->json($discovery->scan());
    }

    public function device(Request $request, DeviceDiscovery $discovery): JsonResponse
    {
        $d = $request->validate([
            'address' => ['required', 'string', 'max:260'],
            'kind' => ['required', 'string', Rule::in(DeviceDiscovery::KINDS)],
        ]);
        $out = $discovery->manual((string) $d['address'], (string) $d['kind']);
        if ($out['card'] === null) {
            return response()->json(['message' => $out['error'], 'errors' => ['address' => [$out['error']]]], 422);
        }

        return response()->json(['card' => $out['card']]);
    }

    public function registration(Request $request): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box chooses who may make an account.'));
        $d = $request->validate(['mode' => ['required', 'string', Rule::in([...RegistrationGate::MODES, 'file'])]]);
        if (! RegistrationGate::set($d['mode'] === 'file' ? null : (string) $d['mode'])) {
            return response()->json(['message' => __('This box needs a database update before that can be saved.')], 422);
        }

        return response()->json(['mode' => RegistrationGate::mode(), 'source' => RegistrationGate::source()]);
    }
}
