<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Dav\AppPasswords;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/**
 * Lane dav-sync (W-0680): sign-in for the calendar and contact addresses (/dav).
 *
 * The app sends a user name and an app password with HTTP Basic. The password must be an app
 * password: a key whose only scope is "dav". The account password is never checked here, so it
 * never works. The user name must be the person's email address or their id.
 *
 * Throttles: every request counts against the sending address, failed sign-ins count against the
 * address apart, and every signed-in request counts against its key.
 */
class AuthenticateDavPassword
{
    /** Requests a minute from one address. */
    private const PER_ADDRESS = 1200;

    /** Failed sign-ins a minute from one address. */
    private const FAILS_PER_ADDRESS = 10;

    /** Requests a minute with one key. */
    private const PER_KEY = 600;

    public function __construct(private readonly RateLimiter $limiter, private readonly AppPasswords $passwords) {}

    public function handle(Request $request, Closure $next)
    {
        $address = sha1((string) $request->ip());
        if ($this->limiter->tooManyAttempts('dav-addr:'.$address, self::PER_ADDRESS)
            || $this->limiter->tooManyAttempts('dav-fail:'.$address, self::FAILS_PER_ADDRESS)) {
            return $this->tooMany();
        }
        $this->limiter->hit('dav-addr:'.$address, 60);

        $name = (string) $request->getUser();
        $password = (string) $request->getPassword();
        $key = $password !== '' ? $this->passwords->find($password) : null;
        $user = $key !== null ? User::query()->find($key->user_id) : null;
        $nameOk = $user !== null && ($name === (string) $user->getKey() || ($user->email !== null && strcasecmp($name, (string) $user->email) === 0));
        if ($user === null || ! $nameOk || in_array((string) ($user->status ?? ''), ['closed', 'deceased'], true)) {
            // A request with no password at all is the first step of HTTP Basic: the app asks, gets
            // the challenge, and sends again with the password. It is not a guess, so it does not count
            // as a failed sign-in. Only a wrong password or a wrong name counts.
            if ($password !== '' || $name !== '') {
                $this->limiter->hit('dav-fail:'.$address, 60);
            }

            return response('Sign in with your email address and an app password made on the calendar sync settings page.', 401, [
                'WWW-Authenticate' => 'Basic realm="Calendar and contacts", charset="UTF-8"',
                'Content-Type' => 'text/plain; charset=utf-8',
            ]);
        }
        if ($this->limiter->tooManyAttempts('dav-key:'.$key->id, self::PER_KEY)) {
            return $this->tooMany();
        }
        $this->limiter->hit('dav-key:'.$key->id, 60);

        $request->setUserResolver(fn () => $user);
        $request->attributes->set('dav_key_id', (string) $key->id);

        return $next($request);
    }

    private function tooMany()
    {
        return response('Too many requests. Wait a minute and try again.', 429, ['Retry-After' => '60', 'Content-Type' => 'text/plain; charset=utf-8']);
    }
}
