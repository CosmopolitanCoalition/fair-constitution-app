<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Devices\DeviceIdentity;
use App\Support\ApiKeys;
use Closure;
use Illuminate\Http\Request;

/**
 * Lane pair-surfaces (W-0532). A route only a paired device calls. Usage:
 * ->middleware(ProveDeviceLevel::class.':S2').
 *
 * The device sends its own key. The key must be live, it must belong to a paired device, and the
 * device's level must be the named level or higher. The check runs on every call, so a device that
 * was removed or set to a lower level is refused at its next call. The request then acts as the
 * person who paired the device, and the device row is on the request as "device".
 */
class ProveDeviceLevel
{
    public function handle(Request $request, Closure $next, string $level = 'S1')
    {
        $key = ApiKeys::find((string) $request->bearerToken());
        abort_unless($key, 401, 'This device has no live key. Pair it again.');
        $identity = app(DeviceIdentity::class);
        $device = $identity->ofKey((string) $key->id);
        abort_unless($device, 403, 'This key does not belong to a paired device.');
        $refusal = $identity->prove((string) $key->id, DeviceIdentity::level($level) ?? 'S3');
        abort_if($refusal === 'revoked', 401, 'This device was removed. Pair it again.');
        abort_if($refusal !== null, 403, 'This device may not do this. Its level is too low.');
        $user = User::query()->find($key->user_id);
        abort_unless($user && ! in_array((string) $user->status, ['closed', 'deceased'], true), 401, 'Account unavailable.');
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('api_key_id', $key->id);
        $request->attributes->set('device', $device);

        return $next($request);
    }
}
