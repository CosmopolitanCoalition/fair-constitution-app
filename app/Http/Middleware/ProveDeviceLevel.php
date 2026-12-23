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
        // Lane sec-signin (W-0655): wrong keys are counted per address with the other API key doors, and a key
        // of a closed or deceased account gets the same answer as a key that is not live.
        $tries = app(\App\Services\Auth\SecretTries::class);
        abort_if($tries->held('api_key', null, $request), 429, __('Too many wrong keys from this address. Wait, then try again.'));
        $key = ApiKeys::find((string) $request->bearerToken());
        $user = $key ? User::query()->find($key->user_id) : null;
        if (! $key || ! $user || in_array((string) $user->status, ['closed', 'deceased'], true)) {
            if ((string) $request->bearerToken() !== '') {
                $tries->fail('api_key', null, $request, $user ? (string) $user->getKey() : null);
            }
            abort(401, __('This device has no live key. Pair it again.'));
        }
        $identity = app(DeviceIdentity::class);
        $device = $identity->ofKey((string) $key->id);
        abort_unless($device, 403, __('This key does not belong to a paired device.'));
        $refusal = $identity->prove((string) $key->id, DeviceIdentity::level($level) ?? 'S3');
        abort_if($refusal === 'revoked', 401, __('This device was removed. Pair it again.'));
        abort_if($refusal !== null, 403, __('This device may not do this. Its level is too low.'));
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('api_key_id', $key->id);
        $request->attributes->set('device', $device);

        return $next($request);
    }
}
