<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Work row W-0532. An Alexa skill with account linking sends the key of its person inside the
 * request body (context.System.user.accessToken, or session.user.accessToken), not as a header.
 * This class moves it to the header, so the one key door (AuthenticateApiKey) checks it like every
 * other key. A header that is already there is left alone. The key is never logged or answered.
 */
class AlexaAccessToken
{
    public function handle(Request $request, Closure $next)
    {
        if ((string) $request->bearerToken() === '') {
            $token = $request->input('context.System.user.accessToken') ?? $request->input('session.user.accessToken');
            if (is_string($token) && $token !== '' && strlen($token) <= 200) {
                $request->headers->set('Authorization', 'Bearer '.$token);
            }
        }

        return $next($request);
    }
}
