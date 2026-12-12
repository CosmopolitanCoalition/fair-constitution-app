<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\RedeemsPendingInvite;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * WI-3 — hand-rolled session login/logout (stock `web` guard).
 *
 * Login attempts are throttled at 5/minute keyed by email + IP (the
 * Breeze convention); session id regenerates on login and the CSRF token
 * on logout. Authentication is an account action, not a civic filing —
 * no engine/audit involvement (F-IND-001 covers the record's creation).
 */
class AuthenticatedSessionController extends Controller
{
    use RedeemsPendingInvite;

    private const MAX_ATTEMPTS = 5;

    /** GET /login */
    public function create(Request $request): Response
    {
        return Inertia::render('Auth/Login', $this->continuationProps($request));
    }

    /** POST /login */
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email'    => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        // CASE-INSENSITIVE EMAIL (operator, 2026-08-05 — a differently-cased
        // email reads as "no such user" and locks people out). New writes are
        // normalized lowercase by the User model; legacy rows may carry any
        // casing, so the login resolves the STORED spelling case-insensitively
        // and authenticates against that. No user found → fall through to the
        // normal failed attempt (identical timing/behaviour, no enumeration).
        // The exact lowercase lookup rides the unique email index (every new row is
        // lowercase). The lower(email) fallback rides users_lower_email_idx and only
        // finds legacy mixed-case rows. Neither scans the users table.
        $lowered = mb_strtolower(trim($credentials['email']));
        $stored = \App\Models\User::query()->where('email', $lowered)->value('email')
            ?? \App\Models\User::query()->whereRaw('lower(email) = ?', [$lowered])->value('email');
        if ($stored !== null) {
            $credentials['email'] = $stored;
        }

        $throttleKey = $this->throttleKey($request);

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            event(new Lockout($request));

            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'email' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        // A closed or deceased account does not sign in. The answer is the same as a wrong password,
        // so the page does not reveal that the account exists. The API key and display paths refuse too.
        if (in_array((string) $request->user()?->status, ['closed', 'deceased'], true)) {
            Auth::guard('web')->logout();
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        // Redeem a pending invite (attribution) for a friend who arrived via /i/{token} and chose
        // to log in rather than sign up. Fail-open — never blocks the session.
        $this->redeemPendingInvite($request, $request->user());

        // WI-8: /civic is the default landing, but a carried destination (invite or auth-bounce) wins.
        return redirect()->intended('/civic');
    }

    /** POST /logout */
    public function destroy(Request $request): RedirectResponse
    {
        // Demo box: the session's civic acts are voided before it ends
        // (DemoMode ruling C, the compensating purge). Inert elsewhere.
        app(\App\Services\Demo\DemoSessionService::class)->endCurrent('logout');

        // Notifications on other signed-in devices continue. This session's device stops on logout.
        \Illuminate\Support\Facades\DB::table('web_push_subscriptions')
            ->where('user_id', $request->user()?->id)
            ->where('session_hash', hash('sha256', $request->session()->getId()))->delete();
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    private function throttleKey(Request $request): string
    {
        return Str::transliterate(Str::lower($request->string('email')) . '|' . $request->ip());
    }
}
