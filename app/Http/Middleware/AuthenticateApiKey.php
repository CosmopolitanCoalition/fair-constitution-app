<?php

namespace App\Http\Middleware;

use App\Support\ApiKeys;
use Closure;
use Illuminate\Http\Request;

/** Bearer-key auth for /api/v1. Usage: api.key:calendar:read. Binds the key's owner as the request user. */
class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next, string $scope)
    {
        // A signed-in browser session (the workspace screens) acts as its own user with every scope.
        // Any bearer header is still checked as a key, so a key can never borrow a session.
        if (! $request->bearerToken() && $request->hasSession() && $request->user()) {
            // SetLocale of the web group already set the language of this session, a choice of the session included.
            return $next($request);
        }
        // Lane sec-signin (W-0655): wrong keys are counted per address and recorded. A key of a closed or
        // deceased account gets the same answer as a wrong key, so the answer does not tell them apart.
        $tries = app(\App\Services\Auth\SecretTries::class);
        abort_if($tries->held('api_key', null, $request), 429, __('Too many wrong keys from this address. Wait, then try again.'));
        $key = ApiKeys::find((string) $request->bearerToken());
        $owner = $key ? \App\Models\User::query()->find($key->user_id) : null;
        if (! $key || ! $owner || in_array((string) $owner->status, ['closed', 'deceased'], true)) {
            // A call with no key at all is not a guess. Only a key that was sent is counted.
            if ((string) $request->bearerToken() !== '') {
                $tries->fail('api_key', null, $request, $owner ? (string) $owner->getKey() : null);
            }
            abort(401, __('Missing or invalid API key.'));
        }
        abort_unless(in_array($scope, json_decode($key->scopes, true) ?: [], true), 403, __('This key lacks the :scope scope.', ['scope' => $scope]));
        // Lane pair-surfaces (W-0532): a paired device proves its level on every call. A removed device, or a level below what the scope needs, is refused.
        $deviceRefusal = app(\App\Services\Devices\DeviceIdentity::class)->proveScope((string) $key->id, $scope);
        abort_if($deviceRefusal !== null, $deviceRefusal === 'revoked' ? 401 : 403, $deviceRefusal === 'revoked' ? __('This device was removed. Pair it again.') : __('This device may not do this. Its level is too low.'));
        $user = $owner;
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('api_key_id', $key->id);
        // Lane reader-language: no SetLocale middleware runs on a key route. Every sentence this request makes
        // (a spoken answer of the room loop, a satellite, Alexa, a notifier line) is in the language of the owner of the key.
        \App\Support\ReaderLanguage::useFor($user);

        return $next($request);
    }
}
