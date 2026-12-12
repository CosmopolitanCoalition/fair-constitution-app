<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\CompletesSignIn;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** The code page between the password (or the outside provider) and the session. The wait lasts ten minutes. */
class TwoFactorChallengeController extends Controller
{
    use CompletesSignIn;

    public function create(Request $request)
    {
        return $this->pending($request) ? Inertia::render('Auth/TwoFactor') : redirect('/login');
    }

    public function store(Request $request, TwoFactor $twoFactor)
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return redirect('/login');
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $key = 'two-factor|'.$pending['id'].'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => trans('auth.throttle', ['seconds' => RateLimiter::availableIn($key), 'minutes' => 1])]);
        }
        $user = User::query()->find($pending['id']);
        if (! $user || in_array((string) $user->status, ['closed', 'deceased'], true) || ! $twoFactor->verify($pending['id'], $data['code'])) {
            RateLimiter::hit($key);
            throw ValidationException::withMessages(['code' => 'That code is not right.']);
        }
        RateLimiter::clear($key);

        return $this->openSession($request, $user, (bool) $pending['remember']);
    }

    /** @return array{id: string, remember: bool, at: int}|null */
    private function pending(Request $request): ?array
    {
        $p = $request->session()->get('two_factor.pending');
        if (! is_array($p) || empty($p['id']) || time() - (int) ($p['at'] ?? 0) > 600) {
            $request->session()->forget('two_factor.pending');

            return null;
        }

        return $p;
    }
}
