<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\CompletesSignIn;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * WI-3 — hand-rolled session login/logout (stock `web` guard).
 *
 * Wrong passwords are counted by App\Services\Auth\SecretTries (per account
 * and address, per account, per address); session id regenerates on login and
 * the CSRF token on logout. Authentication is an account action, not a civic filing —
 * no engine/audit involvement (F-IND-001 covers the record's creation).
 */
class AuthenticatedSessionController extends Controller
{
    use CompletesSignIn;

    private const MAX_ATTEMPTS = 5;

    /** GET /login */
    public function create(Request $request): Response
    {
        return Inertia::render('Auth/Login', $this->continuationProps($request) + [
            'providers' => ExternalSignInController::offered(false),
        ]);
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

        // Lane sec-signin (W-0655): wrong tries are counted per account and address, per account from every
        // address, and per address (App\Services\Auth\SecretTries). The typed email is the account, so an
        // unknown email is counted and answered exactly like a known one.
        $tries = app(\App\Services\Auth\SecretTries::class);
        $subject = mb_strtolower(trim($credentials['email']));
        $knownId = $stored !== null ? (string) \App\Models\User::query()->where('email', $stored)->value('id') : null;

        if ($tries->held('password', $subject, $request, $knownId)) {
            event(new Lockout($request));

            $seconds = $tries->wait('password', $subject, $request);

            throw ValidationException::withMessages([
                'email' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            $tries->fail('password', $subject, $request, $knownId);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        // A closed or deceased account does not sign in. The answer is the same as a wrong password,
        // so the page does not reveal that the account exists. The API key and display paths refuse too.
        if (in_array((string) $request->user()?->status, ['closed', 'deceased'], true)) {
            Auth::guard('web')->logout();
            $tries->fail('password', $subject, $request, $knownId);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        $tries->pass('password', $subject, $request);

        // The session opens here, or after the code page when the person's second factor is on.
        // The one home page is the default landing; a carried destination (invite or auth-bounce) wins.
        return $this->completeSignIn($request, $request->user(), $request->boolean('remember'));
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
}
